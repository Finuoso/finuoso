// The health charts draw figures the server already worked out: the
// break-even curve's points, the outlay's years and the per-person split.
// These pin what gets drawn from which figure, and that a control only
// switches between figures the page already holds.

import { afterEach, beforeEach, describe, expect, test, vi } from 'vitest';
import { curveQuery, initHealthCharts, nearest, outlayView, peopleSpec, plural, reachLabel, renderCostCurve, renderRanges, repaintPeople, slotFor, visibleCurve, wrapText, xScale } from './health-charts';

beforeEach(() => {
    // jsdom has no ResizeObserver, and the insurance and report charts this
    // module hands two of its charts to construct one unconditionally.
    vi.stubGlobal('ResizeObserver', class {
        observe() {}
        disconnect() {}
    });
});

afterEach(() => {
    vi.unstubAllGlobals();
    document.body.innerHTML = '';
});

const curve = (summary, values) => ({
    xs: [0, 1000, 2000],
    series: [
        { id: 7, name: 'PPO', values: values[0] },
        { id: 8, name: 'HDHP', values: values[1] },
    ],
    regions: [{ plans: [8], from: 0, to: 1500 }, { plans: [7], from: 1500, to: null }],
    markers: { 7: { medium: { x: 900, y: 1300 } }, 8: { medium: { x: 900, y: 950 } } },
    summary,
});

const curves = {
    spread: curve('HDHP costs least up to $1,500 of billed care, then PPO beyond that.', [[1200, 1400, 1600], [0, 1000, 2000]]),
    one: curve('One-person sentence.', [[1200, 1300, 1400], [0, 900, 1500]]),
};

describe('the break-even curve', () => {
    test('draws a line per plan, a dot per estimate and a rule at each crossing', () => {
        const el = document.createElement('div');
        document.body.appendChild(el);
        renderCostCurve(el, curves.spread);

        expect(el.querySelectorAll('path.viz-line')).toHaveLength(2);
        expect(el.querySelectorAll('circle.viz-marker')).toHaveLength(2);
        expect(el.querySelectorAll('line.viz-crossing')).toHaveLength(1);
        expect(el.querySelector('circle.viz-marker title').textContent)
            .toBe('PPO, your Medium estimate: $1,300 with $900 of covered care billed');
    });

    test('marks each worst case on the right edge, and only at full reach', () => {
        const el = document.createElement('div');
        document.body.appendChild(el);
        const spec = { ...curves.spread, worst: { 7: 6000, 8: 7000 } };
        renderCostCurve(el, spec);

        const marks = [...el.querySelectorAll('path.viz-worst')];
        expect(marks.map((mark) => mark.textContent)).toEqual(['PPO, worst case: $6,000', 'HDHP, worst case: $7,000']);
        const top = (mark) => Number(mark.getAttribute('d').match(/^M[\d.]+,([\d.-]+)/)[1]);
        expect(top(marks[1])).toBeLessThan(top(marks[0]));

        renderCostCurve(el, { ...spec, reach: 1000 });
        expect(el.querySelectorAll('path.viz-worst')).toHaveLength(0);
    });

    test('the y axis is titled at every width, and a phone gets smaller type rather than a smaller plot', () => {
        for (const [width, narrow, x] of [[640, false, 13], [390, true, 11]]) {
            const el = document.createElement('div');
            Object.defineProperty(el, 'clientWidth', { value: width });
            document.body.appendChild(el);
            renderCostCurve(el, curves.spread);

            const title = el.querySelector('text.viz-y-title');
            expect(title.textContent).toBe('Your cost for the year');
            expect(title.getAttribute('transform')).toBe('rotate(-90)');
            expect(Number(title.getAttribute('y'))).toBe(x);
            expect(el.querySelector('svg').classList.contains('viz-narrow')).toBe(narrow);
            // The x title still gives way on a phone; the y title does not.
            expect(el.querySelectorAll('text.viz-axis-title')).toHaveLength(narrow ? 1 : 2);
        }
    });

    describe('with text measured at 6px a character', () => {
        // jsdom lays nothing out; give every svg text a width so the two
        // collision rules have something to measure.
        beforeEach(() => {
            const proto = Object.getPrototypeOf(document.createElementNS('http://www.w3.org/2000/svg', 'text'));
            proto.getComputedTextLength = function () { return this.textContent.length * 6; };
        });
        afterEach(() => {
            delete Object.getPrototypeOf(document.createElementNS('http://www.w3.org/2000/svg', 'text')).getComputedTextLength;
        });

        test('a long note at the left edge wraps rather than running off the plot', () => {
            const text = document.createElementNS('http://www.w3.org/2000/svg', 'text');
            text.setAttribute('x', '58');
            wrapText(text, "At $645: Everyone else at Medium, none of Partner's care", 150, 11);
            const lines = [...text.querySelectorAll('tspan')].map((t) => t.textContent);
            expect(lines.join(' ')).toBe("At $645: Everyone else at Medium, none of Partner's care");
            expect(lines.length).toBeGreaterThan(1);
            for (const line of lines) expect(line.length * 6).toBeLessThanOrEqual(150);
            expect(text.querySelectorAll('tspan')[1].getAttribute('x')).toBe('58');

            const short = document.createElementNS('http://www.w3.org/2000/svg', 'text');
            wrapText(short, 'Your Medium year', 150, 11);
            expect(short.querySelectorAll('tspan')).toHaveLength(0);
            expect(short.textContent).toBe('Your Medium year');
        });

        test('two axis marks too close to share a row do not print over each other', () => {
            const el = document.createElement('div');
            Object.defineProperty(el, 'clientWidth', { value: 640 });
            document.body.appendChild(el);
            renderCostCurve(el, { ...curves.spread, marks: [{ x: 900, label: 'Low' }, { x: 950, label: 'Medium' }, { x: 2000, label: 'High' }] });

            const ys = [...el.querySelectorAll('text.viz-mark')].map((t) => Number(t.getAttribute('y')));
            expect(ys[1]).toBeLessThan(ys[0]);
            // Far enough along, the first row is free again.
            expect(ys[2]).toBe(ys[0]);
        });
    });

    test('the arrow keys walk the sampled points and read every plan', () => {
        const el = document.createElement('div');
        document.body.appendChild(el);
        renderCostCurve(el, curves.spread);

        el.dispatchEvent(new KeyboardEvent('keydown', { key: 'End' }));
        const tooltip = el.querySelector('.viz-tooltip');
        expect(tooltip.hidden).toBe(false);
        expect(tooltip.textContent).toContain('$2,000 of care billed');
        expect(tooltip.textContent).toContain('$1,600PPO');
        expect(tooltip.textContent).toContain('$2,000HDHP');

        el.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }));
        expect(tooltip.hidden).toBe(true);
    });

    test('the controls fetch each other curve once, and only an extra bill shows its own', async () => {
        document.head.innerHTML = '<meta name="csrf-token" content="t">';
        document.body.innerHTML = `
            <p data-curve-intro></p>
            <p data-curve-summary></p>
            <p data-curve-error hidden></p>
            <p data-curve-caption></p>
            <select id="healthCurveDriver">
                <option value="care" selected>Everyone's care</option>
                <option value="bill">An extra bill</option>
            </select>
            <div id="healthCurveBill" class="d-none">
                <select id="healthCurveService"><option value="">Any</option><option value="imaging">Imaging</option></select>
                <select id="healthCurveBearer"><option value="">Everyone</option><option value="3">Robin</option></select>
                <select id="healthCurveBase"><option value="">None</option><option value="medium" selected>Medium</option></select>
            </div>
            <div id="healthCurveLegend"></div>
            <div id="healthCurveChart" data-curve-url="/health-insurance/1/curve"></div>`;
        document.getElementById('healthCurveChart').dataset.curve = JSON.stringify({ ...curves.spread, caption: 'Your care.', intro: 'Along: care.' });
        const fetch = vi.fn(async () => ({ ok: true, json: async () => ({ ...curves.one, caption: 'One bill.', intro: 'Along: a bill.' }) }));
        vi.stubGlobal('fetch', fetch);

        initHealthCharts();
        const summary = document.querySelector('[data-curve-summary]');
        const caption = document.querySelector('[data-curve-caption]');
        const billRow = document.getElementById('healthCurveBill');
        expect(summary.textContent).toBe(curves.spread.summary);
        const intro = document.querySelector('[data-curve-intro]');
        expect(caption.textContent).toBe('Your care.');
        expect(intro.textContent).toBe('Along: care.');
        expect(document.getElementById('healthCurveLegend').textContent).toBe('PPOHDHP');

        const driver = document.getElementById('healthCurveDriver');
        const choose = async (value) => {
            driver.value = value;
            driver.dispatchEvent(new Event('change'));
            await new Promise((resolve) => setTimeout(resolve));
        };

        await choose('bill');
        expect(fetch).toHaveBeenCalledTimes(1);
        expect(fetch.mock.calls[0][0]).toBe('/health-insurance/1/curve?driver=bill&base=medium');
        expect(billRow.classList.contains('d-none')).toBe(false);
        expect(summary.textContent).toBe('One-person sentence.');
        expect(caption.textContent).toBe('One bill.');
        expect(intro.textContent).toBe('Along: a bill.');

        await choose('care');
        expect(intro.textContent).toBe('Along: care.');
        expect(billRow.classList.contains('d-none')).toBe(true);
        expect(summary.textContent).toBe(curves.spread.summary);
        await choose('bill');
        expect(fetch).toHaveBeenCalledTimes(1);
    });

    test('a refused curve says why and leaves the last one drawn', async () => {
        document.head.innerHTML = '<meta name="csrf-token" content="t">';
        document.body.innerHTML = `
            <p data-curve-summary></p>
            <p data-curve-error hidden></p>
            <select id="healthCurveDriver"><option value="care" selected></option><option value="need:40"></option></select>
            <div id="healthCurveChart" data-curve-url="/c"></div>`;
        document.getElementById('healthCurveChart').dataset.curve = JSON.stringify(curves.spread);
        vi.stubGlobal('fetch', vi.fn(async () => ({ ok: false, status: 429, json: async () => ({ message: 'Slow down.' }) })));

        initHealthCharts();
        const driver = document.getElementById('healthCurveDriver');
        driver.value = 'need:40';
        driver.dispatchEvent(new Event('change'));
        await new Promise((resolve) => setTimeout(resolve));

        const error = document.querySelector('[data-curve-error]');
        expect(error.hidden).toBe(false);
        expect(error.textContent).toBe('Slow down.');
        expect(document.querySelector('[data-curve-summary]').textContent).toBe(curves.spread.summary);
    });

    test('the query names the driver and only the extra bill reads the selects beside it', () => {
        const select = (value) => ({ value });
        const controls = { service: select('imaging'), bearer: select('3'), base: select('') };

        expect(curveQuery(select('care'), controls)).toBe('driver=care');
        expect(curveQuery(select('care:12'), controls)).toBe('driver=care&member=12');
        expect(curveQuery(select('need:40'), controls)).toBe('driver=need&need=40');
        expect(curveQuery(select('bill'), controls)).toBe('driver=bill&service=imaging&member=3');
    });

    test('a count axis reads in its own unit and rules each crossing between two counts', () => {
        const el = document.createElement('div');
        document.body.appendChild(el);
        renderCostCurve(el, {
            ...curves.spread,
            xs: [0, 10, 20],
            unit: 'count',
            noun: 'session',
            marks: [{ x: 10, label: 'Medium' }],
            regions: [{ plans: [8], from: 0, to: 10 }, { plans: [7], from: 10, to: null }],
            markers: { 7: { medium: { x: 10, y: 1400 } } },
        });

        const crossing = el.querySelector('line.viz-crossing');
        const ticks = [...el.querySelectorAll('text.viz-tick')].map((t) => t.textContent);
        expect(ticks).toContain('Medium');
        expect(ticks).toContain('20');
        // Between the 9th and the 10th session, not on the 10th.
        expect(Number(crossing.getAttribute('x1'))).toBeLessThan(Number(el.querySelector('circle.viz-marker').getAttribute('cx')));
        expect(el.querySelector('circle.viz-marker title').textContent).toBe('PPO, your Medium estimate: $1,400 at 10 sessions');

        el.dispatchEvent(new KeyboardEvent('keydown', { key: 'End' }));
        expect(el.querySelector('.viz-tooltip').textContent).toContain('20 sessions');
        expect(plural('delivery')).toBe('deliveries');
        expect(plural('visit', 1)).toBe('visit');
    });

    test('the crosshair snaps to the nearest sampled point', () => {
        expect(nearest([0, 1000, 2000, 11000], 1400)).toBe(1);
        expect(nearest([0, 1000, 2000, 11000], 7000)).toBe(3);
    });
});

describe('the break-even reach and scale', () => {
    const wide = () => ({
        ...curves.spread,
        xs: [0, 1000, 2000, 10000, 50000],
        series: [
            { id: 7, name: 'PPO', values: [1200, 1400, 1600, 3000, 5000] },
            { id: 8, name: 'HDHP', values: [0, 1000, 2000, 6000, 6000] },
        ],
        regions: [{ plans: [8], from: 0, to: 1500 }, { plans: [7], from: 1500, to: null }],
        markers: { 7: { high: { x: 10000, y: 3000 } }, 8: { high: { x: 10000, y: 6000 } } },
        reaches: [1000, 2000, 3000, 5000, 10000, 20000, 30000, 50000],
        noun: 'of billed care',
    });

    test('a linear axis maps straight across and back', () => {
        const axis = xScale('linear', 50000);
        expect(axis.to(25000)).toBe(0.5);
        expect(axis.from(0.5)).toBe(25000);
        expect(axis.ticks.every((t) => t <= 50000)).toBe(true);
    });

    test('a log axis starts at $0, round-trips, and gives each decade room', () => {
        const axis = xScale('log', 100000);
        expect(axis.to(0)).toBe(0);
        expect(axis.to(100000)).toBeCloseTo(1);
        for (const v of [0, 500, 3000, 42000]) expect(axis.from(axis.to(v))).toBeCloseTo(v, 6);
        expect(axis.ticks).toEqual([0, 1000, 3000, 10000, 30000, 100000]);
        // The first $1,000 is a sliver, not most of the width.
        expect(axis.to(1000)).toBeLessThan(0.2);
        expect(xScale('log', 100000, 3).ticks).toEqual([0, 1000, 10000, 100000]);
        // An axis top that is not a round decade still gets its $1K and $3K.
        expect(xScale('log', 128143).ticks).toEqual([0, 1000, 3000, 10000, 30000, 100000]);
    });

    test("an axis can start where one person's care does, on either scale", () => {
        for (const scale of ['linear', 'log']) {
            const axis = xScale(scale, 30000, 5, 3300);
            expect(axis.to(3300)).toBe(0);
            expect(axis.to(30000)).toBeCloseTo(1);
            for (const v of [3300, 5000, 12000, 30000]) expect(axis.from(axis.to(v))).toBeCloseTo(v, 6);
            // Its own figure is the first tick, and no round one crowds it.
            expect(axis.ticks[0]).toBe(3300);
            expect(axis.ticks.every((t) => t >= 3300 && t <= 30000)).toBe(true);
            for (let i = 1; i < axis.ticks.length; i++) {
                expect(axis.to(axis.ticks[i]) - axis.to(axis.ticks[i - 1])).toBeGreaterThanOrEqual(0.08);
            }
        }
        expect(xScale('linear', 30000, 5, 3300).ticks).toEqual([3300, 10000, 20000, 30000]);
        // Starting at $0 is the axis every other view has always had.
        expect(xScale('linear', 50000, 5, 0).ticks).toEqual(xScale('linear', 50000).ticks);
        expect(xScale('log', 128143, 5, 0).ticks).toEqual([0, 1000, 3000, 10000, 30000, 100000]);
    });

    test('a reach keeps the samples under it and reads each line across to the edge', () => {
        const { xMax, xs, series } = visibleCurve([0, 1000, 2000, 10000], [{ id: 1, values: [0, 100, 200, 1000] }], 3000);
        expect(xMax).toBe(3000);
        expect(xs).toEqual([0, 1000, 2000, 3000]);
        expect(series[0].values).toEqual([0, 100, 200, 300]);
        expect(visibleCurve([0, 1000], [{ id: 1, values: [0, 1] }], null).xs).toEqual([0, 1000]);
    });

    test('the readout names the stop, and the top is everything', () => {
        expect(reachLabel([1000, 3000, 5000], 3000)).toBe('$3,000');
        expect(reachLabel([1000, 3000, 5000], 5000)).toBe('Everything');
        expect(reachLabel([], null)).toBe('Everything');
    });

    test('zooming in redraws without a fetch, drops what falls past the reach and re-fits the costs', () => {
        document.head.innerHTML = '<meta name="csrf-token" content="t">';
        document.body.innerHTML = `
            <p data-curve-summary></p>
            <select id="healthCurveDriver"><option value="care" selected></option></select>
            <div id="healthCurveChart" data-curve-url="/c"></div>
            <div id="healthCurveView">
                <input type="range" id="healthCurveReach" min="0" max="7" value="7">
                <output data-curve-reach></output>
                <select id="healthCurveScale"><option value="linear" selected>Linear</option><option value="log">Log</option></select>
            </div>`;
        const el = document.getElementById('healthCurveChart');
        el.dataset.curve = JSON.stringify(wide());
        const fetch = vi.fn();
        vi.stubGlobal('fetch', fetch);

        initHealthCharts();
        const out = document.querySelector('[data-curve-reach]');
        expect(out.textContent).toBe('Everything');
        expect(el.querySelectorAll('circle.viz-marker')).toHaveLength(2);

        const reach = document.getElementById('healthCurveReach');
        reach.value = '1';
        reach.dispatchEvent(new Event('input'));
        expect(out.textContent).toBe('$2,000');
        expect(reach.getAttribute('aria-valuetext')).toBe('Up to $2,000 of billed care');
        expect(el.querySelectorAll('circle.viz-marker')).toHaveLength(0);
        expect(el.querySelectorAll('line.viz-crossing')).toHaveLength(1);
        const yTicks = [...el.querySelectorAll('text.viz-tick')].map((t) => t.textContent);
        expect(yTicks).not.toContain('$6K');

        const scale = document.getElementById('healthCurveScale');
        scale.value = 'log';
        scale.dispatchEvent(new Event('change'));
        expect(el.querySelectorAll('path.viz-line')).toHaveLength(2);
        expect(fetch).not.toHaveBeenCalled();
    });

    test('a count axis hides the row and ignores both', () => {
        document.body.innerHTML = `
            <select id="healthCurveDriver"><option value="need:4" selected></option></select>
            <div id="healthCurveChart" data-curve-url="/c"></div>
            <div id="healthCurveView"><input type="range" id="healthCurveReach" min="0" max="0" value="0"></div>`;
        document.getElementById('healthCurveChart').dataset.curve = JSON.stringify({ ...curves.spread, unit: 'count', reaches: [] });

        initHealthCharts();
        expect(document.getElementById('healthCurveView').classList.contains('d-none')).toBe(true);
        expect(document.querySelectorAll('#healthCurveChart path.viz-line')).toHaveLength(2);
    });
});

describe('the what-if table', () => {
    test('a level repaints every cell, the cheapest mark and the sentences from figures already on the page', () => {
        const cells = (a, b) => ({ 7: { net: a[0], extra: a[1], cheapest: a[2] }, 8: { net: b[0], extra: b[1], cheapest: b[2] } });
        const payload = {
            plans: [{ id: 7, name: 'PPO' }, { id: 8, name: 'HDHP' }],
            events: [{ id: 3, name: 'Arm', levels: {
                medium: { sentence: 'Arm: HDHP costs least.', cells: cells([9000, 500, false], [8000, 2000, true]) },
                high: { sentence: 'Arm: PPO costs least.', cells: cells([9500, 400, true], [9800, 1000, false]) },
            } }],
        };
        const td = (plan) => `<td data-plan="${plan}"><span data-extra></span><span data-cheapest class="d-none"></span><span data-net></span><span data-bar></span></td>`;
        document.body.innerHTML = `
            <select id="healthScenarioLevel"><option value="medium" selected></option><option value="high"></option></select>
            <table id="healthScenarioTable"><tbody><tr data-event="3">${td(7)}${td(8)}</tr></tbody></table>
            <ul data-scenario-sentences><li>old</li></ul>`;
        document.getElementById('healthScenarioTable').dataset.scenarios = JSON.stringify(payload);

        initHealthCharts();
        const level = document.getElementById('healthScenarioLevel');
        level.value = 'high';
        level.dispatchEvent(new Event('change'));

        const ppo = document.querySelector('td[data-plan="7"]');
        expect(ppo.querySelector('[data-extra]').textContent).toBe('+$400');
        expect(ppo.querySelector('[data-cheapest]').classList.contains('d-none')).toBe(false);
        expect(ppo.querySelector('[data-net]').textContent).toBe('$9,500 for the year');
        expect(ppo.querySelector('[data-bar]').style.width).toBe('40%');
        expect(document.querySelector('td[data-plan="8"] [data-bar]').style.width).toBe('100%');
        expect(document.querySelector('[data-scenario-sentences]').textContent).toBe('Arm: PPO costs least.');
    });
});

const simulated = {
    trials: 1000,
    events: 1,
    eventShare: 0.12,
    summary: 'Across 1,000 simulated years HDHP costs least in 64% of them.',
    plans: [
        { id: 7, name: 'PPO', p10: 6000, p25: 6200, p50: 6500, p75: 6900, p90: 7200, mean: 6600, wins: 0.36 },
        { id: 8, name: 'HDHP', p10: 3000, p25: 3500, p50: 4500, p75: 6500, p90: 8000, mean: 5000, wins: 0.64 },
    ],
};

describe('the simulation', () => {
    test('a range per plan with its box, median, mean, own estimates and share of wins', () => {
        const el = document.createElement('div');
        document.body.appendChild(el);
        renderRanges(el, simulated, { 8: { low: 3400, medium: 4300, high: 7900 } });

        const rows = el.querySelectorAll('g.viz-range');
        expect(rows).toHaveLength(2);
        expect(rows[1].querySelectorAll('line.viz-range-level')).toHaveLength(3);
        expect(rows[1].querySelector('.viz-range-wins').textContent).toBe('cheapest 64%');
        expect(rows[1].querySelector('title').textContent)
            .toBe('HDHP: typical year $4,500, average $5,000, $3,000 in a good year and $8,000 in a bad one; cheapest in 64% of years');
        const box = rows[1].querySelector('rect.viz-range-box');
        const median = Number(rows[1].querySelector('line.viz-range-median').getAttribute('x1'));
        expect(median).toBeGreaterThan(Number(box.getAttribute('x')));
        expect(el.querySelector('svg').getAttribute('aria-label')).toBe(simulated.summary);
    });

    test('the button asks once, shows the answer and goes', async () => {
        document.head.innerHTML = '<meta name="csrf-token" content="t">';
        document.body.innerHTML = `
            <button id="healthSimulationRun" data-url="/health-insurance/1/simulation">Simulate 1,000 years</button>
            <p data-simulation-error hidden></p>
            <div data-simulation-result hidden>
                <p data-simulation-summary></p>
                <div id="healthSimulationChart" data-levels="{}"></div>
                <span data-simulation-events></span>
            </div>`;
        const fetch = vi.fn(async () => ({ ok: true, json: async () => simulated }));
        vi.stubGlobal('fetch', fetch);

        initHealthCharts();
        document.getElementById('healthSimulationRun').click();
        await new Promise((resolve) => setTimeout(resolve));

        expect(fetch).toHaveBeenCalledTimes(1);
        expect(fetch.mock.calls[0][0]).toBe('/health-insurance/1/simulation');
        expect(document.querySelector('[data-simulation-result]').hidden).toBe(false);
        expect(document.querySelector('[data-simulation-summary]').textContent).toBe(simulated.summary);
        expect(document.querySelector('[data-simulation-events]').textContent).toBe('A what-if joined 12% of these years.');
        expect(document.getElementById('healthSimulationRun')).toBeNull();
    });

    test('a refusal is said under the button, which stays to be pressed again', async () => {
        document.head.innerHTML = '<meta name="csrf-token" content="t">';
        document.body.innerHTML = `
            <button id="healthSimulationRun" data-url="/s">Simulate</button>
            <p data-simulation-error hidden></p>
            <div data-simulation-result hidden><div id="healthSimulationChart"></div></div>`;
        vi.stubGlobal('fetch', vi.fn(async () => ({ ok: false, status: 429, json: async () => ({ message: 'Give it a moment.' }) })));

        initHealthCharts();
        const button = document.getElementById('healthSimulationRun');
        button.click();
        await new Promise((resolve) => setTimeout(resolve));

        expect(document.querySelector('[data-simulation-error]').textContent).toBe('Give it a moment.');
        expect(button.disabled).toBe(false);
        expect(button.textContent).toBe('Simulate');
    });
});

const outlay = {
    rate: 3,
    years: [2027, 2028, 2029],
    plans: [
        { id: 7, name: 'PPO', hsa: false, levels: { medium: { cost: [5000, 10000, 15000], balance: [0, 0, 0] } } },
        { id: 8, name: 'HDHP', hsa: true, levels: { medium: { cost: [4000, 7940, 11818.2], balance: [2000, 4060, 6181.8] } } },
    ],
};

describe('the multi-year outlay', () => {
    test('a horizon slices every plan to the same years', () => {
        const view = outlayView(outlay, 'medium', 2);

        expect(view.years).toEqual([2027, 2028]);
        expect(view.series[1]).toEqual({ label: 'HDHP', slot: 2, values: { 2027: 4000, 2028: 7940 } });
        expect(view.rows[1]).toEqual({ name: 'HDHP', slot: 2, hsa: true, cost: 7940, balance: 4060 });
    });

    test('the table reads the last year, marks the cheapest and dashes a plan with no HSA', () => {
        document.body.innerHTML = `
            <select id="healthOutlayLevel"><option value="medium" selected>Medium</option></select>
            <select id="healthOutlayYears"><option value="3" selected>3</option><option value="2">2</option></select>
            <div id="healthOutlayLegend"></div>
            <div id="healthOutlayChart"></div>
            <table data-outlay-table><thead><tr><th></th><th data-outlay-through></th><th data-outlay-balance></th></tr></thead><tbody></tbody></table>`;
        document.getElementById('healthOutlayChart').dataset.outlay = JSON.stringify(outlay);

        initHealthCharts();
        const rows = [...document.querySelectorAll('[data-outlay-table] tbody tr')];
        expect(document.querySelector('[data-outlay-through]').textContent).toBe('Cost through 2029');
        expect(rows[0].textContent).toBe('PPO$15,000—');
        expect(rows[1].textContent).toBe('HDHP$11,818$6,182');
        expect(rows[1].querySelector('td').classList.contains('fw-semibold')).toBe(true);

        const years = document.getElementById('healthOutlayYears');
        years.value = '2';
        years.dispatchEvent(new Event('change'));
        expect(document.querySelector('[data-outlay-balance]').textContent).toBe('HSA at the end of 2028');
        expect(document.querySelectorAll('[data-outlay-table] tbody tr')[1].textContent).toBe('HDHP$7,940$4,060');
    });

    test('the chart titles its y axis and leaves the years untitled', () => {
        document.body.innerHTML = `
            <div id="healthOutlayLegend"></div>
            <div id="healthOutlayChart"></div>`;
        document.getElementById('healthOutlayChart').dataset.outlay = JSON.stringify(outlay);

        initHealthCharts();
        const titles = [...document.querySelectorAll('#healthOutlayChart .viz-axis-title')];
        expect(titles.map((t) => t.textContent)).toEqual(['Total cost so far']);
        expect(titles[0].getAttribute('transform')).toBe('rotate(-90)');
    });
});

const people = {
    members: [{ id: 3, name: 'Robin' }, { id: 4, name: 'Sky' }],
    plans: [
        { id: 7, name: 'PPO', people: { medium: { 3: 800, 4: 120 }, high: { 3: 2000 } } },
        { id: 8, name: 'HDHP', people: { medium: { 3: 1500 }, high: {} } },
    ],
};

describe('the per-person bars', () => {
    test('a bar per plan, a segment per person, nobody missing', () => {
        const spec = peopleSpec(people, 'medium', null);

        expect(spec.years).toEqual([7, 8]);
        expect(spec.yearLabels).toEqual({ 7: 'PPO', 8: 'HDHP' });
        expect(spec.groups).toEqual([
            { name: 'Robin', slot: 1, values: { 7: 800, 8: 1500 } },
            { name: 'Sky', slot: 2, values: { 7: 120, 8: 0 } },
        ]);
        expect(spec.ariaLabel).toContain('Medium');
    });

    test('a saved count repaints the bars from the server answer', () => {
        document.body.innerHTML = `
            <select id="healthPeopleLevel"><option value="medium" selected>Medium</option></select>
            <div id="healthPeopleLegend"></div>
            <div id="healthPeopleChart"></div>`;
        const el = document.getElementById('healthPeopleChart');
        el.dataset.people = JSON.stringify(people);
        initHealthCharts();
        expect(el.querySelector('svg').getAttribute('aria-label')).toContain('by plan, stacked by person');

        repaintPeople(document, { plans: [{ id: 7, name: 'PPO', people: { medium: { 4: 999 } } }] });
        expect(el.__healthPeople.plans).toHaveLength(1);
        expect(el.querySelectorAll('rect.viz-bar')).toHaveLength(1);
    });
});

test('colors cycle through the eight slots', () => {
    expect([0, 7, 8].map(slotFor)).toEqual([1, 8, 1]);
});
