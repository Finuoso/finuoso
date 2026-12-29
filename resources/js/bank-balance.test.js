// The ledger's "Doesn't match your bank?" dialog: the sentence that says what
// Set Balance would do, and what the dialog shows for the figures it fetched.

import { beforeEach, describe, expect, test, vi } from 'vitest';
import { describeBankBalance, initBankBalance } from './bank-balance';

const base = { figure: 1000, cleared: 1240, later: 0, uncleared: 0, day: 'Dec 29', owed: false };

describe('describeBankBalance', () => {
    test('says nothing until there is a figure', () => {
        expect(describeBankBalance({ ...base, figure: NaN })).toEqual({ changes: false, lines: [] });
    });

    test('names the cleared balance before and after', () => {
        expect(describeBankBalance(base)).toEqual({
            changes: true,
            lines: ['Your cleared balance changes from $1,240.00 to $1,000.00. Your transactions stay the same.'],
        });
    });

    test('has nothing to change when the two agree, compared in cents', () => {
        expect(describeBankBalance({ ...base, figure: 0.3, cleared: 0.1 + 0.2 }).changes).toBe(false);
    });

    test('takes what is owed as typed and shows it as the page does', () => {
        expect(describeBankBalance({ ...base, figure: 350, cleared: -300, owed: true }).lines[0])
            .toContain('from -$300.00 to -$350.00');
    });

    test('says why the result is not the figure typed when later rows count too', () => {
        const { lines } = describeBankBalance({ ...base, later: -20 });
        expect(lines[0]).toContain('from $1,220.00 to $980.00');
        expect(lines[1]).toBe('That counts -$20.00 of cleared transactions dated after Dec 29.');
    });

    test('counts the uncleared rows it leaves out', () => {
        expect(describeBankBalance({ ...base, uncleared: 1 }).lines.at(-1)).toContain('1 uncleared transaction isn’t counted');
        expect(describeBankBalance({ ...base, uncleared: 3 }).lines.at(-1)).toContain('3 uncleared transactions aren’t counted');
    });
});

describe('the dialog', () => {
    const el = (id) => document.getElementById(id);
    const figures = { day: 'Dec 29', cleared: '1240.00', later: '0.00', uncleared: 0, reported: null, held: 0, needs_sync: false };
    const fetchFigures = vi.fn();
    const open = async (answer) => {
        fetchFigures.mockImplementationOnce(() => (answer instanceof Error ? Promise.reject(answer) : Promise.resolve(answer)));
        el('bankBalanceModal').dispatchEvent(new Event('show.bs.modal'));
        await new Promise((r) => { setTimeout(r); });
    };
    const type = (value) => {
        el('bankBalance').value = value;
        el('bankBalance').dispatchEvent(new Event('input'));
    };
    const draw = (owed = '') => {
        document.body.innerHTML = `
            <div id="bankBalanceModal" data-url="/accounts/7/bank-balance" data-owed="${owed}"><form>
                <input type="hidden" id="bankBalanceCleared"><p id="bankBalanceNotice"></p>
                <div id="bankBalanceFields" class="d-none">
                    <p id="bankBalanceHeld"><span></span></p><span id="bankBalanceDay"></span>
                    <input id="bankBalance"><button type="button" id="bankBalanceUse"></button>
                    <div id="bankBalanceEffect"></div>
                </div>
                <button type="submit" id="bankBalanceSave" disabled></button>
            </form></div>`;
        fetchFigures.mockReset();
        initBankBalance(fetchFigures);
    };

    beforeEach(() => draw());

    test('fetches as it opens, and saves only a figure that changes something', async () => {
        await open(figures);
        expect(fetchFigures).toHaveBeenCalledWith('/accounts/7/bank-balance');
        expect(el('bankBalanceFields').classList).not.toContain('d-none');
        expect(el('bankBalanceDay').textContent).toBe('today');
        expect(el('bankBalanceCleared').value).toBe('1240.00');
        expect(el('bankBalanceSave').disabled).toBe(true);
        type('1000');
        expect(el('bankBalanceEffect').textContent).toContain('to $1,000.00');
        expect(el('bankBalanceSave').disabled).toBe(false);
        type('1240');
        expect(el('bankBalanceSave').disabled).toBe(true);
    });

    test('the field takes the focus back once the dialog has slid in', async () => {
        await open(figures);
        document.activeElement.blur();
        el('bankBalanceModal').dispatchEvent(new Event('shown.bs.modal'));
        expect(document.activeElement).toBe(el('bankBalance'));
    });

    test('opening it again forgets the last figure', async () => {
        await open(figures);
        type('1000');
        await open(figures);
        expect(el('bankBalance').value).toBe('');
        expect(el('bankBalanceSave').disabled).toBe(true);
    });

    test('a fed ledger offers the figure its bank reported, never filling it in unasked', async () => {
        draw('1');
        await open({ ...figures, day: 'Dec 28', cleared: '-300.00', reported: '-350.00', held: 2 });
        expect(el('bankBalance').value).toBe('');
        expect(el('bankBalanceDay').textContent).toBe('on Dec 28, when it last synced');
        expect(el('bankBalanceHeld').textContent).toContain('2 transactions from your bank are waiting');
        expect(el('bankBalanceUse').textContent).toBe('Use $350.00, what your bank reported');
        el('bankBalanceUse').click();
        expect(el('bankBalance').value).toBe('350.00');
        expect(el('bankBalanceSave').disabled).toBe(false);
    });

    test.each([
        ['a quiet feed', { ...figures, needs_sync: true }, 'Sync it'],
        ['a failed read', new Error('offline'), 'Could not load'],
    ])('%s shows a sentence and no field', async (_, answer, sentence) => {
        await open(answer);
        expect(el('bankBalanceNotice').textContent).toContain(sentence);
        expect(el('bankBalanceFields').classList).toContain('d-none');
        expect(el('bankBalanceSave').disabled).toBe(true);
    });
});
