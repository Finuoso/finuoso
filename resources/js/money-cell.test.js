// The autosave contract for money cells. Every case here is a behavior the
// module's own header claims, and each one has been wrong on screen at least
// once — see docs/frontend-rules.md's money-cell rule.

import { afterEach, beforeEach, describe, expect, test, vi } from 'vitest';
import { createMoneyCells } from './money-cell';

// jsdom implements no layout, so every element reports offsetParent === null.
// focusSibling() filters on exactly that, so without this it finds no cell to
// move to, never moves focus, and never fires the blur that the Enter case is
// entirely about — the regression would pass against the broken module.
beforeEach(() => {
    Object.defineProperty(HTMLElement.prototype, 'offsetParent', {
        configurable: true,
        get() {
            return this.parentElement;
        },
    });
    vi.useFakeTimers();
});

afterEach(() => {
    vi.useRealTimers();
    document.body.innerHTML = '';
});

/** Two cells in one table, which is the scope focusSibling() searches. */
function grid(values = ['100.00', '200.00']) {
    document.body.innerHTML = `<table><tbody>${values
        .map((v) => `<tr><td><input class="currency-input" value="${v}"></td></tr>`)
        .join('')}</tbody></table>`;

    return [...document.querySelectorAll('input')];
}

function type(input, value) {
    input.focus();
    input.value = value;
    input.dispatchEvent(new Event('input', { bubbles: true }));
}

const press = (input, key) => input.dispatchEvent(new KeyboardEvent('keydown', { key, bubbles: true }));

/** Let every pending promise settle without advancing the debounce clock. */
const settle = () => vi.advanceTimersByTimeAsync(0);

describe('one save per edit', () => {
    test('Enter issues exactly one save', async () => {
        // The regression. Enter commits and then moves focus; moving focus
        // fires blur, and blur commits again — both before the first response
        // lands, so the baseline was still the old value and the no-op check
        // waved the second one through. Two identical writes went on the wire.
        const [first] = grid();
        const save = vi.fn().mockResolvedValue({});
        createMoneyCells({ save }).attachAll(document.querySelectorAll('input'));

        type(first, '175');
        press(first, 'Enter');
        await settle();

        expect(save).toHaveBeenCalledTimes(1);
        expect(save.mock.calls[0][1]).toBe(175);
    });

    test('Enter reports no failure when a duplicate save would have failed', async () => {
        // The symptom as the user met it. In dev the two identical writes also
        // raced SQLite's single writer, and the loser came back a 500 — so the
        // cell toasted "not saved" over data that had in fact saved. With one
        // request there is no loser, and the second stub below is never called.
        const [first] = grid();
        const save = vi
            .fn()
            .mockResolvedValueOnce({})
            .mockRejectedValue(new Error('SQLSTATE[HY000]: database is locked'));
        createMoneyCells({ save }).attachAll(document.querySelectorAll('input'));

        type(first, '175');
        press(first, 'Enter');
        await settle();

        expect(save).toHaveBeenCalledTimes(1);
        expect(first.classList.contains('is-invalid')).toBe(false);
    });

    test('Enter moves to the next cell', async () => {
        // The other half of the Enter handler, and the reason blur fires at
        // all — a guard that stopped the duplicate by not moving focus would
        // pass the test above and break the grid.
        const [first, second] = grid();
        createMoneyCells({ save: vi.fn().mockResolvedValue({}) })
            .attachAll(document.querySelectorAll('input'));

        type(first, '175');
        press(first, 'Enter');
        await settle();

        expect(document.activeElement).toBe(second);
    });
});

describe('when a save is sent', () => {
    test('a burst of typing debounces to one save', async () => {
        const [first] = grid();
        const save = vi.fn().mockResolvedValue({});
        createMoneyCells({ save }).attachAll(document.querySelectorAll('input'));

        type(first, '1');
        type(first, '17');
        type(first, '175');
        await vi.advanceTimersByTimeAsync(900);

        expect(save).toHaveBeenCalledTimes(1);
    });

    test('blur flushes a pending edit', async () => {
        // A debounce alone loses an edit made just before navigating away.
        const [first] = grid();
        const save = vi.fn().mockResolvedValue({});
        createMoneyCells({ save }).attachAll(document.querySelectorAll('input'));

        type(first, '175');
        first.dispatchEvent(new Event('blur'));
        await settle();

        expect(save).toHaveBeenCalledTimes(1);
    });

    test('an unchanged value costs no request', async () => {
        // "175" typed over a saved "175.00" is not a change.
        const [first] = grid(['175.00']);
        const save = vi.fn().mockResolvedValue({});
        createMoneyCells({ save }).attachAll(document.querySelectorAll('input'));

        type(first, '175');
        first.dispatchEvent(new Event('blur'));
        await vi.advanceTimersByTimeAsync(900);

        expect(save).not.toHaveBeenCalled();
    });

    test('Escape reverts and sends nothing', async () => {
        const [first] = grid(['100.00']);
        const save = vi.fn().mockResolvedValue({});
        createMoneyCells({ save }).attachAll(document.querySelectorAll('input'));

        type(first, '175');
        press(first, 'Escape');
        await vi.advanceTimersByTimeAsync(900);

        expect(save).not.toHaveBeenCalled();
        expect(first.value).toBe('100.00');
    });
});

describe('what a blank cell means', () => {
    test("blank: 'revert' restores the last saved value", async () => {
        const [first] = grid(['100.00']);
        const save = vi.fn().mockResolvedValue({});
        createMoneyCells({ save, blank: 'revert' }).attachAll(document.querySelectorAll('input'));

        type(first, '');
        await vi.advanceTimersByTimeAsync(900);

        expect(save).not.toHaveBeenCalled();
        expect(first.value).toBe('100.00');
    });

    test("blank: 'null' sends a deletion", async () => {
        const [first] = grid(['100.00']);
        const save = vi.fn().mockResolvedValue({});
        createMoneyCells({ save, blank: 'null' }).attachAll(document.querySelectorAll('input'));

        type(first, '');
        await vi.advanceTimersByTimeAsync(900);

        expect(save).toHaveBeenCalledTimes(1);
        expect(save.mock.calls[0][1]).toBeNull();
    });
});

describe('what the indicator is allowed to claim', () => {
    test('a rejected save is reported, not swallowed', async () => {
        const [first] = grid();
        const save = vi.fn().mockRejectedValue(new Error('nope'));
        vi.spyOn(console, 'error').mockImplementation(() => {});
        createMoneyCells({ save }).attachAll(document.querySelectorAll('input'));

        type(first, '175');
        await vi.advanceTimersByTimeAsync(900);

        expect(first.classList.contains('is-invalid')).toBe(true);
        console.error.mockRestore();
    });

    test('a throw in the repaint still counts as a successful save', async () => {
        // The data landed. Saying otherwise invites the user to retype what is
        // already stored — so the throw is logged and the cell stays clean.
        const [first] = grid();
        const save = vi.fn().mockResolvedValue({});
        const onResult = () => {
            throw new Error('repaint blew up');
        };
        vi.spyOn(console, 'error').mockImplementation(() => {});
        createMoneyCells({ save, onResult }).attachAll(document.querySelectorAll('input'));

        type(first, '175');
        await vi.advanceTimersByTimeAsync(900);

        expect(first.classList.contains('is-invalid')).toBe(false);
        console.error.mockRestore();
    });
});

describe('whole-number cells', () => {
    test('a count cell keeps digits only and saves an integer', async () => {
        // decimals: 0 is the health care estimate's visit counts. A count has
        // no sign and no cents, so neither may be typed in.
        const [first] = grid(['3', '4']);
        const save = vi.fn().mockResolvedValue({});
        createMoneyCells({ save, decimals: 0 }).attachAll(document.querySelectorAll('input'));

        type(first, '-5.7x');
        expect(first.value).toBe('57');

        type(first, '6');
        first.dispatchEvent(new Event('blur'));
        await settle();

        expect(first.value).toBe('6');
        expect(save).toHaveBeenCalledTimes(1);
        expect(save.mock.calls[0][1]).toBe(6);
    });

    test('re-entering the saved count is not a change', async () => {
        const [first] = grid(['3', '4']);
        const save = vi.fn().mockResolvedValue({});
        createMoneyCells({ save, decimals: 0 }).attachAll(document.querySelectorAll('input'));

        type(first, '3');
        first.dispatchEvent(new Event('blur'));
        await settle();

        expect(save).not.toHaveBeenCalled();
    });
});

describe('a newer value typed while a save is on the wire', () => {
    /** A save whose responses are released by hand, in the order a test picks. */
    function heldSave() {
        const releases = [];
        const save = vi.fn(() => new Promise((resolve) => { releases.push(resolve); }));

        return { save, release: (i, data = {}) => releases[i](data) };
    }

    test('waits for the first save, then sends the newer value once', async () => {
        const [cell] = grid();
        const { save, release } = heldSave();
        createMoneyCells({ save }).attach(cell);

        type(cell, '150');
        cell.blur();
        type(cell, '175');
        cell.blur();
        await settle();

        // Never two on the wire at once: 175 waits for 150 to land.
        expect(save).toHaveBeenCalledTimes(1);
        expect(save.mock.calls[0][1]).toBe(150);

        release(0);
        await settle();
        expect(save).toHaveBeenCalledTimes(2);
        expect(save.mock.calls[1][1]).toBe(175);

        release(1);
        await settle();
        expect(save).toHaveBeenCalledTimes(2);
    });

    test('survives a repaint that overwrites and rebases the unfocused box', async () => {
        // The planner's applyBudgetResponse writes the landed value into an
        // unfocused cell and rebases it. Re-reading the box after the first save
        // therefore read 150, took the newer 175 for a no-op and dropped it —
        // the reverted attempt this queue replaces.
        const [cell] = grid();
        const { save, release } = heldSave();
        let handle;
        const onResult = vi.fn((input, data) => {
            if (input !== document.activeElement) {
                input.value = data.amount;
                handle.rebase(input.value);
            }
        });
        handle = createMoneyCells({ save, onResult }).attach(cell);

        type(cell, '150');
        cell.blur();
        type(cell, '175');
        cell.blur();
        await settle();

        release(0, { amount: '150.00' });
        await settle();
        // The superseded response paints nothing, so the box still shows 175.
        expect(cell.value).toBe('175.00');
        expect(save.mock.calls[1][1]).toBe(175);

        release(1, { amount: '175.00' });
        await settle();
        expect(cell.value).toBe('175.00');
        expect(onResult).toHaveBeenCalledTimes(1);
    });

    test('only the last of several queued values is sent', async () => {
        const [cell] = grid();
        const { save, release } = heldSave();
        createMoneyCells({ save }).attach(cell);

        for (const value of ['150', '160', '170']) {
            type(cell, value);
            cell.blur();
        }
        await settle();

        release(0);
        await settle();
        expect(save.mock.calls.map((c) => c[1])).toEqual([150, 170]);
    });

    test('retyping the value being written cancels the queued one', async () => {
        const [cell] = grid();
        const { save, release } = heldSave();
        createMoneyCells({ save }).attach(cell);

        type(cell, '150');
        cell.blur();
        type(cell, '175');
        cell.blur();
        type(cell, '150');
        cell.blur();
        await settle();

        release(0);
        await settle();
        expect(save).toHaveBeenCalledTimes(1);
    });

    test('retyping the original value mid-flight writes it back', async () => {
        // `saved` still reads 100 until the first response lands, so measuring
        // against it would have called this a no-op and left 150 on the server.
        const [cell] = grid();
        const { save, release } = heldSave();
        createMoneyCells({ save }).attach(cell);

        type(cell, '150');
        cell.blur();
        type(cell, '100');
        cell.blur();
        await settle();

        release(0);
        await settle();
        expect(save.mock.calls.map((c) => c[1])).toEqual([150, 100]);
    });

    test('a failed first save still sends the newer value', async () => {
        vi.spyOn(console, 'error').mockImplementation(() => {});
        const [cell] = grid();
        let reject;
        const save = vi.fn()
            .mockImplementationOnce(() => new Promise((_, r) => { reject = r; }))
            .mockResolvedValue({});
        createMoneyCells({ save }).attach(cell);

        type(cell, '150');
        cell.blur();
        type(cell, '175');
        cell.blur();
        await settle();

        reject(new Error('network'));
        await settle();
        expect(save.mock.calls.map((c) => c[1])).toEqual([150, 175]);
        expect(cell.classList.contains('is-invalid')).toBe(false);
    });
});

describe('a repaint while the reader is still in the cell', () => {
    // The tracking worksheet writes the server's formatted amount into the box.
    // A pause after "8" saved 8 and that repaint turned the focused box into
    // "8.00"; the next digit made "8.000", which the two-decimal clamp cuts back,
    // so every digit typed after was eaten until the reader clicked before the point.
    const formatting = (input, data) => {
        if (data.amount !== null) input.value = Number(data.amount).toFixed(2);
    };
    const echo = (input, amount) => Promise.resolve({ amount });

    /** Append a keystroke the way a browser does: at the end, then `input`. */
    function keystroke(input, ch) {
        input.value += ch;
        input.dispatchEvent(new Event('input', { bubbles: true }));
    }

    test('a pause mid-entry does not reformat the box', async () => {
        const [cell] = grid(['']);
        const save = vi.fn(echo);
        createMoneyCells({ save, onResult: formatting, blank: 'null' }).attach(cell);

        type(cell, '8');
        await vi.advanceTimersByTimeAsync(900);
        expect(save.mock.calls[0][1]).toBe(8);
        expect(cell.value).toBe('8');

        keystroke(cell, '0');
        keystroke(cell, '0');
        expect(cell.value).toBe('800');
        await vi.advanceTimersByTimeAsync(900);
        expect(save.mock.calls[1][1]).toBe(800);

        cell.blur();
        await settle();
        expect(cell.value).toBe('800.00');
        expect(save).toHaveBeenCalledTimes(2);
    });

    test('a cell left before the response lands takes the repaint', async () => {
        const [cell] = grid(['']);
        let resolve;
        const save = vi.fn((input, amount) => new Promise((r) => {
            resolve = () => r({ amount });
        }));
        createMoneyCells({ save, onResult: formatting, blank: 'null' }).attach(cell);

        type(cell, '8');
        await vi.advanceTimersByTimeAsync(900);
        cell.blur();
        resolve();
        await settle();

        expect(cell.value).toBe('8.00');
    });

    test('the typed text survives a repaint that writes the box and then throws', async () => {
        const [cell] = grid(['']);
        const save = vi.fn(echo);
        const onResult = (input, data) => {
            formatting(input, data);
            throw new Error('repaint blew up');
        };
        vi.spyOn(console, 'error').mockImplementation(() => {});
        createMoneyCells({ save, onResult, blank: 'null' }).attach(cell);

        type(cell, '8');
        await vi.advanceTimersByTimeAsync(900);

        expect(cell.value).toBe('8');
        expect(cell.classList.contains('is-invalid')).toBe(false);
        console.error.mockRestore();
    });
});
