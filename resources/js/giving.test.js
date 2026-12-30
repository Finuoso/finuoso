import { describe, expect, it } from 'vitest';
import { initGiving, previewLines, previewPool, repaintLines, repaintRow, repaintSummary, sentence } from './giving';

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
        expect(row.querySelector('[data-giving-annual]').dataset.sortValue).toBe('500');
        expect(row.querySelector('[data-giving-share]').dataset.sortValue).toBe('25');

        repaintRow(row, { allocation: null, summary: { rows: {} } });
        expect(row.querySelector('[data-giving-value]').value).toBe('');
        expect(row.querySelector('[data-giving-annual]').textContent).toBe('—');
        expect(row.querySelector('[data-giving-annual]').dataset.sortValue).toBe('');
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

describe('previewLines', () => {
    const line = (source, value = null, budget = null) => ({ source, value, budget });

    it('gives the main line whatever the others leave', () => {
        const lines = previewLines({ pool: 6000, income: 60000, main: line(''), extras: [line('fixed', 1000), line('plan_share', 25), line('income_share', 2)] });
        expect(lines).toEqual({ main: 2300, extras: [1000, 1500, 1200], offLine: 0, over: 0 });
    });

    it('leaves the rest on no line once the main line is held to its budget', () => {
        expect(previewLines({ pool: 6000, income: null, main: line('budget', null, 4000), extras: [line('fixed', 1000)] }))
            .toEqual({ main: 4000, extras: [1000], offLine: 1000, over: 0 });
    });

    it('says how far the lines run past the plan', () => {
        expect(previewLines({ pool: 3000, income: null, main: line(''), extras: [line('fixed', 3500)] }))
            .toEqual({ main: 0, extras: [3500], offLine: 0, over: 500 });
        expect(previewLines({ pool: 5000, income: null, main: line('budget', null, 4000), extras: [line('fixed', 2500)] }).over).toBe(1500);
    });

    it('answers nothing without a plan, and counts an unfinished line as nothing yet', () => {
        expect(previewLines({ pool: null, income: null, main: line(''), extras: [] })).toBeNull();
        expect(previewLines({ pool: 100, income: null, main: line(''), extras: [line('income_share', 2)] }).main).toBe(100);
    });
});

describe('repaintLines', () => {
    it('turns a line amber past its share, and never the money on no line', () => {
        const used = (id) => `<span data-giving-line-used="${id}"><span data-giving-line-figures></span></span>`;
        document.body.innerHTML = used(3) + used('none');
        repaintLines(document, { lines: [{ id: 3, used: 1200, planned: 1000, over: 200 }], off_line: 500, off_line_used: 700 });

        const node = (id) => document.querySelector(`[data-giving-line-used="${id}"]`);
        expect(node(3).textContent).toBe('$1,200 of $1,000');
        expect(node(3).classList.contains('text-warning-emphasis')).toBe(true);
        expect(node('none').textContent).toBe('$700 of $500');
        expect(node('none').classList.contains('text-warning-emphasis')).toBe(false);
    });
});

describe('the How much form', () => {
    const share = (name) => `<div data-giving-line-share><select data-giving-line-source name="${name}">
        ${name === 'main_source' ? '<option value=""></option>' : ''}<option value="plan_share"></option><option value="income_share"></option>
        <option value="fixed"></option><option value="budget"></option></select>
        <div data-giving-line-figure><span data-giving-unit="fixed"></span><input data-giving-line-value><span data-giving-unit="percent"></span></div></div>`;
    const options = '<option value=""></option><option value="1" data-budget="4000"></option><option value="2" data-budget="1200"></option>';
    const row = `<div data-giving-line-row><select data-giving-line-category name="lines[__i__][category_id]">${options}</select>
        <button type="button" data-giving-line-remove></button>${share('lines[__i__][source]')}<span data-giving-line-amount></span></div>`;

    function mount() {
        document.body.innerHTML = `<form id="givingAmountForm" data-budget-income="60000" data-remaining="9000">
            <input type="radio" data-giving-source name="pool_source" value="fixed" checked>
            <input type="radio" data-giving-source name="pool_source" value="budget">
            <input type="radio" data-giving-base name="base" value="budget" checked>
            <div data-giving-income><input name="gross"></div>
            <input data-giving-pct-range type="range"><input data-giving-pct><input name="amount" value="6,000">
            <select data-giving-category>${options}</select>
            <div data-giving-main>${share('main_source')}<span data-giving-main-amount></span></div>
            <div data-giving-lines data-next="0"></div><template id="givingLineTemplate">${row}</template>
            <button type="button" data-giving-line-add></button><p data-giving-lines-status></p>
        </form><i data-giving-preview="pool"></i><i data-giving-preview="monthly"></i><i data-giving-preview="remaining"></i>`;
        initGiving(document);
    }
    const $ = (selector) => document.querySelector(selector);
    const set = (node, value) => { node.value = value; node.dispatchEvent(new Event('input', { bubbles: true })); };

    it('adds a line, splits the plan as it is typed, and takes the line away again', () => {
        mount();
        set($('[data-giving-category]'), '1');
        expect($('[data-giving-main-amount]').textContent).toBe('$6,000');

        $('[data-giving-line-add]').click();
        const line = $('[data-giving-line-row]');
        expect(line.querySelector('[data-giving-line-category]').name).toBe('lines[0][category_id]');
        set(line.querySelector('[data-giving-line-category]'), '2');
        set(line.querySelector('[data-giving-line-value]'), '25');
        expect(line.querySelector('[data-giving-line-amount]').textContent).toBe('$1,500');
        expect($('[data-giving-main-amount]').textContent).toBe('$4,500');
        expect($('[data-giving-preview="remaining"]').textContent).toContain('$8,200');
        expect($('[data-giving-income]').classList.contains('d-none')).toBe(true);

        set(line.querySelector('[data-giving-line-source]'), 'income_share');
        expect($('[data-giving-income]').classList.contains('d-none')).toBe(false);
        expect($('[data-giving-lines-status]').textContent).toContain('$9,000 more than your plan');

        line.querySelector('[data-giving-line-remove]').click();
        set($('[name="main_source"]'), 'budget');
        expect($('[data-giving-lines-status]').textContent).toBe('$2,000 is not on a line: over and above what you budgeted.');
    });

    it('sums the lines for a plan read off the budget, and hides their shares', () => {
        mount();
        set($('[data-giving-category]'), '1');
        $('[data-giving-line-add]').click();
        set($('[data-giving-line-category]'), '2');
        $('[value="budget"][data-giving-source]').checked = true;
        $('#givingAmountForm').dispatchEvent(new Event('change'));

        expect($('[data-giving-preview="pool"]').textContent).toBe('$5,200');
        expect($('[data-giving-line-amount]').textContent).toBe('$1,200');
        expect($('[data-giving-line-row] [data-giving-line-share]').classList.contains('d-none')).toBe(true);
    });
});
