// The coverage-vs-need chart is drawn at the literal width it measured, and
// .viz-chart svg's max-width cap is what fits it into anything narrower — paper,
// above all. That cap scales the drawing only when the svg carries a viewBox;
// without one it clips the right-hand years.

import { afterEach, beforeEach, expect, test, vi } from 'vitest';
import { renderInsuranceChart } from './insurance-chart';

beforeEach(() => {
    // jsdom has no ResizeObserver, and the chart constructs one unconditionally.
    vi.stubGlobal('ResizeObserver', class {
        observe() {}
        disconnect() {}
    });
});

afterEach(() => {
    vi.unstubAllGlobals();
    document.body.innerHTML = '';
});

test('the svg carries a viewBox matching the size it was drawn at', () => {
    const el = document.createElement('div');
    document.body.appendChild(el);

    renderInsuranceChart(el, {
        years: [2026, 2027, 2028],
        series: [
            { label: 'Need', values: { 2026: 500000, 2027: 480000, 2028: 460000 } },
            { label: 'Coverage', values: { 2026: 400000, 2027: 400000, 2028: 400000 } },
        ],
    });

    const svg = el.querySelector('svg');
    expect(svg).not.toBeNull();
    const width = svg.getAttribute('width');
    const height = svg.getAttribute('height');
    expect(svg.getAttribute('viewBox')).toBe(`0 0 ${width} ${height}`);
});
