// The payment axis's funding readout: which pool pays for the payment under the
// handle, and how much of that pool is left.
//
// It is the only thing on either surface that answers "where is this money
// coming from", and every case here has been wrong on screen or absent from it
// — see the range-input rule in docs/frontend-rules.md. The PHP suite renders the
// Blade that loads this module and never runs a line of it, so this file is the
// only cover the sentence has.

import { afterEach, beforeEach, describe, expect, test, vi } from 'vitest';
import { initPaymentCurve } from './payment-curve';

// jsdom implements neither layout nor ResizeObserver. draw() already falls back
// to 640 for a zero clientWidth, but mount() constructs an observer
// unconditionally and would throw before the readout is ever written.
beforeEach(() => {
    vi.stubGlobal('ResizeObserver', class {
        observe() {}

        disconnect() {}
    });

    document.body.innerHTML = `
        <div id="paymentCurveLegend"></div>
        <div id="paymentCurve"></div>
        <div id="paymentCurveBands"></div>
        <input type="range" id="paymentSlider">
        <p id="paymentReadout"></p>`;
});

afterEach(() => {
    vi.unstubAllGlobals();
    document.body.innerHTML = '';
});

/**
 * A four-point axis whose tiers are stated outright rather than derived — the
 * server decides them (PaymentCapacity::tierAt), and this module only reads
 * what it is handed.
 *
 * committed 500, debt budget 300 on top (ceiling 800), unallocated 1,200 more
 * (funded ceiling 2,000), then savings.
 */
function curve(overrides = {}) {
    const value = (cost) => ({ total_cost: cost, total_interest: cost, months: 24, debt_free_date: 'Jan 2029' });

    return {
        points: [500, 650, 800, 1400, 2000, 2600],
        selected: 0,
        current_index: 0,
        floor: 500,
        top: 2600,
        tiers: ['debt_budget', 'debt_budget', 'debt_budget', 'unallocated', 'unallocated', 'savings_in_goals'],
        draw: [0, 0, 0, 0, 0, 600],
        zones: [],
        markers: [],
        series: [{ key: 'now', label: 'Current course', slot: 1, available_from: 500, values: [
            value(9000), value(7000), value(6000), value(4000), value(3000), value(2500),
        ] }],
        capacity: {
            blind: false,
            committed: 500,
            debt_budget: 300,
            unallocated: 1200,
            savings: 7400,
            savings_past_target: 0,
            budget_ceiling: 800,
            funded_ceiling: 2000,
        },
        copy: { clears: 'the balance clears', never_clears: 'the balance never clears' },
        ...overrides,
    };
}

/** Render at one sampled index and return the settled readout text. */
function readoutAt(index, overrides = {}) {
    initPaymentCurve(curve({ selected: index, ...overrides }));

    return document.getElementById('paymentReadout').textContent;
}

describe('the payment never appears in the readout', () => {
    // The impact row above names it live while this paragraph is debounced by
    // ANNOUNCE_DELAY, so printing it here showed two disagreeing figures a line
    // apart for the whole of every drag.
    test('no tier repeats the amount under the handle', () => {
        for (const index of [0, 2, 3, 5]) {
            document.getElementById('paymentReadout').textContent = '';
            expect(readoutAt(index)).not.toMatch(/\$(500|800|1,400|2,600)\b/);
        }
    });
});

describe('the debt-budget tier', () => {
    test('names how much of the debt budget is still unspent', () => {
        expect(readoutAt(0)).toBe(
            'This is inside what you already budget for debt, with $300/mo of that budget still unspent.',
        );
    });

    test('says so plainly when the payment spends the budget exactly', () => {
        // 800 is the budget ceiling: nothing left to name, and "with $0/mo
        // still unspent" is a worse sentence than not offering one.
        expect(readoutAt(2)).toBe('This is exactly what you budget for debt.');
    });

    test('claims no budget when there is no headroom to claim', () => {
        // debt_budget null is "nothing linked, or linked to an unbudgeted
        // category" — the ceiling is just `committed`, so the floor is the only
        // payment in this tier and there is no surplus.
        const text = readoutAt(0, {
            capacity: { ...curve().capacity, debt_budget: null, budget_ceiling: 500 },
        });

        expect(text).toBe('This is what your debts already cost you.');
    });
});

describe('the unallocated tier', () => {
    test('names the overage and what is left before savings', () => {
        expect(readoutAt(3)).toBe(
            'This is $600/mo more than you budget for debt, out of income you have not budgeted '
            + 'anywhere. There is $600/mo of that left before this starts coming out of savings.',
        );
    });

    test('points at the unfunded band instead when there are no savings', () => {
        // With savings null, tierAt() returns Unfunded rather than Savings above
        // the funded ceiling — so promising savings next names a pool that does
        // not exist.
        const text = readoutAt(3, { capacity: { ...curve().capacity, savings: null } });

        expect(text).toContain('before this goes beyond what your budget can fund.');
        expect(text).not.toContain('savings');
    });

    test('says the last of it when the payment reaches the funded ceiling', () => {
        expect(readoutAt(4)).toContain('That is the last of it — anything more comes out of savings.');
    });
});

describe('the savings tiers', () => {
    test('keeps its draw and runway sentence', () => {
        // Nothing past a target, so there is no second clause: the whole draw
        // is goal money and the sentence above has already said so.
        expect(readoutAt(5)).toBe(
            'This draws $600/mo from savings. $7,400.00 covers that for 12 months, and the balance '
            + 'clears in 24.',
        );
    });

    test('names how long the spare part lasts before a goal pays', () => {
        // $2,400 past a target against a $600/mo draw is four months of spare
        // money, then it starts costing a goal.
        const text = readoutAt(5, {
            capacity: { ...curve().capacity, savings_past_target: 2400 },
        });

        expect(text).toContain('$2,400.00 of your savings is past its target');
        expect(text).toContain('covers 4 of those months');
    });

    test('says no goal is short when the whole draw is spare money', () => {
        const text = readoutAt(5, {
            tiers: [...curve().tiers.slice(0, 5), 'savings_past_target'],
            capacity: { ...curve().capacity, savings_past_target: 7400 },
        });

        expect(text).toContain('no goal is short because of it');
    });

    test('still reads as a savings draw in either half', () => {
        const text = readoutAt(5, {
            tiers: [...curve().tiers.slice(0, 5), 'savings_past_target'],
            capacity: { ...curve().capacity, savings_past_target: 7400 },
        });

        expect(text).toContain('This draws $600/mo from savings.');
        expect(text).not.toContain('beyond what your budget can fund');
    });
});

describe('a blind capacity', () => {
    // No bands are drawn at all, and the funding-gap alert at the top of the
    // partial is already saying why — so an empty live region is worse than no
    // live region.
    test('hides the paragraph rather than leaving it empty', () => {
        initPaymentCurve(curve({ capacity: { blind: true } }));

        const el = document.getElementById('paymentReadout');
        expect(el.hidden).toBe(true);
        expect(el.textContent).toBe('');
    });
});

describe('the marker labels', () => {
    // The debt Overview's own case: today's payment, a plan's own payment and
    // the funded ceiling within $75, and a fourth plan $400 on. The labels
    // alternated between two heights, so the first three printed over each
    // other. Widths here are viz.js's jsdom estimate, since jsdom measures no
    // text; the browser measures the real ones.
    const markers = [
        { key: 'minimum', payment: 3200, label: 'What you pay now' },
        { key: 'plan-2', payment: 3250, label: 'Move the Visa to a 0% card', slot: 3 },
        { key: 'funded', payment: 3275, label: 'What your budget covers' },
        { key: 'plan-1', payment: 3600, label: 'Avalanche, another $400 a month', slot: 2 },
    ];
    const close = { floor: 3145, top: 6300, points: [3145, 3200, 3250, 3275, 3600, 6300], markers };

    function labels() {
        return [...document.querySelectorAll('#paymentCurve text.viz-marker-label')].map((node) => ({
            start: Number(node.getAttribute('x')),
            end: Number(node.getAttribute('x')) + node.textContent.length * 6.3,
            y: Number(node.getAttribute('y')),
        }));
    }

    test('no two in one row overprint', () => {
        initPaymentCurve(curve(close));

        const drawn = labels();
        expect(drawn).toHaveLength(4);
        drawn.forEach((a, i) => drawn.slice(i + 1).forEach((b) => {
            if (a.y !== b.y) return;
            expect(a.end <= b.start || b.end <= a.start).toBe(true);
        }));
        expect(new Set(drawn.map((d) => d.y)).size).toBeGreaterThan(1);
    });

    test('every row sits above the plot, inside the drawing', () => {
        initPaymentCurve(curve(close));

        const plotTop = Number(document.querySelector('#paymentCurve line.viz-marker').getAttribute('y1'));
        for (const label of labels()) {
            expect(label.y).toBeLessThan(plotTop);
            expect(label.y).toBeGreaterThan(8);
        }
    });

    test('keeps the drawing its reserved height however many rows it takes', () => {
        // app.scss reserves .payment-curve's 300px; the rows come out of the plot.
        initPaymentCurve(curve(close));

        expect(document.querySelector('#paymentCurve svg').getAttribute('height')).toBe('300');
    });
});

describe('the commit button', () => {
    const commit = (committed, index) => {
        document.body.insertAdjacentHTML(
            'beforeend', `<button data-curve-commit data-curve-committed="${committed}"></button>`,
        );
        initPaymentCurve(curve({ selected: index }));

        return document.querySelector('[data-curve-commit]');
    };

    test('offers nothing on the amount already stored, and offers again off it', () => {
        const button = commit('800.00', 2);
        expect(button.disabled).toBe(true);
        expect(button.textContent).toBe('$800 is your monthly amount');

        const slider = document.getElementById('paymentSlider');
        slider.value = '1400';
        slider.dispatchEvent(new Event('input'));
        expect(button.disabled).toBe(false);
        expect(button.textContent).toBe('Set $1,400 as my monthly amount');
    });

    test('offers the opening amount when nothing is stored', () => {
        const button = commit('', 0);
        expect(button.disabled).toBe(false);
        expect(button.textContent).toBe('Set $500 as my monthly amount');
    });
});
