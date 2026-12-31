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

    it('takes a share of take-home pay when that is the base', () => {
        expect(previewPool({ ...base, source: 'income_share', base: 'take_home', takeHome: 60000 }).pool).toBe(4800);
        expect(previewPool({ ...base, source: 'income_share', base: 'take_home' }).pool).toBeNull();
    });

    it('takes a fixed amount or the line itself as typed', () => {
        expect(previewPool({ ...base, source: 'fixed', fixed: 2500 }).pool).toBe(2500);
        expect(previewPool({ ...base, source: 'budget', lineBudget: 1800 })).toEqual({ pool: 1800, remaining: 9100 });
    });
});

describe('previewLines', () => {
    const line = (source, value = null, budget = null) => ({ source, value, budget });

    it('gives the line that takes the rest whatever the others leave, wherever it is listed', () => {
        expect(previewLines({ pool: 6000, income: 60000, lines: [line('fixed', 1000), line('rest'), line('plan_share', 25), line('income_share', 2)] }))
            .toEqual({ amounts: [1000, 2300, 1500, 1200], offLine: 0, over: 0 });
    });

    it('leaves money on no line when none takes the rest', () => {
        expect(previewLines({ pool: 6000, income: null, lines: [line('budget', null, 4000), line('fixed', 1000)] }))
            .toEqual({ amounts: [4000, 1000], offLine: 1000, over: 0 });
    });

    it('says how far the lines run past the plan', () => {
        expect(previewLines({ pool: 3000, income: null, lines: [line('rest'), line('fixed', 3500)] }))
            .toEqual({ amounts: [0, 3500], offLine: 0, over: 500 });
    });

    it('answers nothing without a plan, and counts an unfinished line as nothing yet', () => {
        expect(previewLines({ pool: null, income: null, lines: [line('rest')] })).toBeNull();
        expect(previewLines({ pool: 100, income: null, lines: [line('rest'), line('income_share', 2)] }).amounts).toEqual([100, null]);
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
    const row = (i, source) => `<tr data-giving-line-row>
        <td><select data-giving-line-category name="lines[${i}][category_id]"><option value=""></option>
            <option value="1" data-budget="4000"></option><option value="2" data-budget="1200"></option></select></td>
        <td data-giving-takes><select data-giving-line-source name="lines[${i}][source]">
            ${['rest', 'plan_share', 'income_share', 'fixed', 'budget'].map((s) => `<option value="${s}" ${s === source ? 'selected' : ''}></option>`).join('')}</select>
            <div data-giving-line-figure><span data-giving-unit="fixed"></span><input data-giving-line-value><span data-giving-unit="percent"></span></div></td>
        <td data-giving-line-budget></td><td data-giving-line-amount></td><td><button type="button" data-giving-line-remove></button></td></tr>`;

    function mount() {
        document.body.innerHTML = `<form id="givingAmountForm" data-budget-income="60000" data-remaining="9000">
            <input type="radio" data-giving-source name="pool_source" value="fixed" checked>
            <input type="radio" data-giving-source name="pool_source" value="budget">
            <input type="radio" data-giving-base name="base" value="budget" checked>
            <div data-giving-income><input name="gross"></div>
            <input data-giving-pct-range type="range"><input data-giving-pct><input name="amount" value="6,000">
            <table><tbody data-giving-lines data-next="1">${row(0, 'rest')}</tbody></table>
            <template id="givingLineTemplate">${row('__i__')}</template>
            <button type="button" data-giving-line-add></button><span data-giving-lines-status></span>
        </form><i data-giving-preview="pool"></i><i data-giving-preview="monthly"></i><i data-giving-preview="remaining"></i>`;
        initGiving(document);
    }
    const rows = () => [...document.querySelectorAll('[data-giving-line-row]')];
    const at = (i, key) => rows()[i].querySelector(`[data-giving-${key}]`);
    const set = (node, value) => { node.value = value; node.dispatchEvent(new Event('input', { bubbles: true })); };
    const status = () => document.querySelector('[data-giving-lines-status]').textContent;
    const add = () => document.querySelector('[data-giving-line-add]').click();

    it('adds a line and splits the plan as it is typed', () => {
        mount();
        expect(status()).toBe('');
        set(at(0, 'line-category'), '1');
        expect(at(0, 'line-amount').textContent).toBe('$6,000');
        expect(at(0, 'line-budget').textContent).toBe('$4,000');
        expect(status()).toBe('All $6,000 is on this line.');

        add();
        expect(at(1, 'line-category').name).toBe('lines[1][category_id]');
        expect(at(1, 'line-source').value).toBe('plan_share');
        set(at(1, 'line-category'), '2');
        set(at(1, 'line-value'), '25');
        expect(rows().map((r) => r.querySelector('[data-giving-line-amount]').textContent)).toEqual(['$4,500', '$1,500']);
        expect(document.querySelector('[data-giving-preview="remaining"]').textContent).toContain('$8,200');

        set(at(1, 'line-source'), 'income_share');
        expect(document.querySelector('[data-giving-income]').classList.contains('d-none')).toBe(false);
        expect(status()).toContain('$9,000 more than your plan');
    });

    it('offers a category once and the rest of the plan to one line, and frees both again', () => {
        mount();
        set(at(0, 'line-category'), '1');
        add();
        expect(at(1, 'line-category').querySelector('[value="1"]').disabled).toBe(true);
        expect(at(1, 'line-source').querySelector('[value="rest"]').disabled).toBe(true);
        expect(at(0, 'line-source').querySelector('[value="rest"]').disabled).toBe(false);

        at(0, 'line-remove').click();
        expect(at(0, 'line-category').querySelector('[value="1"]').disabled).toBe(false);
        expect(at(0, 'line-source').querySelector('[value="rest"]').disabled).toBe(false);
        add();
        expect(at(1, 'line-source').value).toBe('rest');
    });

    it('says plainly what is on no line', () => {
        mount();
        set(at(0, 'line-category'), '1');
        set(at(0, 'line-source'), 'budget');
        expect(status()).toBe('$4,000 of $6,000 is on a line. The other $2,000 is over and above what you budgeted.');
        expect(document.querySelector('[data-giving-lines-status]').classList.contains('text-warning-emphasis')).toBe(false);
    });

    it('sums the lines for a plan read off the budget, and hides what each takes', () => {
        mount();
        set(at(0, 'line-category'), '1');
        add();
        set(at(1, 'line-category'), '2');
        document.querySelector('[value="budget"][data-giving-source]').checked = true;
        document.querySelector('#givingAmountForm').dispatchEvent(new Event('change'));

        expect(document.querySelector('[data-giving-preview="pool"]').textContent).toBe('$5,200');
        expect(at(1, 'line-amount').textContent).toBe('$1,200');
        expect(at(1, 'takes').classList.contains('d-none')).toBe(true);
    });
});
