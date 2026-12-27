// The offer analyzer's payment axis: total cost against monthly payment, one
// line per course, with the funding bands painted behind it and a slider that
// picks a point.
//
// Hand-rolled SVG on viz.js's primitives, the insurance-chart / report-charts
// model — every color is a CSS custom property, so a theme flip restyles a
// live chart with no re-render, and the drawn height must stay in step with
// .payment-curve's min-height in app.scss (the reservation pattern).
//
// Nothing here computes money. Every figure printed comes from a point the
// server actually simulated; the slider's job is to choose an index, never to
// interpolate between two of them.
//
// There is deliberately no transition or animation anywhere in this module, so
// prefers-reduced-motion has nothing to honour. If a crosshair ease is ever
// added, it needs that query — this note is the reminder.

import {
    labelBaseline, labelHeadroom, labelRows, measureLabels, niceScale, placeLabels, svgEl,
} from './viz';

const NARROW = 560;

// Payments are read to the cent (a loan's contractual payment is $198.39), but
// a whole-dollar payment should not be dressed up as $540.00 in running text —
// so cents appear only when there are cents. Costs always carry them, because
// the same figures are printed by <x-money> in the table beside this.
const wholeMoney = new Intl.NumberFormat('en-US', {
    style: 'currency', currency: 'USD', maximumFractionDigits: 0,
});
const centsMoney = new Intl.NumberFormat('en-US', {
    style: 'currency', currency: 'USD', minimumFractionDigits: 2, maximumFractionDigits: 2,
});
const paymentMoney = { format: (v) => (Number.isInteger(v) ? wholeMoney : centsMoney).format(v) };
const costMoney = centsMoney;
const axisMoney = new Intl.NumberFormat('en-US', {
    style: 'currency', currency: 'USD', maximumFractionDigits: 0, notation: 'compact',
});

// The live region lags the handle on purpose: a polite region re-read on every
// arrow-key repeat is unusable, and 400ms is long enough that a drag announces
// once, when it stops.
const ANNOUNCE_DELAY = 400;

function geometry(width) {
    return width < NARROW
        ? { height: 210, margin: { top: 14, right: 16, bottom: 54, left: 66 }, markerLabels: false }
        : { height: 300, margin: { top: 26, right: 24, bottom: 60, left: 84 }, markerLabels: true };
}

export function initPaymentCurve(curve) {
    const el = document.getElementById('paymentCurve');
    if (!el || !curve || !Array.isArray(curve.points) || curve.points.length === 0) return;

    const slider = document.getElementById('paymentSlider');
    const readout = document.getElementById('paymentReadout');
    const legend = document.getElementById('paymentCurveLegend');
    const bands = document.getElementById('paymentCurveBands');
    const hidden = document.querySelector('[data-curve-payment]');

    const state = { index: curve.selected ?? 0 };

    buildLegend(legend, curve);
    buildBands(bands, curve);

    mount(el, curve, state);

    if (!slider) return;

    // Value-based rather than index-based, so the handle lines up with a chart
    // whose x axis is linear in dollars — the grid is not evenly spaced, since
    // the payments whose figures get printed are inserted as exact samples.
    // Snapping on input is what keeps every displayed figure a real simulation.
    slider.min = curve.floor;
    slider.max = curve.top;
    slider.step = 1;
    slider.value = curve.points[state.index];

    let announceTimer = null;

    const apply = (index) => {
        state.index = Math.max(0, Math.min(curve.points.length - 1, index));
        const payment = curve.points[state.index];

        slider.value = payment;
        slider.setAttribute('aria-valuetext', `${paymentMoney.format(payment)} a month`);
        if (hidden) hidden.value = payment;

        draw(el, curve, state);
        updateSliderValue(payment);
        updateChosenColumn(curve, state.index);
        updateImpact(curve, state.index);
        updateCommitLabel(curve, state.index);
        updateOverBudget(curve, state.index);

        clearTimeout(announceTimer);
        announceTimer = setTimeout(() => updateReadout(readout, curve, state.index), ANNOUNCE_DELAY);
    };

    slider.addEventListener('input', () => apply(nearestIndex(curve.points, Number(slider.value))));

    // Arrows move by one *sample*, not by one dollar. Without this, a keyboard
    // user pressing Right repeatedly would see nothing happen until the value
    // crossed the midpoint between two sampled points.
    slider.addEventListener('keydown', (event) => {
        const step = {
            ArrowLeft: -1, ArrowDown: -1, ArrowRight: 1, ArrowUp: 1,
            PageDown: -5, PageUp: 5,
        }[event.key];

        if (step === undefined && event.key !== 'Home' && event.key !== 'End') return;

        event.preventDefault();
        if (event.key === 'Home') apply(0);
        else if (event.key === 'End') apply(curve.points.length - 1);
        else apply(state.index + step);
    });

    apply(state.index);
    updateReadout(readout, curve, state.index);
}

function nearestIndex(points, value) {
    let best = 0;
    for (let i = 1; i < points.length; i += 1) {
        if (Math.abs(points[i] - value) < Math.abs(points[best] - value)) best = i;
    }
    return best;
}

// The __vizSpec + ResizeObserver idiom: keep the spec on the element and
// redraw only when its width actually changes.
function mount(el, curve, state) {
    el.__vizCurve = curve;
    el.__vizState = state;
    if (!el.__vizObserver) {
        el.__vizObserver = new ResizeObserver(() => {
            if (el.clientWidth !== el.__vizWidth) draw(el, el.__vizCurve, el.__vizState);
        });
        el.__vizObserver.observe(el);
    }
    draw(el, curve, state);
}

function draw(el, curve, state) {
    el.__vizCurve = curve;
    el.__vizState = state;
    el.__vizWidth = el.clientWidth;
    el.replaceChildren();

    // A floor against a zero-width measurement (a hidden container), not a
    // design minimum — .payment-curve svg is capped at max-width: 100%.
    const width = Math.max(el.clientWidth || 640, 280);
    const { height, margin: base, markerLabels } = geometry(width);
    const margin = { ...base };
    const plotW = width - margin.left - margin.right;

    const span = Math.max(0.01, curve.top - curve.floor);
    const x = (payment) => margin.left + ((payment - curve.floor) / span) * plotW;

    // The marker labels' rows come off the top of the plot (see placeLabels in
    // viz.js), so they are laid out before anything vertical is decided. The
    // left bound stops a label short of the y axis's top tick label.
    const markers = curve.markers ?? [];
    const widths = markerLabels ? measureLabels(el, 'viz-marker-label', markers.map((m) => m.label)) : [];
    const placed = markerLabels
        ? placeLabels(markers.map((m, i) => ({ x: x(m.payment), width: widths[i] })), margin.left - 4, width - 2)
        : [];
    margin.top = Math.max(margin.top, labelHeadroom(labelRows(placed)));
    const plotH = height - margin.top - margin.bottom;

    const costs = curve.series.flatMap((s) => s.values.filter(Boolean).map((v) => v.total_cost));
    const { top: yMax, ticks } = niceScale(Math.max(100, ...costs));

    const y = (cost) => margin.top + plotH - (cost / yMax) * plotH;

    const svg = svgEl('svg', {
        width, height, role: 'img',
        'aria-label': describe(curve, state.index),
    });

    // 1. Funding bands. Absent entirely when the capacity is blind — a band
    //    drawn from the minimums alone would claim the budget covers exactly
    //    the minimums, which is not what having no budget means.
    for (const zone of curve.zones ?? []) {
        svg.appendChild(svgEl('rect', {
            class: 'viz-band', 'data-tier': zone.tier,
            x: x(zone.from), y: margin.top,
            width: Math.max(0, x(zone.to) - x(zone.from)), height: plotH,
        }));
    }

    // 2. The region where no course can be plotted at all.
    const dead = deadZoneEnd(curve);
    if (dead !== null) {
        svg.appendChild(hatchDefs(svg));
        svg.appendChild(svgEl('rect', {
            class: 'viz-nopay', x: margin.left, y: margin.top,
            width: Math.max(0, x(dead) - margin.left), height: plotH,
        }));
    }

    // 3. Gridlines and axes.
    for (const tick of ticks) {
        svg.appendChild(svgEl('line', {
            class: 'viz-grid', x1: margin.left, x2: margin.left + plotW, y1: y(tick), y2: y(tick),
        }));
        const label = svgEl('text', {
            class: 'viz-tick', x: margin.left - 8, y: y(tick) + 4, 'text-anchor': 'end',
        });
        label.textContent = axisMoney.format(tick);
        svg.appendChild(label);
    }

    svg.appendChild(svgEl('line', {
        class: 'viz-axis', x1: margin.left, x2: margin.left + plotW,
        y1: margin.top + plotH, y2: margin.top + plotH,
    }));

    // Exact dollar labels ("$1,175", not "$1K") run wider than the compact
    // labels they replaced, so a narrow chart gets fewer of them.
    for (const payment of paymentAxisTicks(curve.floor, curve.top, width < NARROW ? 4 : 6)) {
        svg.appendChild(svgEl('line', {
            class: 'viz-grid', x1: x(payment), x2: x(payment), y1: margin.top, y2: margin.top + plotH,
        }));
        const label = svgEl('text', {
            class: 'viz-tick', x: x(payment), y: margin.top + plotH + 18, 'text-anchor': 'middle',
        });
        label.textContent = paymentMoney.format(payment);
        svg.appendChild(label);
    }

    // Axis titles, below/left of the tick labels. What is plotted is
    // total_cost, not total_interest — on the Overview's plan-free current
    // course the two are identical (its own comment above says why), but a
    // plan series can carry a transfer fee, so "Total cost" is the honest
    // label for a component this reused.
    const xTitle = svgEl('text', {
        class: 'viz-axis-title', x: margin.left + plotW / 2, y: height - 6, 'text-anchor': 'middle',
    });
    xTitle.textContent = 'Monthly payment';
    svg.appendChild(xTitle);

    const yTitle = svgEl('text', {
        class: 'viz-axis-title', x: -(margin.top + plotH / 2), y: 14, 'text-anchor': 'middle',
        transform: 'rotate(-90)',
    });
    yTitle.textContent = 'Total cost';
    svg.appendChild(yTitle);

    // 4. Markers. Their labels are laid into rows so close ones do not
    //    overprint (placeLabels, above); below NARROW they are dropped and the
    //    band strip under the chart carries the same information as text. A
    //    marker carrying a slot — a plan's own intended payment — is tinted to
    //    that plan's own line color, so it reads as "this plan's payment" against its legend
    //    swatch rather than a third, unrelated dashed rule. `.viz-marker` and
    //    `.viz-marker-label` both set stroke/fill themselves, which as class
    //    rules outrank a same-named presentation attribute — unlike
    //    `.viz-line`/`.viz-dot` below, which deliberately leave stroke/fill to
    //    the element — so the override has to go through `style`, the one
    //    thing that outranks a class selector.
    markers.forEach((marker, i) => {
        const tint = marker.slot ? { style: `stroke: var(--viz-s${marker.slot})` } : {};

        svg.appendChild(svgEl('line', {
            class: 'viz-marker', 'data-marker': marker.key,
            x1: x(marker.payment), x2: x(marker.payment), y1: margin.top, y2: margin.top + plotH,
            ...tint,
        }));

        if (!markerLabels) return;

        const label = svgEl('text', {
            class: 'viz-marker-label',
            'data-marker': marker.key,
            x: placed[i].start.toFixed(1), y: labelBaseline(margin.top, placed[i].row),
            'text-anchor': 'start',
            ...(marker.slot ? { style: `fill: var(--viz-s${marker.slot})` } : {}),
        });
        label.textContent = marker.label;
        svg.appendChild(label);
    });

    // 5. One line per course, broken wherever there is no value — a fresh M
    //    after every gap, never an L bridging one.
    curve.series.forEach((series, i) => {
        const color = `var(--viz-s${series.slot ?? i + 1})`;
        let d = '';
        let pen = false;

        series.values.forEach((value, j) => {
            if (!value) { pen = false; return; }
            d += `${pen ? 'L' : 'M'}${x(curve.points[j]).toFixed(1)} ${y(value.total_cost).toFixed(1)}`;
            pen = true;
        });

        if (d) svg.appendChild(svgEl('path', { class: 'viz-line', d, stroke: color }));
    });

    // 6. The selected point.
    const px = x(curve.points[state.index]);
    svg.appendChild(svgEl('line', {
        class: 'viz-crosshair', x1: px, x2: px, y1: margin.top, y2: margin.top + plotH,
    }));

    curve.series.forEach((series, i) => {
        const value = series.values[state.index];
        if (!value) return;
        svg.appendChild(svgEl('circle', {
            class: 'viz-dot', cx: px, cy: y(value.total_cost), r: 4,
            fill: `var(--viz-s${series.slot ?? i + 1})`,
        }));
    });

    el.appendChild(svg);
}

// Where the leading run in which *every* course is unplottable ends. Only that
// region is hatched: a course being unavailable while another is fine is the
// line's own start, not a fact about the region.
function deadZoneEnd(curve) {
    let end = null;
    for (let i = 0; i < curve.points.length; i += 1) {
        if (curve.series.some((s) => s.values[i])) break;
        end = curve.points[i];
    }
    return end;
}

function hatchDefs(svg) {
    const defs = svgEl('defs');
    const pattern = svgEl('pattern', {
        id: 'paymentCurveHatch', width: 6, height: 6, patternUnits: 'userSpaceOnUse',
        patternTransform: 'rotate(45)',
    });
    pattern.appendChild(svgEl('line', { class: 'viz-nopay-line', x1: 0, y1: 0, x2: 0, y2: 6 }));
    defs.appendChild(pattern);
    svg.appendChild(defs);
    return defs;
}

// Round-dollar x-axis ticks, evenly spaced across [floor, top] — independent
// of which payments were actually sampled, the same way the y axis's
// niceScale ticks are round numbers unrelated to any one sampled cost.
//
// This used to pick label text from curve.points by index and print it
// through the compact formatter (axisMoney), which rounds to the nearest
// whole "K" — so a tick labeled "$4K" could sit at the exact pixel position
// for $3,900, and one labeled "$6K" at $5,500. A labeled tick has to be the
// number it says it is, or a reader comparing the slider's own readout
// against a nearby label is comparing two different numbers. paymentMoney
// (exact, no compact) is what draw() prints for these now — payment amounts
// run to a few thousand dollars at most, so spelling them out costs no width.
const AXIS_STEPS = [1, 2, 5, 10, 25, 50, 100, 250, 500, 1000, 2500, 5000, 10000, 25000, 50000, 100000];

function paymentAxisTicks(floor, top, wanted = 6) {
    const span = Math.max(0.01, top - floor);
    const step = AXIS_STEPS.find((candidate) => Math.ceil(span / candidate) <= wanted) ?? AXIS_STEPS[AXIS_STEPS.length - 1];

    const ticks = [];
    for (let value = Math.ceil(floor / step) * step; value <= top + 0.005; value += step) {
        if (value >= floor - 0.005) ticks.push(value);
    }
    return ticks;
}

function buildLegend(el, curve) {
    if (!el) return;
    el.replaceChildren();

    curve.series.forEach((series, i) => {
        const item = document.createElement('span');
        item.className = 'viz-legend-item';

        const key = document.createElement('span');
        key.className = 'viz-legend-key';
        key.style.background = `var(--viz-s${series.slot ?? i + 1})`;
        item.appendChild(key);

        const label = document.createElement('span');
        label.textContent = series.available_from > curve.floor + 0.005
            ? `${series.label} — from ${paymentMoney.format(series.available_from)}/mo`
            : series.label;
        item.appendChild(label);

        el.appendChild(item);
    });
}

// The band strip is the text half of the bands, and the only half below NARROW
// where marker labels are dropped. Built from the same zones the rects are, so
// the two cannot disagree.
function buildBands(el, curve) {
    if (!el) return;
    el.replaceChildren();

    for (const zone of curve.zones ?? []) {
        const item = document.createElement('span');
        item.className = 'payment-band-item';

        const key = document.createElement('span');
        key.className = 'payment-band-key';
        key.dataset.tier = zone.tier;
        item.appendChild(key);

        const label = document.createElement('span');
        label.textContent = `${zone.label} — ${paymentMoney.format(zone.from)} to ${paymentMoney.format(zone.to)}`;
        item.appendChild(label);

        el.appendChild(item);
    }
}

// The figure beside the slider's own label, where the partial renders one — a
// no-op selector on the Overview, whose impact row names the payment instead.
// Updated inside apply() rather than with the readout, because the whole point
// of it is to be the one payment on screen that never lags the handle.
function updateSliderValue(payment) {
    document.querySelectorAll('[data-curve-value]').forEach((el) => {
        el.textContent = paymentMoney.format(payment);
    });
}

function updateChosenColumn(curve, index) {
    const payment = curve.points[index];

    document.querySelectorAll('[data-curve-head]').forEach((head) => {
        head.textContent = `${paymentMoney.format(payment)}/mo`;
        head.closest('[hidden]')?.removeAttribute('hidden');
    });

    document.querySelectorAll('[data-curve-cell]').forEach((cell) => {
        cell.hidden = false;
        const series = curve.series.find((s) => s.key === cell.dataset.curveCell);
        const value = series?.values[index];

        if (!series) return;

        if (!value) {
            cell.textContent = payment < series.available_from - 0.005
                ? 'Not available at this payment'
                : 'Never paid off';
            cell.className = 'text-end text-danger';
            return;
        }

        cell.className = 'text-end';
        cell.replaceChildren(
            node('div', 'fs-5 fw-bold', costMoney.format(value.total_cost)),
            node('div', 'small text-muted', `${value.debt_free_date} · ${value.months} months`),
        );
    });
}

// What this point buys, against what today's payment buys.
//
// The chart shows a shape and the readout described the *funding*; neither said
// what the reader actually came for, which is a date and a number of dollars.
// Every figure here is read off two sampled points — the one under the handle
// and the one at `current_index` — so a difference is always between two
// simulations the server ran, never a curve read between them.
//
// It describes series[0]. With plan lines drawn on the same axis there is no
// selected series, and the question the card asks is still what paying this on
// the *current course* would do.
function updateImpact(curve, index) {
    const root = document.querySelector('[data-curve-impact]');
    if (!root) return;

    const series = curve.series[0];
    const baseIndex = curve.current_index ?? 0;
    const now = series?.values[baseIndex] ?? null;
    const at = series?.values[index] ?? null;
    const payment = curve.points[index];
    const basePayment = curve.points[baseIndex];

    setImpact(root, 'payment', paymentMoney.format(payment));

    const extra = gap(payment, basePayment);
    setImpactDelta(
        root,
        'payment',
        extra === 0
            ? 'what you pay now'
            : `${paymentMoney.format(Math.abs(extra))}/mo ${extra > 0 ? 'more' : 'less'} than now`,
        // The input, not an outcome: paying more is not a win to be colored
        // green, which is the whole reason the funding bands exist.
        'text-muted',
    );

    if (!at) {
        const reason = payment < (series?.available_from ?? 0) - 0.005
            ? 'Not available at this payment'
            : 'Never paid off';

        ['date', 'interest'].forEach((key) => {
            setImpact(root, key, '—');
            setImpactDelta(root, key, reason, 'text-danger');
        });
        return;
    }

    setImpact(root, 'date', at.debt_free_date);
    setImpact(root, 'interest', costMoney.format(at.total_interest));

    if (!now) {
        ['date', 'interest'].forEach((key) => setImpactDelta(
            root, key, 'nothing to compare — these debts never clear at what you pay now', 'text-muted',
        ));
        return;
    }

    const sooner = now.months - at.months;
    setImpactDelta(
        root,
        'date',
        sooner === 0 ? 'same as today' : `${duration(Math.abs(sooner))} ${sooner > 0 ? 'sooner' : 'later'}`,
        tone(sooner),
    );

    const interestSaved = gap(now.total_interest, at.total_interest);
    setImpactDelta(root, 'interest', savedWord(interestSaved), tone(interestSaved));
}

/** Money read to the cent compares to the cent; anything under is no change. */
function gap(a, b) {
    return Math.abs(a - b) < 0.005 ? 0 : a - b;
}

function tone(saved) {
    if (saved > 0) return 'text-success';
    return saved < 0 ? 'text-danger' : 'text-muted';
}

function savedWord(saved) {
    return saved === 0
        ? 'same as today'
        : `${costMoney.format(Math.abs(saved))} ${saved > 0 ? 'less' : 'more'}`;
}

function duration(months) {
    const years = Math.floor(months / 12);
    const rest = months % 12;
    if (years && rest) return `${years}y ${rest}m`;
    return years ? `${years}y` : `${rest}m`;
}

function setImpact(root, key, text) {
    const el = root.querySelector(`[data-impact="${key}"]`);
    if (el) el.textContent = text;
}

function setImpactDelta(root, key, text, className) {
    const el = root.querySelector(`[data-impact-delta="${key}"]`);
    if (!el) return;
    el.textContent = text;
    el.className = `small ${className}`;
}

// The commit button names the amount it would save, so pressing it is never a
// guess about which number the page is currently on. On the amount already
// stored there is nothing to save, so it says that instead and cannot be
// pressed. Empty means nothing is stored, which is not zero.
function updateCommitLabel(curve, index) {
    const payment = curve.points[index];

    document.querySelectorAll('[data-curve-commit]').forEach((button) => {
        const committed = button.dataset.curveCommitted ?? '';
        const already = committed !== '' && Math.abs(payment - Number(committed)) < 0.005;

        button.disabled = already;
        button.textContent = already
            ? `${paymentMoney.format(payment)} is your monthly amount`
            : `Set ${paymentMoney.format(payment)} as my monthly amount`;
    });
}

// The save form's advisory. Advisory only — it never blocks the save, the
// footing this whole feature stands on — but it talks about the payment the
// slider is on, so it has to move with it.
function updateOverBudget(curve, index) {
    const note = document.querySelector('[data-curve-overbudget]');
    if (!note) return;

    const payment = curve.points[index];
    const over = payment - (curve.capacity?.funded_ceiling ?? 0);

    note.hidden = curve.capacity?.blind || over <= 0.005;
    if (note.hidden) return;

    note.querySelector('[data-curve-overbudget-payment]').textContent = paymentMoney.format(payment);
    note.querySelector('[data-curve-overbudget-amount]').textContent = paymentMoney.format(over);
}

function node(tag, className, text) {
    const el = document.createElement(tag);
    el.className = className;
    el.textContent = text;
    return el;
}

// The debt-budget tier's own figure. It was the one tier that named no amount
// whatsoever — "This is inside what you already budget for debt" and nothing
// else — which made the cheapest payment level the least informative one.
function budgetTierSentence(left) {
    return left > 0.005
        ? `This is inside what you already budget for debt, with ${paymentMoney.format(left)}/mo of `
            + 'that budget still unspent.'
        : 'This is exactly what you budget for debt.';
}

// How much unallocated income is left before the payment starts drawing on a
// balance. The chart draws this as a band edge and the prose never said it in
// dollars.
//
// Which pool comes *next* depends on whether there is a savings figure at all:
// with no goals, tierAt() returns Unfunded rather than Savings above the funded
// ceiling, so promising savings next would name a pool that does not exist.
function unallocatedHeadroom(capacity, payment) {
    const left = (capacity.funded_ceiling ?? 0) - payment;
    const [before, beyond] = capacity.savings == null
        ? ['goes beyond what your budget can fund', 'goes beyond what your budget can fund']
        : ['starts coming out of savings', 'comes out of savings'];

    return left > 0.005
        ? `There is ${paymentMoney.format(left)}/mo of that left before this ${before}.`
        : `That is the last of it — anything more ${beyond}.`;
}

// What *pays for* this payment. Kept as one sentence per fact, because it is
// read aloud as well as looked at.
//
// It deliberately never names the payment itself. The impact row above is the
// live readout of that figure and updates on every slider move, while this
// paragraph is debounced by ANNOUNCE_DELAY so a drag announces once — so a
// payment printed here was guaranteed to disagree with the one a line above it
// for as long as the handle was moving. The slider carries the amount for
// screen readers through its own aria-valuetext, which is not debounced.
//
// With nothing for the sentence to say (a blind capacity), the paragraph is
// hidden rather than left as an empty live region: the funding-gap alert at the
// top of the partial is already saying why there are no bands.
function updateReadout(el, curve, index) {
    if (!el) return;

    const payment = curve.points[index];
    const capacity = curve.capacity ?? {};
    const tier = curve.tiers?.[index];
    const draw = curve.draw?.[index] ?? 0;

    if (capacity.blind) {
        el.textContent = '';
        el.hidden = true;
        return;
    }

    el.hidden = false;
    const parts = [];

    // Whether there is any debt-budget headroom to name. Null is "nothing is
    // linked, or the linked categories carry no budget"; zero is "linked and
    // budgeted, with nothing left over" — and in both the budget ceiling is
    // just `committed`, so the only payment in the debt_budget tier is the
    // floor itself. Saying "inside what you already budget for debt" there
    // claims a budget that either is not there or is already spent.
    const hasHeadroom = capacity.debt_budget > 0;

    // One headroom per tier, and it is always the headroom of the pool the
    // payment is *currently in*. Naming every pool at every level piles three
    // clauses onto a sentence that is read aloud; naming none is what left the
    // debt_budget tier as the only one carrying no figure at all.
    if (tier === 'debt_budget') {
        const left = (capacity.budget_ceiling ?? 0) - payment;
        parts.push(hasHeadroom ? budgetTierSentence(left) : 'This is what your debts already cost you.');
    } else if (tier === 'unallocated') {
        const over = paymentMoney.format(payment - (capacity.budget_ceiling ?? 0));
        parts.push(
            hasHeadroom
                ? `This is ${over}/mo more than you budget for debt, out of income you have not `
                    + 'budgeted anywhere.'
                : `This is ${over}/mo more than your debts already cost, out of income you have not `
                    + 'budgeted anywhere.',
        );
        parts.push(unallocatedHeadroom(capacity, payment));
    } else {
        // Both savings tiers and unfunded land here, and they are different
        // statements: two say a balance covers the draw for as long as the draw
        // lasts, the third says it does not. Saying "this draws $X/mo from
        // savings" for all of them is what let the sentence contradict the band
        // it is printed under.
        const months = Math.max(
            ...curve.series.map((s) => s.values[index]?.months ?? 0),
        );
        const runway = capacity.savings != null && draw > 0
            ? Math.floor(capacity.savings / draw)
            : null;
        // How long the draw lasts before it starts costing a goal. Mirrors
        // PaymentCapacity::goalFreeMonths(); 0 is a real answer and means the
        // very first month is already goal money, which is the case most worth
        // saying out loud.
        const goalFree = capacity.savings_past_target != null && draw > 0
            ? Math.floor(capacity.savings_past_target / draw)
            : null;
        const fromSavings = tier === 'savings_past_target' || tier === 'savings_in_goals';

        parts.push(
            fromSavings
                ? `This draws ${paymentMoney.format(draw)}/mo from savings.`
                : `This is ${paymentMoney.format(draw)}/mo beyond what your budget can fund.`,
        );

        if (runway === null) {
            parts.push('There are no savings goals here to draw on.');
        } else if (months <= 0) {
            parts.push(
                `${costMoney.format(capacity.savings)} covers that for ${runway} months, and `
                + `${curve.copy?.never_clears ?? 'the balance never clears'}, so the draw never stops.`,
            );
        } else if (fromSavings) {
            parts.push(
                `${costMoney.format(capacity.savings)} covers that for ${runway} months, and `
                + `${curve.copy?.clears ?? 'the balance clears'} in ${months}.`,
            );
        } else {
            // The reason the savings band stopped: savings runs out first.
            parts.push(
                `${costMoney.format(capacity.savings)} covers that for ${runway} months, but `
                + `${curve.copy?.clears ?? 'the balance clears'} in ${months} — so savings runs out first.`,
            );
        }

        // Which half of the balance it is. Only worth a clause where a draw is
        // actually happening and some of the savings is genuinely spare — with
        // nothing past a target the tier is already in-goals and the sentence
        // above has said everything there is to say.
        if (fromSavings && goalFree !== null && capacity.savings_past_target > 0) {
            parts.push(
                tier === 'savings_past_target'
                    ? 'All of that is money past your goal targets, so no goal is short because of it.'
                    : `${costMoney.format(capacity.savings_past_target)} of your savings is past its `
                        + `target, which covers ${goalFree} of those months — after that it is money `
                        + 'a goal is still counting on.',
            );
        }
    }

    el.textContent = parts.join(' ');
}

function describe(curve, index) {
    const payment = curve.points[index];
    const bits = curve.series.map((s) => {
        const value = s.values[index];
        return value
            ? `${s.label}, ${costMoney.format(value.total_cost)} over ${value.months} months`
            : `${s.label}, not available`;
    });

    return `Total cost against monthly payment. At ${paymentMoney.format(payment)} a month: ${bits.join('; ')}.`;
}
