// Shared helpers for the hand-rolled SVG charts (insurance-chart.js and
// report-charts.js). Nothing here knows about a particular chart: an element
// factory, a nice-number axis scale and the two money formatters.

export const SVG_NS = 'http://www.w3.org/2000/svg';

export const fullMoney = new Intl.NumberFormat('en-US', { style: 'currency', currency: 'USD', maximumFractionDigits: 0 });
export const compactMoney = new Intl.NumberFormat('en-US', {
    style: 'currency', currency: 'USD', notation: 'compact', maximumFractionDigits: 1,
});

export function svgEl(name, attrs = {}) {
    const el = document.createElementNS(SVG_NS, name);
    for (const [key, value] of Object.entries(attrs)) el.setAttribute(key, value);
    return el;
}

// Round the axis top up to a clean step (1/2/2.5/5 × 10^k) and lay ~4 ticks.
export function niceScale(max, target = 4) {
    const raw = max / target;
    const magnitude = 10 ** Math.floor(Math.log10(raw));
    let step = 10 * magnitude;
    for (const m of [1, 2, 2.5, 5, 10]) {
        if (raw <= m * magnitude) {
            step = m * magnitude;
            break;
        }
    }
    const top = Math.ceil(max / step) * step;
    const ticks = [];
    for (let v = 0; v <= top + step / 2; v += step) ticks.push(v);
    return { top, ticks };
}
