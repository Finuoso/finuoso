import { describe, expect, it } from 'vitest';
import { previewPool, repaintRow, repaintSummary, sentence } from './giving';

function summaryCard() {
    document.body.innerHTML = `
        <div data-giving-summary data-state="under">
            <div data-giving="allocated"></div>
            <div data-giving="percent-of-pool"></div>
            <div data-giving="remainder-label"></div>
            <div data-giving="remainder"></div>
            <div data-giving="bar-fill" style="width: 10%"></div>
            <div data-giving="bar-overage" style="width: 0%"></div>
            <p data-giving="sentence"></p>
            <p data-giving="percent-warning" class="d-none"><span data-giving="percent-sum"></span></p>
            <div data-giving="over-moves" class="d-none"></div>
        </div>`;
    return document.querySelector('[data-giving-summary]');
}

const over = {
    pool: 1000, allocated: 1250, unallocated: 0, over: 250, percent_of_pool: 125,
    percent_sum: 115, percentages_exceed_pool: true, state: 'over',
    bar: { fill: 80, overage: 20 }, rows: {},
};

describe('repaintSummary', () => {
    it('writes the server figures and reveals the over-plan moves', () => {
        const card = summaryCard();
        repaintSummary(document, over);

        const node = (key) => card.querySelector(`[data-giving="${key}"]`);
        expect(card.dataset.state).toBe('over');
        expect(node('allocated').textContent).toBe('$1,250');
        expect(node('percent-of-pool').textContent).toBe('125% of plan');
        expect(node('remainder-label').textContent).toBe('Over plan by');
        expect(node('remainder').textContent).toBe('$250');
        expect(node('remainder').classList.contains('text-warning-emphasis')).toBe(true);
        expect(node('bar-fill').style.width).toBe('80%');
        expect(node('bar-overage').style.width).toBe('20%');
        expect(node('percent-warning').classList.contains('d-none')).toBe(false);
        expect(node('percent-sum').textContent).toBe('115');
        expect(node('over-moves').classList.contains('d-none')).toBe(false);
    });

    it('hides the moves again once the year is back under its plan', () => {
        const card = summaryCard();
        repaintSummary(document, over);
        repaintSummary(document, { ...over, allocated: 900, over: 0, unallocated: 100, percent_of_pool: 90,
            percentages_exceed_pool: false, state: 'under', bar: { fill: 90, overage: 0 } });

        expect(card.querySelector('[data-giving="over-moves"]').classList.contains('d-none')).toBe(true);
        expect(card.querySelector('[data-giving="remainder-label"]').textContent).toBe('Unallocated');
        expect(card.querySelector('[data-giving="sentence"]').textContent).toBe('$100 of your plan is not given to a cause yet.');
    });
});

describe('sentence', () => {
    it('never calls going over an error', () => {
        expect(sentence(over)).toContain('That is fine');
        expect(sentence({ state: 'full' })).toBe('Your plan is fully allocated.');
    });
});

describe('repaintRow', () => {
    it('takes the converted value and disables cadence for a percentage', () => {
        document.body.innerHTML = `
            <table><tr data-giving-row="7">
                <td><input data-giving-value value="500.00"></td>
                <td><select data-giving-mode><option value="amount">$</option><option value="percent">%</option></select></td>
                <td><select data-giving-cadence><option value="once"></option><option value="annual"></option></select></td>
                <td data-giving-annual></td><td data-giving-share></td>
            </tr></table>`;
        const row = document.querySelector('tr');

        repaintRow(row, {
            allocation: { mode: 'percent', value: '25.00', cadence: 'annual' },
            summary: { rows: { 7: { annual: 500, share: 25 } } },
        });

        expect(row.querySelector('[data-giving-value]').value).toBe('25.00');
        expect(row.querySelector('[data-giving-cadence]').disabled).toBe(true);
        expect(row.querySelector('[data-giving-annual]').textContent).toBe('$500');
        expect(row.querySelector('[data-giving-share]').textContent).toBe('25%');

        repaintRow(row, { allocation: null, summary: { rows: {} } });
        expect(row.querySelector('[data-giving-value]').value).toBe('');
        expect(row.querySelector('[data-giving-annual]').textContent).toBe('—');
    });
});

describe('previewPool', () => {
    const base = { base: 'budget', pct: 8, gross: null, fixed: null, budgetIncome: 80000, lineBudget: null, remaining: 9100 };

    it('works a share of income and what it leaves of Budget Remaining', () => {
        expect(previewPool({ ...base, source: 'income_share' })).toEqual({ pool: 6400, remaining: 2700 });
    });

    it('counts a linked line as giving the budget already holds', () => {
        expect(previewPool({ ...base, source: 'income_share', lineBudget: 1200 })).toEqual({ pool: 6400, remaining: 3900 });
    });

    it('answers nothing for a share of an income it does not have', () => {
        expect(previewPool({ ...base, source: 'income_share', base: 'gross' })).toEqual({ pool: null, remaining: null });
    });

    it('takes a fixed amount or the line itself as typed', () => {
        expect(previewPool({ ...base, source: 'fixed', fixed: 2500 }).pool).toBe(2500);
        expect(previewPool({ ...base, source: 'budget', lineBudget: 1800 })).toEqual({ pool: 1800, remaining: 9100 });
    });
});
