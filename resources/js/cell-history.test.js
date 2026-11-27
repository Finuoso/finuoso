// Ctrl+Z / Ctrl+Shift+Z over autosaving cells. Driven through real
// createMoneyCells instances, because the history's whole claim is that an undo
// is an ordinary save — so the save stub is where every assertion lands.

import { afterEach, beforeEach, describe, expect, test, vi } from 'vitest';

vi.mock('./toast', async (importOriginal) => ({
    ...(await importOriginal()),
    showToast: vi.fn(),
}));

import { resetCellHistory } from './cell-history';
import { createMoneyCells } from './money-cell';
import { showToast } from './toast';

beforeEach(() => {
    vi.useFakeTimers();
});

afterEach(() => {
    resetCellHistory();
    vi.useRealTimers();
    vi.mocked(showToast).mockClear();
    document.body.innerHTML = '';
    document.body.className = '';
});

function grid(values = ['100.00', '200.00']) {
    document.body.innerHTML = `<table><tbody>${values
        .map((v, i) => `<tr><td><input class="currency-input" value="${v}" aria-label="Cell ${i + 1}"></td></tr>`)
        .join('')}<tr><td><textarea></textarea></td></tr></tbody></table>`;

    return [...document.querySelectorAll('input')];
}

const settle = () => vi.advanceTimersByTimeAsync(0);

/** Type a value and leave the cell, which is how an edit is committed. */
async function edit(input, value) {
    input.focus();
    input.value = value;
    input.dispatchEvent(new Event('input', { bubbles: true }));
    input.blur();
    await settle();
}

/** Press a shortcut from whatever has focus; returns whether it was claimed. */
function press(key, { shift = false, meta = false, ctrl = !meta } = {}) {
    const target = document.activeElement ?? document.body;
    const event = new KeyboardEvent('keydown', {
        key, shiftKey: shift, ctrlKey: ctrl, metaKey: meta, bubbles: true, cancelable: true,
    });
    target.dispatchEvent(event);

    return event.defaultPrevented;
}

const undo = async () => { const claimed = press('z'); await settle(); return claimed; };
const redo = async () => { const claimed = press('z', { shift: true }); await settle(); return claimed; };

function cells(options = {}) {
    const save = options.save ?? vi.fn().mockResolvedValue({});
    const instance = createMoneyCells({ blank: 'null', history: true, ...options, save });
    instance.attachAll(document.querySelectorAll('input'));

    return save;
}

describe('stepping through saved edits', () => {
    test('undo saves the previous value back and shows it', async () => {
        const [cell] = grid();
        const save = cells();

        await edit(cell, '150');
        expect(await undo()).toBe(true);

        expect(save).toHaveBeenCalledTimes(2);
        expect(save.mock.calls[1][1]).toBe(100);
        expect(cell.value).toBe('100.00');
    });

    test('redo re-applies it, by Ctrl+Shift+Z or Ctrl+Y', async () => {
        const [cell] = grid();
        const save = cells();

        await edit(cell, '150');
        await undo();
        await redo();
        expect(save.mock.calls[2][1]).toBe(150);
        expect(cell.value).toBe('150.00');

        await undo();
        press('y');
        await settle();
        expect(save.mock.calls[4][1]).toBe(150);
    });

    test('⌘Z works too', async () => {
        const [cell] = grid();
        const save = cells();

        await edit(cell, '150');
        press('z', { meta: true });
        await settle();

        expect(save.mock.calls[1][1]).toBe(100);
    });

    test('steps run newest first, across cells', async () => {
        const [a, b] = grid();
        const save = cells();

        await edit(a, '150');
        await edit(b, '250');
        await undo();
        await undo();

        expect(save.mock.calls[2]).toEqual([b, 200]);
        expect(save.mock.calls[3]).toEqual([a, 100]);
    });

    test('a new edit empties redo', async () => {
        const [a, b] = grid();
        cells();

        await edit(a, '150');
        await undo();
        await edit(b, '250');
        await redo();

        expect(showToast).toHaveBeenCalledWith('Nothing to redo', expect.anything());
    });

    test('going back to blank sends null, which is what clearing does', async () => {
        const [cell] = grid(['']);
        const save = cells();

        await edit(cell, '40');
        await undo();

        expect(save.mock.calls[1][1]).toBeNull();
        expect(cell.value).toBe('');
    });

    test('an empty history says so rather than doing nothing', async () => {
        grid();
        cells();

        expect(await undo()).toBe(true);
        expect(showToast).toHaveBeenCalledWith('Nothing to undo', expect.anything());
    });

    test('two instances share one history and one listener', async () => {
        const [a, b] = grid();
        const saveA = vi.fn().mockResolvedValue({});
        const saveB = vi.fn().mockResolvedValue({});
        createMoneyCells({ blank: 'null', history: true, save: saveA }).attach(a);
        createMoneyCells({ blank: 'null', history: true, save: saveB }).attach(b);

        await edit(a, '150');
        await edit(b, '250');
        await undo();

        expect(saveB).toHaveBeenCalledTimes(2);
        expect(saveA).toHaveBeenCalledTimes(1);
    });
});

describe('what the history records', () => {
    test('the value the repaint left, not the value sent', async () => {
        // The planner shows a saved 0 as an empty box and rebases to match; the
        // entry has to hold what the cell holds or it would read as stale.
        const [cell] = grid();
        let handle;
        const save = vi.fn().mockResolvedValue({});
        const instance = createMoneyCells({
            blank: 'null',
            history: true,
            save,
            onResult: (input) => {
                if (parseFloat(input.value) === 0) {
                    input.value = '';
                    handle.rebase('');
                }
            },
        });
        handle = instance.attach(cell);

        await edit(cell, '0');
        await undo();

        expect(save.mock.calls[1][1]).toBe(100);
        expect(vi.mocked(showToast)).not.toHaveBeenCalled();
    });

    test('a failed edit is not recorded', async () => {
        const [cell] = grid();
        const save = vi.fn().mockRejectedValueOnce(new Error('500')).mockResolvedValue({});
        vi.spyOn(console, 'error').mockImplementation(() => {});
        cells({ save });

        await edit(cell, '150');
        await undo();

        expect(save).toHaveBeenCalledTimes(1);
        expect(showToast).toHaveBeenCalledWith('Nothing to undo', expect.anything());
    });

    test('an instance without history records nothing and claims no key', async () => {
        const [cell] = grid();
        const save = vi.fn().mockResolvedValue({});
        createMoneyCells({ blank: 'null', save }).attach(cell);

        await edit(cell, '150');

        expect(await undo()).toBe(false);
        expect(save).toHaveBeenCalledTimes(1);
    });
});

describe('leaving the browser its own undo', () => {
    test('in a cell holding an unsaved edit', async () => {
        const [cell] = grid();
        const save = cells();

        await edit(cell, '150');
        cell.focus();
        cell.value = '175';

        expect(await undo()).toBe(false);
        expect(save).toHaveBeenCalledTimes(1);
    });

    test('in any other text field', async () => {
        const [cell] = grid();
        const save = cells();

        await edit(cell, '150');
        document.querySelector('textarea').focus();

        expect(await undo()).toBe(false);
        expect(save).toHaveBeenCalledTimes(1);
    });

    test('while a modal is open', async () => {
        const [cell] = grid();
        const save = cells();

        await edit(cell, '150');
        document.body.classList.add('modal-open');

        expect(await undo()).toBe(false);
        expect(save).toHaveBeenCalledTimes(1);
    });

    test('but a focused cell with nothing pending is fair game', async () => {
        const [cell] = grid();
        const save = cells();

        await edit(cell, '150');
        cell.focus();

        expect(await undo()).toBe(true);
        expect(save.mock.calls[1][1]).toBe(100);
    });
});

describe('refusing rather than guessing', () => {
    test('a cell that has moved on drops the entry and says so', async () => {
        const [cell] = grid();
        let handle;
        const save = vi.fn().mockResolvedValue({});
        handle = createMoneyCells({ blank: 'null', history: true, save }).attach(cell);

        await edit(cell, '150');
        cell.value = '12.50'; // e.g. the planner's Amounts toggle repainting it
        handle.rebase('12.50');
        await undo();

        expect(save).toHaveBeenCalledTimes(1);
        expect(showToast).toHaveBeenCalledWith(expect.stringContaining('Cell 1'), { variant: 'warning' });

        // Dropped, so the next press does not try it again.
        vi.mocked(showToast).mockClear();
        await undo();
        expect(showToast).toHaveBeenCalledWith('Nothing to undo', expect.anything());
    });

    test('a read-only or removed cell is not written', async () => {
        const [a, b] = grid();
        const save = cells();

        await edit(a, '150');
        await edit(b, '250');
        b.readOnly = true;
        a.closest('tr').remove();
        await undo();
        await undo();

        expect(save).toHaveBeenCalledTimes(2);
    });

    test('nothing runs while a save is still on the wire', async () => {
        // Enter then an instant Ctrl+Z must not undo the edit before this one.
        const [a, b] = grid();
        let release;
        const save = vi.fn().mockResolvedValue({});
        cells({ save });

        await edit(a, '150');
        save.mockImplementationOnce(() => new Promise((resolve) => { release = resolve; }));
        await edit(b, '250');

        await undo();
        expect(save).toHaveBeenCalledTimes(2);

        release({});
        await settle();
        await undo();
        expect(save.mock.calls[2]).toEqual([b, 200]);
    });

    test('a rejected undo stays put, so pressing again retries', async () => {
        const [cell] = grid();
        vi.spyOn(console, 'error').mockImplementation(() => {});
        const save = vi.fn()
            .mockResolvedValueOnce({})
            .mockRejectedValueOnce(new Error('offline'))
            .mockResolvedValue({});
        cells({ save });

        await edit(cell, '150');
        await undo();
        expect(cell.classList.contains('is-invalid')).toBe(true);

        await undo();
        expect(save).toHaveBeenCalledTimes(3);
        expect(save.mock.calls[2][1]).toBe(100);
        expect(cell.classList.contains('is-invalid')).toBe(false);
    });

    test('a page may refuse a step and keep it', async () => {
        const [cell] = grid(['']);
        let refuse = true;
        const save = cells({ refuseUndo: (input, value) => (refuse && value === '' ? 'Has a note.' : null) });

        await edit(cell, '40');
        await undo();
        expect(save).toHaveBeenCalledTimes(1);
        expect(showToast).toHaveBeenCalledWith('Has a note.', { variant: 'warning' });

        refuse = false;
        await undo();
        expect(save.mock.calls[1][1]).toBeNull();
    });
});
