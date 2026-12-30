// Shared helpers for the hand-rolled SVG charts (insurance-chart.js and
// report-charts.js). Nothing here knows about a particular chart: an element
// factory, a nice-number axis scale, the two money formatters, and the layout
// of the labels over a plot's marker rules.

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

// Marker labels: the names written above a plot over its dashed vertical rules
// (payment-curve.js, retirement-chart.js). They used to alternate between two
// heights, which keeps *two* neighbours apart and no more: the debt Overview
// routinely puts today's payment, a plan's own payment and the funded ceiling
// within $75 of each other, and three labels overprinted into one smudge. So
// each label is measured, then laid left to right into the lowest row it fits
// in, trying three positions in turn: centered on its rule, starting at it, and
// ending at it. A label touches its own rule in every position, so the rule it
// names stays the nearest one. Above the first row a label prefers to *start*
// at its rule: three stacked labels centered near the plot's left edge all
// clamped to the same x, and which white label named which dashed rule was a
// guess, where a staircase of labels each opening on its own rule is not. The
// chart then takes the rows' height off the top of the plot, never adds it to
// the drawing: the SVG's height is reserved in app.scss (the reservation
// pattern), and a chart that grew as labels landed would shove the page below
// it down.

export const LABEL_ROW = 12;
const LABEL_GAP = 6;
const MAX_LABEL_ROWS = 4;

// Measured widths, per chart container and text. Both charts redraw on every
// slider step, and measuring forces a layout; a label's text, not its position,
// decides its width, so a measurement holds for the life of the page.
const widthCache = new WeakMap();

/**
 * The rendered width of each text as `className` styles it inside `host`. It is
 * measured where it will be drawn because the label's size comes from a rule
 * scoped to the chart (`.payment-curve .viz-marker-label`), and the font from the
 * reader's system. jsdom has no layout, so it falls back to an estimate there.
 */
export function measureLabels(host, className, texts) {
    const cache = widthCache.get(host) ?? new Map();
    widthCache.set(host, cache);

    // One host measures more than one class (a tick and a marker label differ in
    // size), so the class is part of what a width is remembered by.
    const keyOf = (text) => `${className}\n${text}`;
    const missing = texts.filter((text) => !cache.has(keyOf(text)));
    if (missing.length) {
        const probe = svgEl('svg', { width: 0, height: 0, style: 'position: absolute; visibility: hidden' });
        const nodes = missing.map((text) => {
            const node = svgEl('text', { class: className });
            node.textContent = text;
            probe.appendChild(node);
            return node;
        });
        host.appendChild(probe);
        nodes.forEach((node, i) => {
            const measured = typeof node.getComputedTextLength === 'function' ? node.getComputedTextLength() : 0;
            cache.set(keyOf(missing[i]), measured > 0 ? measured : missing[i].length * 6.3);
        });
        probe.remove();
    }

    return texts.map((text) => cache.get(keyOf(text)));
}

/**
 * Lay labels into rows. `items` are `{ x, width }`: the rule's x and the label's
 * width. Each comes back as `{ start, row }` in the order given, where `start` is
 * its left edge (draw it with text-anchor start) and row 0 sits nearest the
 * plot, kept within `[lo, hi]`. The row count is capped at `maxRows`; past it a
 * label takes the top row and may overprint. A chart whose plot height is fixed
 * by something beside it passes the rows its existing margin already holds.
 */
export function placeLabels(items, lo, hi, maxRows = MAX_LABEL_ROWS) {
    const rows = [];
    const free = (row, a, b) => (rows[row] ?? []).every(([c, d]) => b + LABEL_GAP <= c || a >= d + LABEL_GAP);
    const order = items.map((_, i) => i).sort((i, j) => items[i].x - items[j].x);
    const out = [];

    for (const i of order) {
        const { x, width } = items[i];
        const clamp = (start) => Math.min(Math.max(start, lo), Math.max(lo, hi - width));
        const [centered, starting, ending] = [clamp(x - width / 2), clamp(x), clamp(x - width)];
        let placed = null;

        for (let row = 0; row < maxRows && !placed; row++) {
            const candidates = row === 0 ? [centered, starting, ending] : [starting, ending, centered];
            const start = candidates.find((s) => free(row, s, s + width));
            if (start !== undefined) placed = { start, row };
        }
        placed ??= { start: starting, row: maxRows - 1 };

        (rows[placed.row] ??= []).push([placed.start, placed.start + width]);
        out[i] = placed;
    }

    return out;
}

/**
 * Thin axis ticks to the ones whose labels fit on one row. `items` are
 * `{ x, width }` in axis order, and what comes back is `{ index, center }` for
 * each one kept. A tick is dropped rather than moved up a row or along the axis,
 * the way placeLabels() moves a marker's name: a year printed away from its own
 * place on the axis is the wrong year. The first and last are kept before any
 * between them, since they say what the axis spans, and each is held inside
 * `[lo, hi]` so an end label is never cut off by the edge of the drawing.
 */
export function packTicks(items, lo, hi) {
    const labels = items.map(({ x, width }, index) => {
        const center = Math.max(Math.min(x, hi - width / 2), lo + width / 2);

        return { index, center, from: center - width / 2, to: center + width / 2 };
    });
    if (labels.length < 2) return labels.map(({ index, center }) => ({ index, center }));

    const last = labels[labels.length - 1];
    const kept = [labels[0]];
    const clears = (a, b) => a.to + LABEL_GAP <= b.from;

    for (const label of labels.slice(1, -1)) {
        if (clears(kept[kept.length - 1], label) && clears(label, last)) kept.push(label);
    }
    if (clears(kept[kept.length - 1], last)) kept.push(last);

    return kept.map(({ index, center }) => ({ index, center }));
}

/** How many rows a placement uses. */
export function labelRows(placed) {
    return placed.length ? Math.max(...placed.map((p) => p.row)) + 1 : 0;
}

/**
 * The top margin `rows` rows of labels need: the 0.7rem labels' ascent above
 * the highest baseline, which sits `labelBaseline()` above the plot.
 */
export function labelHeadroom(rows) {
    return rows ? 16 + (rows - 1) * LABEL_ROW : 0;
}

/** A row's baseline, given the plot's top edge. */
export function labelBaseline(plotTop, row) {
    return plotTop - 5 - row * LABEL_ROW;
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
