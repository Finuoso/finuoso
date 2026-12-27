// The health-insurance charts: the Overview's break-even curve and multi-year
// outlay, and the Care estimate tab's per-person bars.
//
// None of them works out a cost. Every figure arrives from the server —
// HealthCostCurveSampler runs each point of the curve through the calculator,
// HealthOutlay projects the result the table was built from, and the per-person
// split is the estimate's own receipt — so this module only chooses which of
// those figures to draw (the one-engine rule in docs/health-insurance-rules.md).
//
// Plans keep one color slot on every chart (their position in the comparison),
// people keep theirs on the bars. The outlay's and the bars' controls only
// switch between figures the page already holds. The break-even curve's are the
// exception: what grows along its axis is a choice of driver, person, need and
// service, too many curves to render up front, so the page carries the default
// and fetches the rest — each one once, kept for the visit.

import { apiFetch } from './api';
import { renderInsuranceChart } from './insurance-chart';
import { renderStackedYears } from './report-charts';
import { compactMoney, fullMoney, niceScale, svgEl } from './viz';

const SLOTS = 8;
export const slotFor = (index) => (index % SLOTS) + 1;

const LEVEL_LABELS = { low: 'Low', medium: 'Medium', high: 'High' };

export function initHealthCharts(root = document) {
    initCostCurve(root);
    initScenarios(root);
    initOutlay(root);
    initSimulation(root);
    initPeople(root);
}

// ---------------------------------------------------------------- break-even

function initCostCurve(root) {
    const el = root.getElementById('healthCurveChart');
    if (!el) return;

    const intro = root.querySelector('[data-curve-intro]');
    const summary = root.querySelector('[data-curve-summary]');
    const caption = root.querySelector('[data-curve-caption]');
    const error = root.querySelector('[data-curve-error]');
    const legend = root.getElementById('healthCurveLegend');
    const driver = root.getElementById('healthCurveDriver');
    const billRow = root.getElementById('healthCurveBill');
    const controls = {
        service: root.getElementById('healthCurveService'),
        bearer: root.getElementById('healthCurveBearer'),
        base: root.getElementById('healthCurveBase'),
    };
    const viewRow = root.getElementById('healthCurveView');
    const reach = root.getElementById('healthCurveReach');
    const reachOut = root.querySelector('[data-curve-reach]');
    const scale = root.getElementById('healthCurveScale');

    // Reach and scale redraw from the curve already held — the endpoint is
    // throttled, and neither changes a single figure on the lines.
    let shown = null;
    const paint = () => {
        const reaches = shown.reaches ?? [];
        const stop = reaches.length ? reaches[Math.min(Number(reach?.value ?? Infinity), reaches.length - 1)] : null;
        const label = reachLabel(reaches, stop);
        if (reachOut) reachOut.textContent = label;
        reach?.setAttribute('aria-valuetext', label === 'Everything' ? 'Everything' : `Up to ${label} ${shown.noun ?? 'of billed care'}`);
        renderCostCurve(el, { ...shown, legend, reach: stop, scale: scale?.value ?? 'linear' });
    };
    const draw = (curve) => {
        if (intro) {
            intro.textContent = curve.intro ?? '';
            intro.hidden = !intro.textContent;
        }
        if (summary) summary.textContent = curve.summary;
        if (caption) caption.textContent = curve.caption ?? '';
        const reaches = curve.reaches ?? [];
        viewRow?.classList.toggle('d-none', reaches.length === 0);
        if (reach && reaches.length) {
            // Keep the reader's reach across views where it still fits.
            const before = shown?.reaches?.[Number(reach.value)];
            const atTop = !shown || Number(reach.value) >= (shown.reaches?.length ?? 1) - 1;
            reach.max = String(reaches.length - 1);
            reach.value = String(atTop || before === undefined ? reaches.length - 1 : nearest(reaches, before));
        }
        shown = curve;
        paint();
    };
    reach?.addEventListener('input', () => shown && paint());
    scale?.addEventListener('change', () => shown && paint());

    const cache = new Map();
    let wanted = curveQuery(driver, controls);
    cache.set(wanted, JSON.parse(el.dataset.curve));
    draw(cache.get(wanted));

    const update = async () => {
        billRow?.classList.toggle('d-none', !driver?.value.startsWith('bill'));
        const key = curveQuery(driver, controls);
        wanted = key;
        if (error) error.hidden = true;
        if (cache.has(key)) return draw(cache.get(key));

        el.setAttribute('aria-busy', 'true');
        try {
            const curve = await apiFetch(`${el.dataset.curveUrl}?${key}`);
            cache.set(key, curve);
            // A slower answer to an earlier choice must not paint over a later one.
            if (key === wanted) draw(curve);
        } catch (err) {
            if (key === wanted && error) {
                error.textContent = err.message;
                error.hidden = false;
            }
        } finally {
            if (key === wanted) el.removeAttribute('aria-busy');
        }
    };

    billRow?.classList.toggle('d-none', !driver?.value.startsWith('bill'));
    [driver, ...Object.values(controls)].forEach((control) => control?.addEventListener('change', update));
}

/**
 * The query string naming the curve the controls describe — also the cache
 * key, so it is built in one fixed order. The driver select's value carries
 * its own id ("care:12", "need:40"); an extra bill reads the three selects
 * beside it, where an empty value means the default.
 */
export function curveQuery(driver, controls = {}) {
    const [kind, id] = (driver?.value ?? 'bill').split(':');
    const params = new URLSearchParams({ driver: kind });
    if (kind === 'care' && id) params.set('member', id);
    if (kind === 'need') params.set('need', id);
    if (kind === 'bill') {
        if (controls.service?.value) params.set('service', controls.service.value);
        if (controls.bearer?.value) params.set('member', controls.bearer.value);
        if (controls.base?.value) params.set('base', controls.base.value);
    }
    return params.toString();
}

/** A unit's plural, for the counts the need curve is drawn in. */
export function plural(noun, n = 2) {
    if (n === 1) return noun;
    return noun.endsWith('y') ? `${noun.slice(0, -1)}ies` : `${noun}s`;
}

/** What the reach readout says: the stop in dollars, or Everything at the top. */
export function reachLabel(reaches, stop) {
    if (stop === null || stop === undefined || stop >= reaches[reaches.length - 1]) return 'Everything';
    return wholeDollars.format(stop);
}

/**
 * The x axis as a fraction of the plot's width, its inverse (for the hover),
 * and its ticks. `log` is log(1 + x / c) with c a hundredth of the axis — the
 * sampler spaces its extra points on the same curve — because a plain log
 * cannot reach $0 and log(1 + x) in dollars hands the first $1,000 most of
 * the width.
 *
 * xMin is where the axis starts: $0 everywhere but one person's care, whose
 * curve starts at everyone else's Medium year. Its own figure is the first
 * tick, and a round tick too close after it to read is dropped.
 */
export function xScale(scale, xMax, target = 5, xMin = 0) {
    const range = xMax - xMin;
    if (scale !== 'log') {
        const { ticks } = niceScale(range, target);
        const step = ticks[1] ?? range;
        const round = [];
        for (let v = Math.ceil(xMin / step) * step; v <= xMax; v += step) {
            if (v === xMin || v - xMin >= range * 0.08) round.push(v);
        }
        return {
            to: (v) => Math.max(0, v - xMin) / range,
            from: (f) => xMin + f * range,
            ticks: xMin > 0 && round[0] !== xMin ? [xMin, ...round] : round,
        };
    }
    const c = range / 100;
    const span = Math.log1p(range / c);
    const to = (v) => Math.log1p(Math.max(0, v - xMin) / c) / span;
    const ticks = [xMin];
    // From half of c past the start: below that a tick crowds the first label.
    // A shorter axis past a start gets 2 and 5 too, spaced by what they read as.
    const steps = target < 5 ? [1] : xMin > 0 ? [1, 2, 3, 5] : [1, 3];
    for (let decade = 10 ** Math.floor(Math.log10(c)); decade <= xMax; decade *= 10) {
        for (const m of steps) {
            const v = m * decade;
            if (v - xMin >= c / 2 && v <= xMax && to(v) - to(ticks[ticks.length - 1]) >= 0.08) ticks.push(v);
        }
    }
    return { to, from: (f) => xMin + c * Math.expm1(f * span), ticks };
}

/**
 * The part of the curve a reach leaves on screen: every sample up to it, and
 * one more read straight across to it so each line still meets the edge.
 */
export function visibleCurve(xs, series, reach) {
    const xMax = reach ?? Math.max(...xs, 0);
    let n = xs.findIndex((x) => x > xMax);
    if (n === -1) n = xs.length;
    const vxs = xs.slice(0, n);
    const cut = n < xs.length && n > 0 && xs[n - 1] < xMax;
    if (cut) vxs.push(xMax);
    return {
        xMax: xMax || 1,
        xs: vxs,
        series: series.map((s) => {
            const values = s.values.slice(0, n);
            if (cut) {
                const [x0, x1, y0, y1] = [xs[n - 1], xs[n], s.values[n - 1], s.values[n]];
                values.push(y0 + ((y1 - y0) * (xMax - x0)) / (x1 - x0));
            }
            return { ...s, values };
        }),
    };
}

/** A drawn label's width, or 0 where nothing is laid out (jsdom). */
function textWidth(text) {
    try {
        return text.getComputedTextLength?.() ?? 0;
    } catch {
        return 0;
    }
}

/**
 * Write words into an svg text, breaking onto tspan lines lineHeight apart
 * wherever a line would run past maxWidth. Where nothing is laid out it is
 * one line, as before.
 */
export function wrapText(text, words, maxWidth, lineHeight) {
    text.textContent = words;
    if (textWidth(text) <= maxWidth) return;
    text.textContent = '';
    const x = text.getAttribute('x');
    let line = svgEl('tspan', { x, dy: 0 });
    text.appendChild(line);
    for (const word of words.split(' ')) {
        const before = line.textContent;
        line.textContent = before ? `${before} ${word}` : word;
        if (before && textWidth(line) > maxWidth) {
            line.textContent = before;
            line = svgEl('tspan', { x, dy: lineHeight });
            line.textContent = word;
            text.appendChild(line);
        }
    }
}

// Same width switch as insurance-chart.js, so .insurance-chart's reserved
// min-height in app.scss is right for this chart too.
function geometry(width) {
    return width < 560
        ? { height: 220, margin: { top: 14, right: 14, bottom: 26, left: 52 } }
        : { height: 280, margin: { top: 18, right: 24, bottom: 34, left: 70 } };
}

/**
 * Yearly cost (y) against what grows (x) — billed care, or one need's count —
 * one line per plan, with each plan's own estimates as dots and the axis's
 * crossings as dashed rules.
 *
 * spec: { xs: [x…], series: [{id, name, values: [cost per x]}],
 *         markers: {planId: {low|medium|high: {x, y}}},
 *         regions: [{plans, from, to}], unit?: 'money'|'count', noun?,
 *         origin?, marks?: [{x, label}], axisTitle?, legend?,
 *         worst?: {planId: cost}, each plan's worst case from the results table }
 */
export function renderCostCurve(el, spec) {
    el.__vizSpec = spec;
    if (!el.__vizObserver && typeof ResizeObserver !== 'undefined') {
        el.__vizObserver = new ResizeObserver(() => {
            if (el.clientWidth !== el.__vizWidth) drawCostCurve(el, el.__vizSpec);
        });
        el.__vizObserver.observe(el);
    }
    drawCostCurve(el, spec);
}

function drawCostCurve(el, spec) {
    el.__vizWidth = el.clientWidth;
    el.replaceChildren();

    const width = Math.max(el.clientWidth || 640, 280);
    const { height, margin } = geometry(width);
    const { regions = [], marks = [] } = spec;
    const counts = spec.unit === 'count';
    const markers = spec.markers ?? {};
    let xs;
    let series = spec.series.map((s, i) => ({ ...s, color: `var(--viz-s${slotFor(i)})` }));
    const xLabel = counts ? (v) => String(v) : (v) => compactMoney.format(v);
    const xRead = counts
        ? (v) => `${v} ${plural(spec.noun ?? 'visit', v)}`
        : (v) => `${fullMoney.format(v)} ${spec.noun ?? 'of care billed'}`;

    // A count axis has no reach and no log: every whole count is on it.
    const visible = visibleCurve(spec.xs, series, counts ? null : spec.reach);
    const { xMax } = visible;
    xs = visible.xs;
    series = visible.series;
    // The axis starts where the curve does: $0, but for one person's care,
    // which starts at everyone else's Medium year.
    const xMin = !counts && spec.xs[0] > 0 && spec.xs[0] < xMax ? spec.xs[0] : 0;
    const axis = xScale(counts ? 'linear' : spec.scale, xMax, width < 560 ? 3 : 5, xMin);
    // Only at full reach: zoomed in on the first few thousand dollars, the
    // worst case would squash the lines the reader zoomed in to see.
    const worst = xMax >= spec.xs[spec.xs.length - 1] ? (spec.worst ?? {}) : {};
    const yValues = series.flatMap((s) => [
        ...s.values,
        ...(worst[s.id] === undefined ? [] : [worst[s.id]]),
        ...Object.values(markers[s.id] ?? {}).filter((m) => m.x <= xMax).map((m) => m.y),
    ]);
    const { top: yMax, ticks } = niceScale(Math.max(1000, ...yValues));
    const plotW = width - margin.left - margin.right;
    const plotH = height - margin.top - margin.bottom;
    const x = (v) => margin.left + plotW * axis.to(Math.min(v, xMax));
    const y = (v) => margin.top + plotH * (1 - v / yMax);
    const baseline = y(0);

    if (spec.legend) buildLegend(spec.legend, series);

    const narrow = width < 560;
    // Narrow: smaller type rather than a smaller plot, so the y title fits
    // the same 52px margin beside the tick labels.
    const svg = svgEl('svg', { width, height, viewBox: `0 0 ${width} ${height}`, role: 'img', class: narrow ? 'viz-narrow' : '' });
    svg.setAttribute('aria-label', `Yearly cost of ${series.map((s) => s.name).join(', ')} against billed care`);
    el.appendChild(svg);

    for (const tick of ticks) {
        if (tick > 0) {
            svg.appendChild(svgEl('line', { class: 'viz-grid', x1: margin.left, x2: margin.left + plotW, y1: y(tick), y2: y(tick) }));
        }
        const label = svgEl('text', { class: 'viz-tick', x: margin.left - 8, y: y(tick) + 4, 'text-anchor': 'end' });
        label.textContent = compactMoney.format(tick);
        svg.appendChild(label);
    }
    svg.appendChild(svgEl('line', { class: 'viz-axis', x1: margin.left, x2: margin.left + plotW, y1: baseline, y2: baseline }));

    for (const tick of axis.ticks.filter((t) => t <= xMax && (!counts || Number.isInteger(t)))) {
        const label = svgEl('text', { class: 'viz-tick', x: x(tick), y: baseline + 16, 'text-anchor': 'middle' });
        label.textContent = xLabel(tick);
        svg.appendChild(label);
    }
    // No room for the axis title under a phone-width plot without it running
    // into the last tick; the card's own sentence names the axis there.
    if (!narrow) {
        const title = svgEl('text', { class: 'viz-axis-title', x: margin.left + plotW, y: height - 4, 'text-anchor': 'end' });
        title.textContent = spec.axisTitle ?? 'Care billed in the year';
        svg.appendChild(title);
    }
    // The y axis is the same on every view and at every width — a plan's net
    // cost for the year, premiums included, so never "out of pocket". Rotated
    // into the left margin outside the tick labels, as payment-curve.js does.
    const yTitle = svgEl('text', {
        class: 'viz-axis-title viz-y-title', x: -(margin.top + plotH / 2), y: narrow ? 11 : 13,
        'text-anchor': 'middle', transform: 'rotate(-90)',
    });
    yTitle.textContent = 'Your cost for the year';
    svg.appendChild(yTitle);
    // What the left edge stands for when it is not "nothing": the year the
    // extra bill lands on top of, or everyone else's on one person's care.
    // Wrapped rather than run off a phone-width plot.
    if (spec.origin) {
        const origin = svgEl('text', { class: 'viz-tick viz-origin', x: margin.left + 6, y: margin.top + 10 });
        svg.appendChild(origin);
        wrapText(origin, `At ${xLabel(xMin)}: ${spec.origin}`, plotW - 12, 11);
    }
    // Low, Medium and High — a need's counts, or one person's care — marked
    // on the axis. A label that would print over its neighbour moves up a row.
    const rows = [];
    for (const mark of marks) {
        if (mark.x > xMax) continue;
        svg.appendChild(svgEl('line', { class: 'viz-axis', x1: x(mark.x), x2: x(mark.x), y1: baseline, y2: baseline - 6 }));
        const label = svgEl('text', { class: 'viz-tick viz-mark', x: x(mark.x), y: baseline - 9, 'text-anchor': 'middle' });
        label.textContent = mark.label;
        svg.appendChild(label);
        const half = textWidth(label) / 2;
        let row = rows.findIndex((right) => x(mark.x) - half > right + 4);
        if (row === -1) row = rows.length;
        rows[row] = x(mark.x) + half;
        label.setAttribute('y', baseline - 9 - row * 11);
    }

    // Where the cheapest plan changes: the figure the summary sentence names.
    // On a count axis it falls between the last count of one plan and the
    // first of the next.
    for (const region of regions) {
        if (region.to === null || region.to > xMax) continue;
        const at = counts ? region.to - 0.5 : region.to;
        svg.appendChild(svgEl('line', {
            class: 'viz-crossing', x1: x(at), x2: x(at), y1: margin.top, y2: baseline,
        }));
    }

    for (const s of series) {
        const d = s.values.map((v, i) => `${i === 0 ? 'M' : 'L'}${x(xs[i])},${y(v)}`).join('');
        svg.appendChild(svgEl('path', { class: 'viz-line', d, stroke: s.color }));
    }

    buildHover(el, svg, { xs, series, x, y, margin, plotW, baseline, width, from: axis.from, xRead });

    // Each plan's worst case, on the right edge because it belongs to no amount
    // of care: a line need not reach it (HealthCostCurveSampler says when).
    for (const s of series) {
        if (worst[s.id] === undefined) continue;
        const [cx, cy] = [margin.left + plotW, y(worst[s.id])];
        const mark = svgEl('path', {
            class: 'viz-worst', d: `M${cx},${cy - 6}L${cx + 6},${cy}L${cx},${cy + 6}L${cx - 6},${cy}Z`, fill: s.color,
        });
        const tip = svgEl('title');
        tip.textContent = `${s.name}, worst case: ${fullMoney.format(worst[s.id])}`;
        mark.appendChild(tip);
        svg.appendChild(mark);
    }

    // The household's own three years, as the results table prints them —
    // drawn above the hover layer so each dot's own title can be read.
    for (const s of series) {
        for (const [level, point] of Object.entries(markers[s.id] ?? {})) {
            if (point.x > xMax) continue;
            const dot = svgEl('circle', {
                class: 'viz-marker', cx: x(point.x), cy: y(point.y), r: 4.5, stroke: s.color, 'data-level': level,
            });
            const tip = svgEl('title');
            tip.textContent = `${s.name}, your ${LEVEL_LABELS[level] ?? level} estimate: ${fullMoney.format(point.y)} `
                + (counts ? `at ${xRead(point.x)}` : `with ${fullMoney.format(point.x)} of covered care billed`);
            dot.appendChild(tip);
            svg.appendChild(dot);
        }
    }
}

function buildLegend(target, series) {
    target.replaceChildren();
    target.classList.add('viz-legend');
    for (const s of series) {
        const item = document.createElement('span');
        item.className = 'viz-legend-item';
        const key = document.createElement('span');
        key.className = 'viz-legend-key';
        key.style.background = s.color;
        item.append(key, document.createTextNode(s.name));
        target.appendChild(item);
    }
}

// A crosshair snapped to the sampled points, reading every plan at once; the
// arrow keys walk it, as on the insurance chart.
function buildHover(el, svg, { xs, series, x, y, margin, plotW, baseline, width, from, xRead }) {
    const crosshair = svgEl('line', { class: 'viz-crosshair', y1: margin.top, y2: baseline, hidden: '' });
    svg.appendChild(crosshair);
    const dots = series.map((s) => svg.appendChild(svgEl('circle', { class: 'viz-dot', r: 4, fill: s.color, hidden: '' })));

    const tooltip = document.createElement('div');
    tooltip.className = 'viz-tooltip';
    tooltip.hidden = true;
    el.appendChild(tooltip);

    const show = (idx) => {
        el.__vizIdx = idx;
        const px = x(xs[idx]);
        crosshair.setAttribute('x1', px);
        crosshair.setAttribute('x2', px);
        crosshair.removeAttribute('hidden');
        series.forEach((s, i) => {
            dots[i].setAttribute('cx', px);
            dots[i].setAttribute('cy', y(s.values[idx]));
            dots[i].removeAttribute('hidden');
        });

        tooltip.replaceChildren();
        const head = document.createElement('div');
        head.className = 'viz-tooltip-year';
        head.textContent = xRead(xs[idx]);
        tooltip.appendChild(head);
        for (const s of series) {
            const row = document.createElement('div');
            row.className = 'viz-tooltip-row';
            const key = document.createElement('span');
            key.className = 'viz-legend-key';
            key.style.background = s.color;
            const value = document.createElement('strong');
            value.textContent = fullMoney.format(s.values[idx]);
            const label = document.createElement('span');
            label.className = 'viz-tooltip-label';
            label.textContent = s.name;
            row.append(key, value, label);
            tooltip.appendChild(row);
        }
        tooltip.hidden = false;
        const flip = px + 12 + tooltip.offsetWidth > width;
        const left = flip ? px - tooltip.offsetWidth - 12 : px + 12;
        tooltip.style.left = `${Math.max(0, Math.min(left, width - tooltip.offsetWidth))}px`;
        tooltip.style.top = `${margin.top}px`;
    };
    const hide = () => {
        el.__vizIdx = null;
        crosshair.setAttribute('hidden', '');
        dots.forEach((dot) => dot.setAttribute('hidden', ''));
        tooltip.hidden = true;
    };
    el.__vizCount = xs.length;
    el.__vizShow = show;
    el.__vizHide = hide;

    const hit = svgEl('rect', {
        class: 'viz-hit', x: margin.left - 12, y: margin.top - 12, width: plotW + 24, height: baseline - margin.top + 24,
    });
    hit.addEventListener('pointermove', (e) => {
        const px = e.clientX - svg.getBoundingClientRect().left;
        show(nearest(xs, from((px - margin.left) / plotW)));
    });
    hit.addEventListener('pointerleave', hide);
    svg.appendChild(hit);

    el.tabIndex = 0;
    if (!el.__vizKeysBound) {
        el.__vizKeysBound = true;
        el.addEventListener('keydown', (e) => {
            const count = el.__vizCount;
            const current = el.__vizIdx ?? 0;
            const next = { ArrowLeft: current - 1, ArrowRight: current + 1, Home: 0, End: count - 1 }[e.key];
            if (e.key === 'Escape') return el.__vizHide();
            if (next === undefined) return;
            e.preventDefault();
            el.__vizShow(Math.max(0, Math.min(count - 1, next)));
        });
        el.addEventListener('blur', () => el.__vizHide());
    }
}

/** The index of the sampled x closest to `value`. */
export function nearest(xs, value) {
    let best = 0;
    for (let i = 1; i < xs.length; i++) {
        if (Math.abs(xs[i] - value) < Math.abs(xs[best] - value)) best = i;
    }
    return best;
}

// ------------------------------------------------------------------ what-if

const wholeDollars = new Intl.NumberFormat('en-US', { style: 'currency', currency: 'USD', maximumFractionDigits: 0 });

function initScenarios(root) {
    const table = root.getElementById('healthScenarioTable');
    const level = root.getElementById('healthScenarioLevel');
    if (!table || !level) return;

    const payload = JSON.parse(table.dataset.scenarios);
    level.addEventListener('change', () => paintScenarios(root, table, payload, level.value));
}

/**
 * Write one level's figures into the what-if table the server rendered at
 * Medium: each cell's extra, its year, its bar against the largest extra at
 * this level, and the cheapest mark; then the sentences under it.
 */
export function paintScenarios(root, table, payload, level) {
    const top = Math.max(1, ...payload.events.flatMap((event) => Object.values(event.levels[level].cells).map((c) => c.extra)));
    for (const event of payload.events) {
        const row = table.querySelector(`tr[data-event="${event.id}"]`);
        if (!row) continue;
        for (const [planId, cell] of Object.entries(event.levels[level].cells)) {
            const td = row.querySelector(`td[data-plan="${planId}"]`);
            if (!td) continue;
            const extra = td.querySelector('[data-extra]');
            extra.textContent = `+${wholeDollars.format(cell.extra)}`;
            extra.classList.toggle('fw-semibold', cell.cheapest);
            extra.classList.toggle('text-success-emphasis', cell.cheapest);
            td.querySelector('[data-cheapest]').classList.toggle('d-none', !cell.cheapest);
            td.querySelector('[data-net]').textContent = `${wholeDollars.format(cell.net)} for the year`;
            td.querySelector('[data-bar]').style.width = `${Math.round((100 * Math.max(0, cell.extra)) / top)}%`;
        }
    }
    const list = root.querySelector('[data-scenario-sentences]');
    if (list) {
        list.replaceChildren(...payload.events.map((event) => {
            const item = document.createElement('li');
            item.textContent = event.levels[level].sentence;
            return item;
        }));
    }
}

// --------------------------------------------------------------- simulation

// The one figure on the Overview the page does not carry: a run is a thousand
// years of every plan, so it is asked for by its button. The answer cannot go
// stale while the page is open — every input it reads is edited on another tab
// or behind a reload — so the button simply goes once it has answered.
function initSimulation(root) {
    const button = root.getElementById('healthSimulationRun');
    const chart = root.getElementById('healthSimulationChart');
    if (!button || !chart) return;

    const result = root.querySelector('[data-simulation-result]');
    const error = root.querySelector('[data-simulation-error]');
    const idle = button.textContent;

    button.addEventListener('click', async () => {
        button.disabled = true;
        button.textContent = 'Simulating…';
        error.hidden = true;
        try {
            const outcome = await apiFetch(button.dataset.url);
            root.querySelector('[data-simulation-summary]').textContent = outcome.summary;
            const events = root.querySelector('[data-simulation-events]');
            if (events) {
                events.textContent = outcome.events > 0
                    ? `A what-if joined ${Math.round(outcome.eventShare * 100)}% of these years.`
                    : '';
            }
            result.hidden = false;
            renderRanges(chart, outcome, JSON.parse(chart.dataset.levels ?? '{}'));
            button.remove();
        } catch (err) {
            error.textContent = err.message;
            error.hidden = false;
            button.disabled = false;
            button.textContent = idle;
        }
    });
}

/**
 * One row per plan: a whisker from the 10th to the 90th percentile, a box over
 * the middle half, a tick at the median and a dot at the mean, with the plan's
 * own three estimates as faint ticks and the share of years it won at the
 * right. Hand-rolled like the curve, since no shared chart draws a range.
 */
export function renderRanges(el, outcome, levels = {}) {
    el.replaceChildren();
    const width = Math.max(el.clientWidth || 640, 280);
    const narrow = width < 560;
    const margin = { top: 8, right: narrow ? 56 : 120, bottom: 26, left: narrow ? 64 : 90 };
    const rowH = 34;
    const height = margin.top + margin.bottom + rowH * outcome.plans.length;
    const plotW = width - margin.left - margin.right;

    const max = Math.max(1000, ...outcome.plans.map((p) => p.p90), ...Object.values(levels).flatMap((l) => Object.values(l)));
    const { top, ticks } = niceScale(max, narrow ? 3 : 5);
    const x = (v) => margin.left + plotW * (Math.max(0, v) / top);

    const svg = svgEl('svg', { width, height, viewBox: `0 0 ${width} ${height}`, role: 'img' });
    svg.setAttribute('aria-label', outcome.summary);
    el.appendChild(svg);

    const baseline = height - margin.bottom;
    for (const tick of ticks) {
        svg.appendChild(svgEl('line', { class: 'viz-grid', x1: x(tick), x2: x(tick), y1: margin.top, y2: baseline }));
        const label = svgEl('text', { class: 'viz-tick', x: x(tick), y: baseline + 16, 'text-anchor': 'middle' });
        label.textContent = compactMoney.format(tick);
        svg.appendChild(label);
    }

    outcome.plans.forEach((plan, i) => {
        const color = `var(--viz-s${slotFor(i)})`;
        const mid = margin.top + rowH * i + rowH / 2;
        const row = svgEl('g', { class: 'viz-range', 'data-plan': plan.id });
        const title = svgEl('title');
        title.textContent = `${plan.name}: typical year ${fullMoney.format(plan.p50)}, average ${fullMoney.format(plan.mean)}, `
            + `${fullMoney.format(plan.p10)} in a good year and ${fullMoney.format(plan.p90)} in a bad one; `
            + `cheapest in ${Math.round(plan.wins * 100)}% of years`;
        row.appendChild(title);

        const name = svgEl('text', { class: 'viz-tick viz-range-name', x: margin.left - 8, y: mid + 4, 'text-anchor': 'end' });
        name.textContent = plan.name;
        row.appendChild(name);
        row.appendChild(svgEl('line', { class: 'viz-range-whisker', x1: x(plan.p10), x2: x(plan.p90), y1: mid, y2: mid, stroke: color }));
        row.appendChild(svgEl('rect', {
            class: 'viz-range-box', x: x(plan.p25), y: mid - 8, width: Math.max(1, x(plan.p75) - x(plan.p25)), height: 16, fill: color, stroke: color,
        }));
        row.appendChild(svgEl('line', { class: 'viz-range-median', x1: x(plan.p50), x2: x(plan.p50), y1: mid - 10, y2: mid + 10 }));
        row.appendChild(svgEl('circle', { class: 'viz-marker', cx: x(plan.mean), cy: mid, r: 4, stroke: color }));
        for (const [level, net] of Object.entries(levels[plan.id] ?? {})) {
            row.appendChild(svgEl('line', {
                class: 'viz-range-level', 'data-level': level, x1: x(net), x2: x(net), y1: mid + 11, y2: mid + 15,
            }));
        }
        const wins = svgEl('text', { class: 'viz-tick viz-range-wins', x: width - margin.right + 8, y: mid + 4 });
        wins.textContent = narrow ? `${Math.round(plan.wins * 100)}%` : `cheapest ${Math.round(plan.wins * 100)}%`;
        row.appendChild(wins);
        svg.appendChild(row);
    });
}

// ------------------------------------------------------------ multi-year outlay

function initOutlay(root) {
    const el = root.getElementById('healthOutlayChart');
    if (!el) return;

    const outlay = JSON.parse(el.dataset.outlay);
    const level = root.getElementById('healthOutlayLevel');
    const horizon = root.getElementById('healthOutlayYears');
    const table = root.querySelector('[data-outlay-table]');
    const legend = root.getElementById('healthOutlayLegend');

    const draw = () => {
        const view = outlayView(outlay, level?.value ?? 'medium', Number(horizon?.value ?? 20));
        // Cumulative, so "so far" — the table beside it says "Cost through".
        // The years along the bottom need no title.
        renderInsuranceChart(el, { years: view.years, legend, series: view.series, yTitle: 'Total cost so far' });
        if (table) fillOutlayTable(table, view);
    };

    level?.addEventListener('change', draw);
    horizon?.addEventListener('change', draw);
    draw();
}

/**
 * The slice of the projection one choice of level and horizon reads: a line per
 * plan of what it has cost by each year, and where each stands at the end.
 */
export function outlayView(outlay, level, years) {
    const span = outlay.years.slice(0, years);

    return {
        years: span,
        series: outlay.plans.map((plan, i) => ({
            label: plan.name,
            slot: slotFor(i),
            values: Object.fromEntries(span.map((year, k) => [year, plan.levels[level].cost[k]])),
        })),
        rows: outlay.plans.map((plan, i) => ({
            name: plan.name,
            slot: slotFor(i),
            hsa: plan.hsa,
            cost: plan.levels[level].cost[span.length - 1],
            balance: plan.levels[level].balance[span.length - 1],
        })),
    };
}

function fillOutlayTable(table, view) {
    const body = table.querySelector('tbody');
    body.replaceChildren();
    const last = view.years[view.years.length - 1];
    table.querySelector('[data-outlay-through]').textContent = `Cost through ${last}`;
    table.querySelector('[data-outlay-balance]').textContent = `HSA at the end of ${last}`;

    const cheapest = Math.min(...view.rows.map((row) => row.cost));
    for (const row of view.rows) {
        const tr = document.createElement('tr');
        const name = document.createElement('th');
        name.scope = 'row';
        name.className = 'fw-normal';
        const key = document.createElement('span');
        key.className = 'viz-legend-key me-2';
        key.style.background = `var(--viz-s${row.slot})`;
        name.append(key, document.createTextNode(row.name));
        const cost = document.createElement('td');
        cost.className = 'text-end text-nowrap';
        cost.textContent = fullMoney.format(row.cost);
        if (Math.abs(row.cost - cheapest) < 0.005) cost.classList.add('fw-semibold', 'text-success-emphasis');
        const balance = document.createElement('td');
        balance.className = 'text-end text-nowrap';
        balance.textContent = row.hsa ? fullMoney.format(row.balance) : '—';
        if (!row.hsa) balance.classList.add('text-muted');
        tr.append(name, cost, balance);
        body.appendChild(tr);
    }
}

// --------------------------------------------------------------- per person

function initPeople(root) {
    const el = root.getElementById('healthPeopleChart');
    if (!el) return;

    const level = root.getElementById('healthPeopleLevel');
    el.__healthPeople = JSON.parse(el.dataset.people);
    const draw = () => drawPeople(root, el, level?.value ?? 'medium');
    el.__healthPeopleDraw = draw;
    level?.addEventListener('change', draw);
    draw();
}

/**
 * Take a recomputed comparison (a saved count's answer) and redraw the bars
 * from it. Called by health-care.js beside the strip's own repaint.
 */
export function repaintPeople(root, results) {
    const el = root.getElementById('healthPeopleChart');
    if (!el || !el.__healthPeopleDraw || !results) return;
    el.__healthPeople = { ...el.__healthPeople, plans: results.plans };
    el.__healthPeopleDraw();
}

function drawPeople(root, el, level) {
    renderStackedYears(el, peopleSpec(el.__healthPeople, level, root.getElementById('healthPeopleLegend')));
}

/**
 * One bar per plan, one segment per person: renderStackedYears' rows are
 * plans here rather than years, labelled by name.
 */
export function peopleSpec(data, level, legend) {
    return {
        years: data.plans.map((plan) => plan.id),
        yearLabels: Object.fromEntries(data.plans.map((plan) => [plan.id, plan.name])),
        groups: data.members.map((member, i) => ({
            name: member.name,
            slot: slotFor(i),
            values: Object.fromEntries(data.plans.map((plan) => [plan.id, Number(plan.people[level]?.[member.id] ?? 0)])),
        })),
        format: (value) => fullMoney.format(value),
        label: 'Your share of care',
        ariaLabel: `Your share of care at the ${LEVEL_LABELS[level] ?? level} level, by plan, stacked by person`,
        legend,
    };
}
