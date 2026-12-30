// The retirement axis's funding bands: which pool pays for the contribution
// under the handle.
//
// The bands and the chip are the only thing on this page that answers "where
// would this money come from", and until they were drawn the key strip listed
// three shadings that appeared nowhere. The PHP suite renders the Blade that
// loads this module and never runs a line of it, so this file is the only cover
// the chip has — the band gradient itself is server-rendered and is pinned in
// RetirementPageTest.

import { afterEach, beforeEach, describe, expect, test, vi } from 'vitest';
import {
    initRetirementChart, matchUnclaimed, pieceAt, requiredContribution, visibleEnd,
} from './retirement-chart';

// jsdom implements neither layout nor ResizeObserver. draw() already falls back
// to 720 for a zero clientWidth, but mount() constructs an observer
// unconditionally and would throw before the chip is ever written.
beforeEach(() => {
    vi.stubGlobal('ResizeObserver', class {
        observe() {}

        disconnect() {}
    });

    document.body.innerHTML = `
        <div id="retirementChartLegend"></div>
        <div id="retirementChart"></div>
        <div id="retirementChartKey" hidden></div>
        <span id="contributionValue"></span>
        <span id="spendValue"></span>
        <span data-contribution-tier hidden></span>
        <span id="spendFutureValue"></span>
        <div class="retirement-contribution-track">
            <div class="retirement-contribution-scale">
                <span class="retirement-contribution-danger" data-zone="required" hidden></span>
                <span class="retirement-contribution-mark" data-mark="current" style="left: 0%">
                    <span class="retirement-contribution-mark-label">What you contribute now $0/mo</span>
                </span>
                <span class="retirement-contribution-mark" data-mark="required" style="left: 50%">
                    <span class="retirement-contribution-mark-label">Min to support spend $400/mo</span>
                </span>
            </div>
        </div>
        <div class="retirement-spend-scale">
            <span class="retirement-spend-danger" data-zone="sustainable" hidden></span>
            <span class="retirement-spend-mark" data-mark="sustainable" style="bottom: 50%">
                <span class="retirement-spend-mark-label">Max funding supports $50/mo</span>
            </span>
        </div>
        <input type="range" id="contributionSlider">
        <input type="range" id="spendSlider">
        <div id="retirementChartBands"></div>
        <p id="retirementReadout"></p>`;
});

afterEach(() => {
    vi.unstubAllGlobals();
    document.body.innerHTML = '';
});

const TIER_LABELS = {
    debt_budget: 'Budgeted for retirement',
    unallocated: 'Uses unallocated income',
    savings: 'Drawn from savings',
    unfunded: 'Beyond what we can see funding',
};

/**
 * A five-point contribution axis whose tiers are stated outright rather than
 * derived — the server decides them (PaymentCapacity::tierAt), and this module
 * only reads what it is handed.
 *
 * Contributing 0 or 200 is already happening; 400 and 600 draw on unallocated
 * income; 800 is past anything the budget can show funding for.
 */
function curve(overrides = {}) {
    const contribution = {
        floor: 0,
        top: 800,
        points: [0, 200, 400, 600, 800],
        selected: 0,
        current: 0,
        tiers: ['debt_budget', 'debt_budget', 'unallocated', 'unallocated', 'unfunded'],
        zones: [
            { tier: 'debt_budget', from: 0, to: 200 },
            { tier: 'unallocated', from: 200, to: 600 },
            { tier: 'unfunded', from: 600, to: 800 },
        ],
        markers: [],
        tier_labels: TIER_LABELS,
        capacity: { blind: false },
        ...(overrides.contribution ?? {}),
    };

    return {
        years: [2026, 2027, 2028],
        birth_year: 1985,
        retirement_year: 2028,
        target_amount: 0,
        milestones: [],
        series: [{
            key: 'now',
            label: 'Current course',
            slot: 1,
            retirement_offset: 2,
            a_at_retirement: 1000,
            b_at_retirement: 12,
            a: [0, 500, 1000],
            b: [0, 6, 12],
            d: [0, 0, 0],
        }],
        spend: {
            floor: 0, top: 100, points: [0, 50, 100], selected: 0, current: 0,
            markers: [], inflation_factor: 2,
        },
        ...overrides,
        contribution,
    };
}

const chip = () => document.querySelector('[data-contribution-tier]');
const bandLabels = () => [...document.querySelectorAll('#retirementChartBands .payment-band-item')]
    .map((el) => el.textContent);

describe('the pot a sentence names at retirement', () => {
    // Retiring a quarter into the second year: the January sample before it
    // (500) is gross and three months early, and the exact-month pair (850,
    // net of the merge's tax) is what the Outlook and the course table print.
    const offCycle = () => curve({
        series: [{
            key: 'now',
            label: 'Current course',
            slot: 1,
            retirement_offset: 1.25,
            a_at_retirement: 850,
            b_at_retirement: 12,
            a: [0, 500, 1000],
            b: [0, 6, 12],
            d: [0, 0, 0],
        }],
    });

    test('the readout quotes the exact retirement month, not the nearest January', () => {
        initRetirementChart(offCycle());

        const text = document.getElementById('retirementReadout').textContent;
        expect(text).toContain('Current course reaches $850 by 2028');
        expect(text).not.toContain('$500');
    });

    test('the chart description quotes the same figure', () => {
        initRetirementChart(offCycle());

        const label = document.querySelector('#retirementChart [aria-label]').getAttribute('aria-label');
        expect(label).toContain('Current course reaches $850,');
    });
});

describe('a plan with nothing saved', () => {
    const empty = (b) => curve({
        series: [{
            key: 'now', label: 'Current course', slot: 1, retirement_offset: 1,
            a_at_retirement: 0, b_at_retirement: b[1], a: [0, 0, 0], b, d: [0, 0, 12],
        }],
        spend: { floor: 0, top: 100, points: [0, 50, 100], selected: 1, current: 50, markers: [], inflation_factor: 2 },
    });

    beforeEach(() => {
        document.body.insertAdjacentHTML('beforeend', '<table><tr><td class="stack-half" data-course-depleted="now"></td></tr></table>');
    });

    test('has not run out, in the table, the readout or the chart description', () => {
        initRetirementChart(empty([0, 12, 24]));

        const cell = document.querySelector('[data-course-depleted]');
        expect(cell.textContent).toBe('Nothing saved yet');
        expect(cell.classList.contains('text-danger')).toBe(false);
        expect(cell.classList.contains('stack-half')).toBe(true);
        expect(document.getElementById('retirementReadout').textContent).toContain('Nothing saved yet');
        expect(document.querySelector('#retirementChart [aria-label]').getAttribute('aria-label'))
            .toContain('has nothing saved yet');
    });

    // The empty scale's $500 gridline ran into the spend handle beside the plot
    // and read as its value.
    test('labels only $0 until there is a balance to measure', () => {
        const labels = () => [...document.querySelectorAll('#retirementChart .viz-tick[text-anchor="end"]')]
            .map((el) => el.textContent);

        initRetirementChart(empty([0, 12, 24]));
        expect(labels()).toEqual(['$0']);

        const slider = document.getElementById('contributionSlider');
        slider.value = '200';
        slider.dispatchEvent(new Event('input'));
        expect(labels().length).toBeGreaterThan(1);
    });

    test('answers with a year once the handle puts money in', () => {
        initRetirementChart(empty([0, 1, 1]));

        const slider = document.getElementById('contributionSlider');
        slider.value = '200';
        slider.dispatchEvent(new Event('input'));

        expect(document.querySelector('[data-course-depleted]').textContent).toContain('2028');
    });
});

describe('the funding key', () => {
    test('names each tier the contribution grid crosses, in the payload\'s own words', () => {
        initRetirementChart(curve());

        // Not "your debt budget": RetirementAxis ships its own tier_labels
        // because the lowest band here is the budget line funding the accounts.
        expect(bandLabels()).toEqual([
            'Budgeted for retirement',
            'Uses unallocated income',
            'Beyond what we can see funding',
        ]);
    });

    test('lists a tier once even when the axis re-enters it', () => {
        initRetirementChart(curve({
            contribution: {
                zones: [
                    { tier: 'debt_budget', from: 0, to: 200 },
                    { tier: 'unallocated', from: 200, to: 600 },
                    { tier: 'debt_budget', from: 600, to: 800 },
                ],
            },
        }));

        expect(bandLabels()).toEqual(['Budgeted for retirement', 'Uses unallocated income']);
    });
});

describe('the tier chip', () => {
    test('names no pool for money already going in from outside the budget', () => {
        initRetirementChart(curve({ contribution: { unbudgeted_to: 400, selected: 2, current: 400 } }));

        expect(chip().textContent).toBe('Not in your budget');
        expect(chip().dataset.tier).toBe('unallocated');

        const slider = document.getElementById('contributionSlider');
        slider.value = '600';
        slider.dispatchEvent(new Event('input'));

        expect(chip().textContent).toBe('Uses unallocated income');
    });

    test('opens on the tier the handle opens in', () => {
        initRetirementChart(curve());

        expect(chip().hidden).toBe(false);
        expect(chip().dataset.tier).toBe('debt_budget');
        expect(chip().textContent).toBe('Budgeted for retirement');
    });

    test('follows the handle across a zone boundary', () => {
        initRetirementChart(curve());

        const slider = document.getElementById('contributionSlider');
        slider.value = '600';
        slider.dispatchEvent(new Event('input'));

        expect(chip().dataset.tier).toBe('unallocated');
        expect(chip().textContent).toBe('Uses unallocated income');

        slider.value = '800';
        slider.dispatchEvent(new Event('input'));

        expect(chip().dataset.tier).toBe('unfunded');
        expect(chip().textContent).toBe('Beyond what we can see funding');
    });

    // A capacity with no budget behind it draws no bands at all rather than
    // guessing, so there is no band for a chip to name either — and the alert
    // above the chart is already saying why.
    test('stays hidden when the capacity is blind', () => {
        initRetirementChart(curve({
            contribution: { zones: [], capacity: { blind: true } },
        }));

        expect(chip().hidden).toBe(true);
        expect(chip().textContent).toBe('');
        expect(bandLabels()).toEqual([]);
    });
});

/**
 * The two events the form and the worksheet reach this module through. They are
 * bound to `document`, which outlives a test, so every instance an earlier test
 * mounted is still listening — these therefore assert only on elements each
 * instance captured for itself (its own sliders and value labels), never on the
 * document-wide chip or course table that a stale instance would also write.
 * Listeners fire in registration order, so the live instance is the last word
 * on anything it does own.
 */
describe('the event contract', () => {
    test('a pushed spend figure lands exactly, even between two samples', () => {
        initRetirementChart(curve());

        document.dispatchEvent(new CustomEvent('retirement:set-spend', { detail: { value: 37 } }));

        // Not 50, which is what snapping to the nearest sample would give. The
        // worksheet's rows are what gets stored, so a handle that rounded away
        // from them would make the confirm modal quote a figure the commit
        // does not write.
        expect(document.getElementById('spendSlider').value).toBe('37');
        expect(document.getElementById('spendValue').textContent).toBe('$37');
    });

    test('a pushed figure above the axis widens it rather than being clamped', () => {
        initRetirementChart(curve());

        document.dispatchEvent(new CustomEvent('retirement:set-spend', { detail: { value: 4200 } }));

        const slider = document.getElementById('spendSlider');

        // max was written once at bind time from the server's own top of 100.
        // Left alone it would clamp the handle straight back down — reachable
        // for real by anyone already retired, where the axis tops out at only
        // 1.4x today's budget.
        expect(slider.max).toBe('4200');
        expect(slider.value).toBe('4200');
    });

    test('a figure that is not a number is ignored rather than moving the handle', () => {
        initRetirementChart(curve({
            spend: { floor: 0, top: 100, points: [0, 50, 100], selected: 1, current: 50, markers: [] },
        }));

        document.dispatchEvent(new CustomEvent('retirement:set-spend', { detail: { value: 'lots' } }));

        expect(document.getElementById('spendSlider').value).toBe('50');
    });

    test('reset puts both handles back where the server rendered them', () => {
        initRetirementChart(curve({
            contribution: { selected: 1, current: 200 },
            spend: { floor: 0, top: 100, points: [0, 50, 100], selected: 1, current: 50, markers: [] },
        }));

        const contribution = document.getElementById('contributionSlider');
        const spend = document.getElementById('spendSlider');

        contribution.value = '600';
        contribution.dispatchEvent(new Event('input'));
        document.dispatchEvent(new CustomEvent('retirement:set-spend', { detail: { value: 88 } }));

        expect(contribution.value).toBe('600');
        expect(spend.value).toBe('88');

        document.dispatchEvent(new CustomEvent('retirement:reset'));

        // `selected` is where RetirementAxis put each handle from the stored
        // figures, which is what makes it the committed position.
        expect(contribution.value).toBe('200');
        expect(spend.value).toBe('50');
    });

    test('every apply announces where both handles are', () => {
        const seen = [];
        const listener = (event) => seen.push(event.detail);
        document.addEventListener('retirement:change', listener);

        initRetirementChart(curve());
        document.getElementById('contributionSlider').value = '400';
        document.getElementById('contributionSlider').dispatchEvent(new Event('input'));

        document.removeEventListener('retirement:change', listener);

        // Undebounced, unlike the readout: the Save button's enabled state
        // hangs off this, and a button that stays gray for 400ms after a drag
        // reads as broken.
        expect(seen[seen.length - 1]).toEqual({ contribution: 400, spend: 0 });
    });
});

/**
 * A course whose coefficients make both inverses answerable. The base fixture's
 * d is all zeros — a plan nobody draws on — which is the null case both figures
 * are guarded for, not a case that can move.
 *
 * With a[last]=1000, b[last]=12, d[last]=2:
 *     required    = max(0, (spend*12*2 - 1000) / 12)
 *     sustainable = max(0, (1000 + contribution*12) / 2) / 12
 */
function drawnCurve({ a, d } = {}) {
    const base = curve({
        contribution: { selected: 0, current: 0 },
        spend: {
            floor: 0, top: 400, points: [0, 100, 200, 300, 400],
            selected: 1, current: 100, markers: [], inflation_factor: 2,
        },
    });

    if (a) base.series[0].a = a;
    base.series[0].d = d ?? [0, 1, 2];
    return base;
}

const mark = (selector) => document.querySelector(selector);
const leftOf = (el) => parseFloat(el.style.left);
const bottomOf = (el) => parseFloat(el.style.bottom);

const rightOf = (el) => parseFloat(el.style.right);

const requiredMark = () => mark('.retirement-contribution-scale [data-mark="required"]');
const sustainableMark = () => mark('.retirement-spend-scale [data-mark="sustainable"]');
const requiredZone = () => mark('.retirement-contribution-scale [data-zone="required"]');
const sustainableZone = () => mark('.retirement-spend-scale [data-zone="sustainable"]');

describe('the two markers that track the opposing slider', () => {
    test('"min to support spend" on the contribution axis follows the spend handle', () => {
        initRetirementChart(drawnCurve());

        // spend 100/mo -> W 1200 -> (2400 - 1000)/12 = 116.67 on an 800 axis.
        expect(requiredMark().hidden).toBe(false);
        expect(leftOf(requiredMark())).toBeCloseTo(14.58, 1);
        expect(requiredMark().textContent).toContain('$117');

        const spend = document.getElementById('spendSlider');
        spend.value = '300';
        spend.dispatchEvent(new Event('input'));

        // (7200 - 1000)/12 = 516.67. The tick moved because the *other* handle
        // did; nothing about the contribution changed.
        expect(leftOf(requiredMark())).toBeCloseTo(64.58, 1);
        expect(requiredMark().textContent).toContain('$517');
    });

    test('"max funding supports" on the spend axis follows the contribution handle', () => {
        initRetirementChart(drawnCurve());

        // (1000 + 0)/2/12 = 41.67 on a 400 axis.
        expect(sustainableMark().hidden).toBe(false);
        expect(bottomOf(sustainableMark())).toBeCloseTo(10.42, 1);

        const contribution = document.getElementById('contributionSlider');
        contribution.value = '400';
        contribution.dispatchEvent(new Event('input'));

        // (1000 + 4800)/2/12 = 241.67.
        expect(bottomOf(sustainableMark())).toBeCloseTo(60.42, 1);
        expect(sustainableMark().textContent).toContain('$242');
    });

    test('the handle beside a marker never moves it', () => {
        initRetirementChart(drawnCurve());

        const before = leftOf(requiredMark());

        const contribution = document.getElementById('contributionSlider');
        contribution.value = '600';
        contribution.dispatchEvent(new Event('input'));

        // C cancels out of the inverse, so this is the algebra showing up on
        // screen: dragging the contribution cannot move the contribution axis's
        // own "min to support spend" tick.
        expect(leftOf(requiredMark())).toBeCloseTo(before, 5);
    });

    test('a marker clamped to zero or pushed off the top hides itself', () => {
        initRetirementChart(drawnCurve());

        const spend = document.getElementById('spendSlider');
        spend.value = '0';
        spend.dispatchEvent(new Event('input'));

        // Spending nothing needs no contribution to sustain, and "contribute
        // nothing" has no position on an axis that starts at zero.
        expect(requiredMark().hidden).toBe(true);

        const contribution = document.getElementById('contributionSlider');
        contribution.value = '800';
        contribution.dispatchEvent(new Event('input'));

        // (1000 + 9600)/2/12 = 441.67, past the spend axis's top of 400.
        expect(sustainableMark().hidden).toBe(true);
    });

    test('the retirement-year equivalent tracks the spend handle', () => {
        initRetirementChart(drawnCurve());

        expect(document.getElementById('spendFutureValue').textContent).toBe('≈ $200/mo by 2028');

        const spend = document.getElementById('spendSlider');
        spend.value = '300';
        spend.dispatchEvent(new Event('input'));

        // The figure that used to be a marker on this axis, in the wrong
        // currency. It is a statement about the plan now, so it may sit well
        // above the axis top without meaning anything is wrong.
        expect(document.getElementById('spendFutureValue').textContent).toBe('≈ $600/mo by 2028');
    });
});

/**
 * The shading either side of those two thresholds.
 *
 * "Makes the money last" is a boundary, not a landmark, so each axis carries a
 * region on its losing side — above the line on the spend axis, below it on the
 * contribution axis. The region is a second element rather than the mark grown
 * in one direction, so what is worth pinning is that the two never disagree
 * about where the boundary is, and that the region still answers when the
 * boundary itself has left the axis.
 */
describe('the danger zone each threshold bounds', () => {
    test('the zone edge and the tick land on the same figure', () => {
        initRetirementChart(drawnCurve());

        // Same percentage, written in one call, expressed from opposite sides:
        // the contribution zone runs from the left edge to the tick.
        expect(rightOf(requiredZone())).toBeCloseTo(100 - leftOf(requiredMark()), 5);
        expect(bottomOf(sustainableZone())).toBeCloseTo(bottomOf(sustainableMark()), 5);
    });

    test('the contribution zone grows as the spend handle rises', () => {
        initRetirementChart(drawnCurve());

        // spend 100/mo -> required 116.67 on an 800 axis -> 14.58% covered.
        expect(requiredZone().hidden).toBe(false);
        expect(rightOf(requiredZone())).toBeCloseTo(85.42, 1);

        const spend = document.getElementById('spendSlider');
        spend.value = '300';
        spend.dispatchEvent(new Event('input'));

        // 516.67 -> 64.58% of the axis is now too little to fund that spending.
        expect(rightOf(requiredZone())).toBeCloseTo(35.42, 1);
    });

    test('the spend zone shrinks as the contribution handle rises', () => {
        initRetirementChart(drawnCurve());

        expect(bottomOf(sustainableZone())).toBeCloseTo(10.42, 1);

        const contribution = document.getElementById('contributionSlider');
        contribution.value = '400';
        contribution.dispatchEvent(new Event('input'));

        // Paying in more buys more spending, so the region above it retreats.
        expect(bottomOf(sustainableZone())).toBeCloseTo(60.42, 1);
    });

    test('a boundary past the far end of the axis leaves no danger at all', () => {
        initRetirementChart(drawnCurve());

        const spend = document.getElementById('spendSlider');
        spend.value = '0';
        spend.dispatchEvent(new Event('input'));

        // Spending nothing needs no contribution, so no contribution on this
        // axis is too little — the tick has nowhere to sit and the zone is
        // empty rather than hidden-because-broken.
        expect(requiredMark().hidden).toBe(true);
        expect(requiredZone().hidden).toBe(true);

        const contribution = document.getElementById('contributionSlider');
        contribution.value = '800';
        contribution.dispatchEvent(new Event('input'));

        // 441.67 sustainable, past the spend axis's top of 400: nothing the
        // reader can drag to would run the pot dry.
        expect(sustainableMark().hidden).toBe(true);
        expect(sustainableZone().hidden).toBe(true);
    });

    test('a boundary past the near end of the axis makes the whole axis danger', () => {
        // d[last] = 4 puts the required contribution at (4800*4 - 1000)/12 =
        // $1,517 with the spend handle at its top — off an 800 axis.
        initRetirementChart(drawnCurve({ d: [0, 2, 4] }));

        const spend = document.getElementById('spendSlider');
        spend.value = '400';
        spend.dispatchEvent(new Event('input'));

        // This is the case the old shared "hide" got wrong in the reader's
        // favor: there is no line to draw, and the answer is that every
        // contribution on the axis is too little.
        expect(requiredMark().hidden).toBe(true);
        expect(requiredZone().hidden).toBe(false);
        expect(rightOf(requiredZone())).toBeCloseTo(0, 5);
    });

    test('a course already underwater shades the whole spend axis', () => {
        // a[last] negative: the pot is empty before a dollar is spent, so
        // nothing on the axis is sustainable.
        initRetirementChart(drawnCurve({ a: [0, -500, -1000] }));

        expect(sustainableMark().hidden).toBe(true);
        expect(sustainableZone().hidden).toBe(false);
        expect(bottomOf(sustainableZone())).toBeCloseTo(0, 5);
    });

    // The server only emits a marker it has a positive, on-scale figure for, so
    // a required contribution of $0 at page load renders hidden. It still has
    // to be reachable: the reader drags the spend up and it must appear.
    test('a threshold that opened hidden is brought back by the opposing handle', () => {
        requiredMark().hidden = true;
        requiredZone().hidden = true;

        initRetirementChart(drawnCurve());

        expect(requiredMark().hidden).toBe(false);
        expect(requiredZone().hidden).toBe(false);
    });

    // layoutMarks measures labels and abandons the packing when any of them
    // measures zero, on the grounds that the browser has not laid out yet. A
    // hidden threshold measures zero forever, so it has to be excluded rather
    // than counted as evidence of that.
    test('a hidden threshold does not stop the labels being packed', () => {
        const boxes = { current: [0, 40], required: [200, 260] };
        vi.spyOn(Element.prototype, 'getBoundingClientRect').mockImplementation(function box() {
            const key = this.parentElement?.dataset?.mark;
            const [left, right] = boxes[key] ?? [0, 0];
            return { left, right, width: right - left, top: 0, bottom: 0, height: 10 };
        });

        initRetirementChart(drawnCurve());

        const spend = document.getElementById('spendSlider');
        spend.value = '0';
        spend.dispatchEvent(new Event('input'));

        // "required" is hidden at spend 0, leaving one visible label, which is
        // one row. A bail would have left --mark-rows unset entirely.
        const track = document.querySelector('.retirement-contribution-track');
        expect(track.style.getPropertyValue('--mark-rows')).toBe('1');

        vi.restoreAllMocks();
    });
});

// The Monte Carlo fan. It arrives over `retirement:simulation` as three arrays
// of *values*, never as coefficients — a percentile of a distribution of paths
// is not a path, so unlike every other series on this chart there is nothing
// here for compose() to evaluate. These tests are the only cover that
// distinction has: PHP renders the Blade and never runs a line of this module.
describe('the simulation fan', () => {
    const fan = (overrides = {}) => ({
        course: 'now',
        p10: [0, 200, 400],
        p50: [0, 500, 1000],
        p90: [0, 900, 1800],
        ...overrides,
    });

    const areas = () => document.querySelectorAll('#retirementChart .viz-area');
    const medians = () => document.querySelectorAll('#retirementChart .viz-median');

    const send = (detail) => document.dispatchEvent(
        new CustomEvent('retirement:simulation', { detail }),
    );

    test('draws nothing until a run arrives', () => {
        initRetirementChart(curve());

        expect(areas()).toHaveLength(0);
        expect(medians()).toHaveLength(0);
    });

    test('draws one shaded area and one dashed median for the run', () => {
        initRetirementChart(curve());
        send(fan());

        expect(areas()).toHaveLength(1);
        expect(medians()).toHaveLength(1);
    });

    test('closes the area, so the fan is a region rather than two lines', () => {
        initRetirementChart(curve());
        send(fan());

        expect(areas()[0].getAttribute('d')).toMatch(/Z$/);
    });

    test('clips the fan to the plot, which is what lets it run off the top', () => {
        initRetirementChart(curve());
        send(fan());

        expect(areas()[0].getAttribute('clip-path')).toBe('url(#retirementPlotClip)');
    });

    test('a null clears it', () => {
        initRetirementChart(curve());
        send(fan());
        send(null);

        expect(areas()).toHaveLength(0);
        expect(medians()).toHaveLength(0);
    });

    // The rule the old best/worst-case band was written under, kept: the fan's
    // upper edge must not set the scale, or pressing the button would visibly
    // squash the very curve the reader pressed it to look at.
    test('does not move the y scale', () => {
        initRetirementChart(curve());

        const before = [...document.querySelectorAll('#retirementChart .viz-line')]
            .map((path) => path.getAttribute('d'));

        send(fan({ p90: [0, 90000, 180000] }));

        const after = [...document.querySelectorAll('#retirementChart .viz-line')]
            .map((path) => path.getAttribute('d'));

        expect(after).toEqual(before);
    });

    // A malformed payload must leave the chart alone rather than throwing
    // through the listener and abandoning the rest of the module.
    test('ignores a payload that is not three arrays', () => {
        initRetirementChart(curve());

        expect(() => send({ course: 'now', p10: null })).not.toThrow();
        expect(areas()).toHaveLength(0);
    });

    // Redrawing must not dispatch retirement:change, or the module that just
    // sent the fan would clear the fan it is drawing.
    test('drawing a fan does not echo a change back', () => {
        initRetirementChart(curve());

        const seen = vi.fn();
        document.addEventListener('retirement:change', seen);

        send(fan());

        expect(seen).not.toHaveBeenCalled();

        document.removeEventListener('retirement:change', seen);
    });
});

describe('the chart span', () => {
    // Thirty years, retiring at index 20, on a course that keeps growing after
    // retirement: the case where the late years would otherwise set the scale.
    const longCurve = (overrides = {}) => {
        const years = Array.from({ length: 31 }, (_, i) => 2026 + i);
        const base = curve({ years, retirement_year: 2046, stage: 'accumulating', ...overrides });

        base.series[0].retirement_offset = 20;
        base.series[0].a = years.map((_, k) => 1000 * k * k);
        base.series[0].b = years.map(() => 0);
        base.series[0].d = years.map(() => 0);

        return base;
    };

    const picker = (value) => {
        const select = document.createElement('select');
        select.id = 'retirementChartSpan';
        select.innerHTML = ['auto', 'saving_years', 'whole_plan']
            .map((v) => `<option value="${v}"${v === value ? ' selected' : ''}>${v}</option>`)
            .join('');
        document.body.prepend(select);

        return select;
    };

    // The course line's points as [x, y] pairs, in drawing order.
    const points = () => document.querySelector('#retirementChart .viz-line')
        .getAttribute('d').split(/[ML]/).filter(Boolean)
        .map((pair) => pair.trim().split(' ').map(Number));

    const label = () => document.querySelector('#retirementChart svg').getAttribute('aria-label');

    test('auto resolves from the stage', () => {
        expect(visibleEnd(longCurve(), 'auto')).toBe(25);
        expect(visibleEnd(longCurve({ stage: 'approaching' }), 'auto')).toBe(25);
        expect(visibleEnd(longCurve({ stage: 'retired' }), 'auto')).toBe(30);
    });

    test('a stored choice wins, except that retired has no saving years to show', () => {
        expect(visibleEnd(longCurve(), 'whole_plan')).toBe(30);
        expect(visibleEnd(longCurve(), 'saving_years')).toBe(25);
        expect(visibleEnd(longCurve({ stage: 'retired' }), 'saving_years')).toBe(30);
    });

    test('a plan about to retire still gets ten years, and never more than there are', () => {
        const soon = longCurve();
        soon.series[0].retirement_offset = 1;
        expect(visibleEnd(soon, 'saving_years')).toBe(10);

        expect(visibleEnd(curve({ stage: 'accumulating' }), 'saving_years')).toBe(2);
    });

    test('the latest retirement across the courses decides the span', () => {
        const two = longCurve();
        two.series.push({ ...two.series[0], key: 'later', slot: 2, retirement_offset: 23.5 });

        expect(visibleEnd(two, 'saving_years')).toBe(29);
    });

    // The whole point: on the whole plan the post-retirement growth sets the
    // top, and year 25 sits well below it; zoomed, the scale follows only the
    // years drawn and year 25 is the top of the chart.
    test('the saving years draw fewer points on a scale they set themselves', () => {
        const select = picker('whole_plan');
        initRetirementChart(longCurve());
        const whole = points();

        select.value = 'saving_years';
        select.dispatchEvent(new Event('change', { bubbles: true }));
        const zoomed = points();

        expect(whole).toHaveLength(31);
        expect(zoomed).toHaveLength(26);
        // Smaller y is higher on screen.
        expect(zoomed[25][1]).toBeLessThan(whole[25][1]);
        // And the last point drawn reaches the right edge rather than stopping
        // part way across.
        expect(zoomed[25][0]).toBeCloseTo(whole[30][0], 5);
    });

    test('changing the span redraws without announcing a change, and keeps the fan', () => {
        const select = picker('whole_plan');
        initRetirementChart(longCurve());

        document.dispatchEvent(new CustomEvent('retirement:simulation', {
            detail: { course: 'now', p10: Array(31).fill(0), p50: Array(31).fill(1), p90: Array(31).fill(2) },
        }));

        const seen = vi.fn();
        document.addEventListener('retirement:change', seen);

        select.value = 'saving_years';
        select.dispatchEvent(new Event('change', { bubbles: true }));

        expect(seen).not.toHaveBeenCalled();
        expect(points()).toHaveLength(26);
        expect(document.querySelectorAll('#retirementChart .viz-area')).toHaveLength(1);

        document.removeEventListener('retirement:change', seen);
    });

    test('the label names the span drawn but each course\'s fate over the whole plan', () => {
        picker('saving_years');
        initRetirementChart(longCurve());

        expect(label()).toContain('from 2026 to 2051');
        expect(label()).toContain('lasting past 2056');
    });

    test('a depletion beyond the span is not marked on the zoomed chart', () => {
        const runsOut = longCurve();
        // Down to zero at index 28, after the zoomed span ends at 25.
        runsOut.series[0].a = runsOut.years.map((_, k) => (k < 28 ? 1000 * (28 - k) : -1000));

        picker('saving_years');
        initRetirementChart(runsOut);

        expect(document.querySelectorAll('#retirementChart .viz-dot-empty')).toHaveLength(0);
        expect(label()).toContain('running out in 2054');
    });
});

// A phone. The chart used to turn its marker labels off below 560px and name
// nothing instead, and to print the last year on top of the step before it.
describe('a narrow chart', () => {
    // Two retirement dates, two Social Security dates, a strategy's own
    // milestone, a target typed in below what the plan needs, and a span whose
    // last year lands one past the step before it: 2026, 2032, ... 2050, 2051.
    const busy = () => {
        const years = Array.from({ length: 26 }, (_, i) => 2026 + i);
        const flat = (value) => years.map(() => value);
        const course = {
            key: 'now', label: 'Current course', slot: 1, retirement_offset: 6.5, retirement_year: 2032,
            a_at_retirement: 900000, b_at_retirement: 12,
            a: years.map((_, k) => 900000 - 40000 * k), b: flat(0), d: flat(0),
        };

        return curve({
            years,
            birth_year: 1966,
            stage: 'retired',
            target_amount: 800000,
            required_pot: 1000000,
            milestones: [
                { year: 2033, offset: 7, label: 'Social Security', slot: null },
                { year: 2036, offset: 10, label: 'Social Security for Ray', slot: null },
                { year: 2034, offset: 8.2, label: 'Sell the house', slot: 2 },
                { year: 2070, offset: 44, label: 'Past the end', slot: null },
            ],
            series: [course, {
                ...course, key: 'strategy-1', label: 'Retire at 70', slot: 2, retirement_offset: 9.9, retirement_year: 2036,
            }],
        });
    };

    const at = (width, spec = busy()) => {
        Object.defineProperty(document.getElementById('retirementChart'), 'clientWidth', { configurable: true, value: width });
        initRetirementChart(spec);
    };
    const all = (selector) => [...document.querySelectorAll(`#retirementChart ${selector}`)];
    const key = () => [...document.querySelectorAll('#retirementChartKey .viz-legend-item')];
    const names = () => key().filter((el) => !el.classList.contains('invisible')).map((el) => el.textContent);

    // measureLabels() falls back to 6.3px a character without a layout engine.
    const spans = (selector) => all(selector).map((el) => {
        const half = (el.textContent.length * 6.3) / 2;

        return [Number(el.getAttribute('x')) - half, Number(el.getAttribute('x')) + half];
    });

    // The bottom row's ticks are the ones centered on their year; the y axis's
    // end against the plot.
    const YEARS = '.viz-tick[text-anchor="middle"]:not(.viz-tick-age)';

    test.each([280, 320, 375, 442, 500, 559, 560, 720, 1100])('no two tick labels overlap or leave the drawing at %ipx', (width) => {
        for (const count of [3, 7, 11, 16, 26, 31, 46, 61]) {
            const spec = busy();
            spec.years = Array.from({ length: count }, (_, i) => 2026 + i);
            spec.series.forEach((series) => {
                for (const k of ['a', 'b', 'd']) series[k] = spec.years.map(() => 0);
            });
            at(width, spec);

            for (const selector of [YEARS, '.viz-tick-age']) {
                const row = spans(selector);

                expect(row.length).toBeGreaterThan(1);
                expect(row[0][0]).toBeGreaterThanOrEqual(0);
                expect(row[row.length - 1][1]).toBeLessThanOrEqual(width);
                row.slice(1).forEach(([from], i) => expect(from).toBeGreaterThan(row[i][1]));
            }

            // Thinned from the middle: the span itself is always readable.
            const years = all(YEARS).map((el) => Number(el.textContent));
            expect(years[0]).toBe(2026);
            expect(years[years.length - 1]).toBe(2025 + count);
        }
    });

    test.each([375, 500])('every line and marker drawn is named in the key at %ipx', (width) => {
        at(width);

        expect(all('.viz-marker-label')).toHaveLength(0);
        expect(document.getElementById('retirementChartKey').hidden).toBe(false);
        expect(names()).toEqual([
            'Retirement 2032: Current course',
            'Retirement 2036: Retire at 70',
            '2033: Social Security',
            '2036: Social Security for Ray',
            '2034: Sell the house',
            'Target $800K',
            'Needs $1M',
            'Money runs out',
        ]);

        // Mark for mark: as many entries as there are things drawn, each swatch
        // in the class (and the color) the chart uses. The dot is one entry for
        // however many courses run out.
        for (const mark of ['.viz-marker', '.viz-milestone', '.viz-target', '.viz-target-secondary']) {
            const swatches = [...document.querySelectorAll(`#retirementChartKey ${mark}`)];

            expect(swatches).toHaveLength(all(mark).length);
            expect(swatches.map((el) => el.getAttribute('fill'))).toEqual(all(mark).map((el) => el.getAttribute('fill')));
        }
        expect(all('.viz-dot-empty').length).toBeGreaterThan(0);
        expect(document.querySelectorAll('#retirementChartKey .viz-dot-empty')).toHaveLength(1);
    });

    test('one retirement date needs no course beside it', () => {
        const spec = busy();
        spec.series.pop();
        at(375, spec);

        expect(names()[0]).toBe('Retirement 2032');
    });

    test('the running-out mark keeps its place in the key while no course runs out', () => {
        const spec = busy();
        spec.series.forEach((series) => { series.a = spec.years.map(() => 900000); });
        at(375, spec);

        expect(all('.viz-dot-empty')).toHaveLength(0);
        expect(names()).not.toContain('Money runs out');
        expect(key().map((el) => el.textContent)).toContain('Money runs out');
    });

    test('a wide chart names its lines on the drawing and shows no key', () => {
        at(900);

        expect(all('.viz-marker-label').map((el) => el.textContent))
            .toEqual(['Needs $1M', 'Target $800K', 'Current course', 'Retire at 70']);
        expect(document.getElementById('retirementChartKey').hidden).toBe(true);
        expect(key()).toHaveLength(0);
    });
});

/**
 * The employer match is min(rate × C, cap), so the basis is affine only piece
 * by piece. These are the browser twins of RetirementBasis::at() and
 * ::requiredContribution(); RetirementDrawdownTest pins the server half.
 *
 * Two pieces that meet at C = 300: below it a dollar-for-dollar match doubles
 * every contribution (b 24 a year), above it the match is capped and only the
 * contribution grows the pot (b 12, the capped match in a). Continuous at 300:
 * 1000 + 300·24 = 8200 = 4600 + 300·12.
 */
function piecewise() {
    return {
        a: [0, 0, 1000],
        b: [0, 0, 24],
        d: [0, 1, 2],
        a_at_retirement: 1000,
        b_at_retirement: 24,
        pieces: [
            { from: 0, a: [0, 0, 1000], b: [0, 0, 24], a_at_retirement: 1000, b_at_retirement: 24 },
            { from: 300, a: [0, 0, 4600], b: [0, 0, 12], a_at_retirement: 4600, b_at_retirement: 12 },
        ],
    };
}

describe('the employer match pieces', () => {
    test('a contribution reads the piece it sits in', () => {
        expect(pieceAt(piecewise(), 299).b[2]).toBe(24);
        expect(pieceAt(piecewise(), 300).b[2]).toBe(12);
        expect(pieceAt(piecewise(), 900).a_at_retirement).toBe(4600);
    });

    test('a series with one piece is itself', () => {
        const single = { a: [1], b: [2], d: [0] };
        expect(pieceAt(single, 500)).toBe(single);
    });

    test('the minimum is solved piece by piece', () => {
        // W 1200 needs 2400: inside the first piece, (2400 - 1000) / 24.
        expect(requiredContribution(piecewise(), 1200)).toBeCloseTo(58.33, 2);
        // W 6000 needs 12000: the first piece's root (458) is past 300, so the
        // capped piece answers, (12000 - 4600) / 12, not the full-match 458.
        expect(requiredContribution(piecewise(), 6000)).toBeCloseTo(616.67, 2);
    });

    test('the match left unclaimed shrinks to nothing at the full match', () => {
        const terms = [{ slope: 0.5, cap: 200 }, { slope: 0.25, cap: 50 }];

        expect(matchUnclaimed(terms, 0)).toBe(250);
        expect(matchUnclaimed(terms, 100)).toBe(175); // (200 - 50) + (50 - 25)
        expect(matchUnclaimed(terms, 400)).toBe(0);
        expect(matchUnclaimed([], 100)).toBe(0);
    });

    test('the line under the slider follows the handle and hides at the full match', () => {
        document.body.insertAdjacentHTML(
            'beforeend',
            '<p data-match-unclaimed>Leaves <strong data-match-unclaimed-amount></strong> unclaimed</p>',
        );

        initRetirementChart(curve({ contribution: { match: { terms: [{ slope: 0.5, cap: 200 }], threshold: 400 } } }));

        const line = document.querySelector('[data-match-unclaimed]');
        const amount = document.querySelector('[data-match-unclaimed-amount]');
        expect(line.hidden).toBe(false);
        expect(amount.textContent).toBe('$200/mo');

        const slider = document.getElementById('contributionSlider');
        slider.value = '200';
        slider.dispatchEvent(new Event('input'));
        expect(amount.textContent).toBe('$100/mo');

        slider.value = '400';
        slider.dispatchEvent(new Event('input'));
        expect(line.hidden).toBe(true);
    });
});
