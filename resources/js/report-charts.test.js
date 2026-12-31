// The stacked group-totals chart's expand/collapse: a group carrying
// `categories` can swap its one segment for its categories' own segments, in
// place, without moving the year's total or its axis — see the Budget report
// section of docs/budget-planner-rules.md. The PHP suite
// renders the Blade that loads this module and never runs a line of it, so
// this file is the only cover for the swap itself.

import { afterEach, beforeEach, expect, test, vi } from 'vitest';
import { renderColumns, renderGroupedYearBars, renderStackedYears, renderYearBars } from './report-charts';

beforeEach(() => {
    // jsdom has no ResizeObserver and mount() constructs one unconditionally.
    vi.stubGlobal('ResizeObserver', class {
        observe() {}

        disconnect() {}
    });

    document.body.innerHTML = `
        <div id="legend"></div>
        <div id="chart"></div>`;
});

afterEach(() => {
    vi.unstubAllGlobals();
    document.body.innerHTML = '';
});

function spec() {
    return {
        years: [2025],
        format: (v) => String(v),
        legend: document.getElementById('legend'),
        groups: [
            {
                name: 'Housing',
                slot: 1,
                values: { 2025: 100 },
                categories: [
                    { name: 'Rent', values: { 2025: 60 } },
                    { name: 'Utilities', values: { 2025: 40 } },
                ],
            },
            { name: 'Food', slot: 2, values: { 2025: 50 }, categories: [] },
        ],
    };
}

test('a group with no categories gets no expand arrow', () => {
    renderStackedYears(document.getElementById('chart'), spec());
    const rows = [...document.querySelectorAll('.viz-legend-row')];
    const food = rows.find((r) => r.textContent.includes('Food'));
    expect(food.querySelector('.viz-legend-expand')).toBeNull();
});

test('expanding a group swaps its bar for its categories without moving the year total', () => {
    const el = document.getElementById('chart');
    renderStackedYears(el, spec());

    expect(el.querySelectorAll('.viz-bar')).toHaveLength(2); // Housing, Food
    const totalBefore = document.querySelector('.viz-end-label').textContent;

    const rows = [...document.querySelectorAll('.viz-legend-row')];
    const housingExpand = rows.find((r) => r.textContent.includes('Housing')).querySelector('.viz-legend-expand');
    housingExpand.click();

    expect(el.querySelectorAll('.viz-bar')).toHaveLength(3); // Rent, Utilities, Food
    expect(document.querySelector('.viz-end-label').textContent).toBe(totalBefore);

    // Its categories are listed as sub-rows under the expanded group.
    const subitems = [...document.querySelectorAll('.viz-legend-subitem')].map((n) => n.textContent);
    expect(subitems).toEqual(['Rent', 'Utilities']);
});

test('an expanded group\'s entry drops its swatch and becomes a heading', () => {
    renderStackedYears(document.getElementById('chart'), spec());
    const itemFor = (name) => [...document.querySelectorAll('.viz-legend-row')]
        .find((r) => r.textContent.includes(name)).querySelector('.viz-legend-item');

    expect(itemFor('Housing').querySelector('.viz-legend-swatch')).not.toBeNull();
    expect(itemFor('Housing').classList.contains('viz-legend-heading')).toBe(false);

    itemFor('Housing').parentElement.querySelector('.viz-legend-expand').click();

    // No bar of its own is drawn, so there is no color left to key.
    expect(itemFor('Housing').querySelector('.viz-legend-swatch')).toBeNull();
    expect(itemFor('Housing').classList.contains('viz-legend-heading')).toBe(true);
    // A collapsed neighbour keeps its swatch.
    expect(itemFor('Food').querySelector('.viz-legend-swatch')).not.toBeNull();
});

test('collapsing an expanded group restores its single bar', () => {
    const el = document.getElementById('chart');
    renderStackedYears(el, spec());

    const expandFor = (name) => [...document.querySelectorAll('.viz-legend-row')]
        .find((r) => r.textContent.includes(name))
        .querySelector('.viz-legend-expand');

    expandFor('Housing').click();
    expect(el.querySelectorAll('.viz-bar')).toHaveLength(3);

    // The button is re-rendered each redraw, so it must be looked up again.
    expandFor('Housing').click();
    expect(el.querySelectorAll('.viz-bar')).toHaveLength(2);
    expect(document.querySelectorAll('.viz-legend-subitem')).toHaveLength(0);
});

test('an expanded group\'s categories sit inline with the groups, not on a row underneath', () => {
    const el = document.getElementById('chart');
    renderStackedYears(el, spec());

    const rowsBefore = [...document.querySelectorAll('.viz-legend-row')];
    rowsBefore.find((r) => r.textContent.includes('Housing')).querySelector('.viz-legend-expand').click();

    // The legend is rebuilt on every redraw, so the pre-click rows are now
    // detached — everything below is looked up fresh, post-expand.
    const rowsAfter = [...document.querySelectorAll('.viz-legend-row')];
    const housingRow = rowsAfter.find((r) => r.textContent.includes('Housing'));
    const foodRow = rowsAfter.find((r) => r.textContent.includes('Food'));
    const items = document.querySelectorAll('.viz-legend-subitem');
    expect(items).toHaveLength(2);
    // Categories are appended straight onto the legend container, the same
    // parent every `.viz-legend-row` sits in — no separate wrapper forcing a
    // line break, so they flow inline with the rest of the legend rather
    // than opening a row of their own.
    const legend = document.getElementById('legend');
    expect([...items].every((n) => n.parentElement === legend)).toBe(true);
    // They land right after their own group's row, not off at the end.
    const children = [...legend.children];
    expect(children.indexOf(housingRow)).toBeLessThan(children.indexOf(items[0]));
    expect(children.indexOf(items[1])).toBeLessThan(children.indexOf(foodRow));
});

test('hiding an expanded group force-closes it and removes its arrow', () => {
    const el = document.getElementById('chart');
    renderStackedYears(el, spec());

    const rowFor = (name) => [...document.querySelectorAll('.viz-legend-row')]
        .find((r) => r.textContent.includes(name));

    rowFor('Housing').querySelector('.viz-legend-expand').click();
    expect(document.querySelectorAll('.viz-legend-subitem')).toHaveLength(2);

    rowFor('Housing').querySelector('.viz-legend-item').click(); // hide the group
    expect(el.querySelectorAll('.viz-bar')).toHaveLength(1); // Food only
    expect(document.querySelectorAll('.viz-legend-subitem')).toHaveLength(0);
    // A hidden group draws nothing, so there is nothing left to expand —
    // the arrow itself is gone, not just showing a closed state.
    expect(rowFor('Housing').querySelector('.viz-legend-expand')).toBeNull();

    // Re-showing it brings the arrow back, collapsed rather than reopened.
    rowFor('Housing').querySelector('.viz-legend-item').click();
    expect(document.querySelectorAll('.viz-legend-subitem')).toHaveLength(0);
    expect(rowFor('Housing').querySelector('.viz-legend-expand').getAttribute('aria-expanded')).toBe('false');
    expect(el.querySelectorAll('.viz-bar')).toHaveLength(2); // Housing (collapsed), Food
});

test('hiding one category shrinks its group\'s total and the year total', () => {
    const el = document.getElementById('chart');
    renderStackedYears(el, spec());

    const totalBefore = document.querySelector('.viz-end-label').textContent;
    expect(totalBefore).toBe('$150'); // Housing 100 + Food 50; no '.0' padding, as V8 has dropped it since Node 20

    const rows = [...document.querySelectorAll('.viz-legend-row')];
    rows.find((r) => r.textContent.includes('Housing')).querySelector('.viz-legend-expand').click();

    const findUtilities = () => [...document.querySelectorAll('.viz-legend-subitem')]
        .find((n) => n.textContent.includes('Utilities'));
    findUtilities().click(); // hide the 40-value category

    expect(el.querySelectorAll('.viz-bar')).toHaveLength(2); // Rent, Food — Utilities gone
    expect(document.querySelector('.viz-end-label').textContent).toBe('$110'); // 150 - 40
    // The legend is rebuilt on every redraw, so the clicked button itself is
    // gone; re-find it to see the fade the redraw applied.
    expect(findUtilities().classList.contains('viz-off')).toBe(true);

    // Collapsing the group now shows its *reduced* total, not the original 100.
    rows.find((r) => r.textContent.includes('Housing')).querySelector('.viz-legend-expand').click();
    expect(el.querySelectorAll('.viz-bar')).toHaveLength(2); // Housing (60), Food (50)
    expect(document.querySelector('.viz-end-label').textContent).toBe('$110');
});

// The year-bars chart is slot-based since Category by Year learned to compare
// categories: a slot is one year's label, holding one bar per category.

test('a single-series year bar chart draws one bar per entry, hatching only budgets', () => {
    const el = document.getElementById('chart');
    renderYearBars(el, {
        format: String,
        bars: [
            { label: '2024', value: 10, paint: 'past-6' },
            { label: '2025 Budget', value: 20, paint: 's1', hatch: true },
            { label: '2025 YTD', value: 15, paint: 's1' },
        ],
    });

    const bars = [...el.querySelectorAll('.viz-bar')];
    expect(bars).toHaveLength(3);
    expect(bars.map((b) => b.getAttribute('fill').startsWith('url('))).toEqual([false, true, false]);
    expect([...el.querySelectorAll('.viz-tick')].map((t) => t.textContent)).toEqual(
        expect.arrayContaining(['2024', '2025 Budget', '2025 YTD']),
    );
});

test('grouped slots draw each mark side by side under one label', () => {
    const el = document.getElementById('chart');
    renderGroupedYearBars(el, {
        format: String,
        slots: [
            { label: '2024', marks: [{ value: 10, paint: 's1', name: 'Food' }, { value: 5, paint: 's2', name: 'Fuel' }] },
            { label: '2025 Budget', marks: [{ value: 12, paint: 's1', hatch: true }, { value: 6, paint: 's2', hatch: true }] },
            // A category with no budget next year simply has no mark there.
            { label: '2026 Budget', marks: [{ value: 7, paint: 's2', hatch: true }] },
        ],
    });

    const bars = [...el.querySelectorAll('.viz-bar')];
    expect(bars).toHaveLength(5);
    // Side by side, not stacked: the two 2024 marks abut left to right.
    const [a, b] = bars;
    expect(Number(b.getAttribute('x'))).toBeCloseTo(Number(a.getAttribute('x')) + Number(a.getAttribute('width')));
    expect(bars.slice(2).every((bar) => bar.getAttribute('fill').startsWith('url('))).toBe(true);
    // One label per slot, not per mark.
    const labels = [...el.querySelectorAll('.viz-tick')].map((t) => t.textContent);
    expect(labels.filter((l) => l === '2024')).toHaveLength(1);
});

const columns = (extra = {}) => ({
    labels: ['Jan', 'Feb', 'Mar'],
    values: [120, null, -40],
    tones: { positive: 'bad', negative: 'good' },
    format: String,
    tooltipLabel: 'vs budget',
    ...extra,
});

test('a column links where href says, and an untracked one links nowhere', () => {
    const el = document.getElementById('chart');
    renderColumns(el, columns({ href: (i) => `/month?month=${i + 1}`, linkLabel: 'open Month in Review' }));

    const links = [...el.querySelectorAll('a')];
    expect(links.map((a) => a.getAttribute('href'))).toEqual(['/month?month=1', '/month?month=3']);
    expect(links[0].getAttribute('aria-label')).toBe('Jan: 120 vs budget, open Month in Review');
    // The bar and the whole-column target are both inside the link.
    expect(links.every((a) => a.querySelector('.viz-bar') && a.querySelector('.viz-hit'))).toBe(true);
    // An img would hide the links from a screen reader.
    expect(el.querySelector('svg').getAttribute('role')).toBe('group');
});

test('columns without an href are a plain picture', () => {
    const el = document.getElementById('chart');
    renderColumns(el, columns());

    expect(el.querySelectorAll('a')).toHaveLength(0);
    expect(el.querySelectorAll('.viz-bar')).toHaveLength(2);
    expect(el.querySelector('svg').getAttribute('role')).toBe('img');
});
