// The retirement balance axis: account balance against time, one line per
// course, with two sliders — how much goes in each month, and how much comes
// out each year.
//
// Hand-rolled SVG on viz.js's primitives, the payment-curve / insurance-chart
// model. Every color is a CSS custom property, so a theme flip restyles a live
// chart with no re-render, and the drawn height stays in step with
// .retirement-chart's min-height in app.scss (the reservation pattern).
//
// THE ONE THING TO UNDERSTAND BEFORE EDITING THIS FILE
//
// compose() below is the *second* evaluation of an identity the server owns.
// A balance path is exactly affine in both sliders at once:
//
//     balance(t) = a[t] + contribution * b[t] - annualSpend * d[t]
//
// so RetirementProjector::basis() ships three coefficient series per course and
// this module evaluates that line on every drag. Nothing is interpolated and
// nothing round-trips — the figure drawn here is the figure the server would
// have produced, which is why two sliders are affordable at all.
//
// The cost is that the expression lives in two places. RetirementDrawdownTest
// pins the PHP half against a month-by-month walk at sixteen slider positions
// across every year of the horizon; RetirementAxis::compose() is the PHP twin of
// the function below and the two must move together. If the server ever grows a
// rule this line cannot express — an IRS contribution cap is the obvious one —
// that test fails and this module must stop composing and start asking.
//
// One rule it does express is the employer match, which is min(rate × C, cap)
// and so affine only between the contributions where a match reaches its cap.
// A series with more than one such piece carries `pieces`, each with the
// contribution it starts `from`; pieceAt() picks the one a contribution sits
// in, the twin of RetirementBasis::at(), and requiredContribution() solves the
// minimum across them, the twin of RetirementBasis::requiredContribution().
//
// The clamp at zero is deliberately *not* in the coefficients, because
// max(0, x) is not affine and folding it in would break the identity. It lives
// here, in one line, alongside the depletion crossing it implies.
//
// There is deliberately no transition or animation in this module, so
// prefers-reduced-motion has nothing to honour. If a redraw ease is ever added,
// it needs that query — this note is the reminder.
//
// THE TWO MARKERS THAT MOVE
//
// Every other tick on both scales is a standing figure the server placed. Two
// are not: "Makes the money last" appears on each axis, and each is a fact about
// the *opposing* handle. Substituting `ending` into RetirementOutlook::from():
//
//     requiredContribution    = max(0, (W*d[last] - a[last]) / b[last])
//     sustainableSpendMonthly = max(0, (a[last] + C*b[last]) / d[last]) / 12
//
// C cancels out of the first and W out of the second, exactly — so neither tick
// is invalidated by the handle beside it, and both are invalidated by the other
// one. They are recomputed here rather than hidden, which is only affordable
// because they are closed forms over coefficients the payload already carries.
//
// This is a third evaluator of arithmetic RetirementOutlook owns, on the same
// terms as compose() below: unit tests pin the two cancellations, which is the
// property that licenses the copy at all.
//
// THE EVENT CONTRACT
//
// This module owns the two sliders; retirement-model.js owns the form under
// them, the worksheet stages onto it, and retirement-simulation.js owns the Run
// button. None reaches into another — they meet at four CustomEvents on
// `document`, the delegation style the rest of the front end already uses:
//
//   retirement:change      out, at the end of every apply()  {contribution, spend}
//   retirement:set-spend   in, from the guided worksheet     {value}
//   retirement:reset       in, from the form's Reset button
//   retirement:simulation  in, from the Run button  {course, p10, p50, p90} | null
//
// The fourth is the odd one and says something about the other three: it
// carries *values* rather than a figure to compose, because a Monte Carlo fan
// is the one thing on this chart the browser cannot work out for itself. See
// the model-commit and Monte Carlo rules in docs/retirement-rules.md.

import {
    compactMoney, labelBaseline, measureLabels, niceScale, packTicks, placeLabels, svgEl,
} from './viz';

const NARROW = 560;

const wholeMoney = new Intl.NumberFormat('en-US', {
    style: 'currency', currency: 'USD', maximumFractionDigits: 0,
});
// Axis and marker labels use viz.js's shared compactMoney, which keeps one
// fraction digit. A local copy at zero digits labeled a $1.5M target line
// "Target $2M" — a standing figure the chart names has to be the figure the
// user typed.

// The live region lags the handles on purpose: a polite region re-read on every
// arrow-key repeat is unusable, and 400ms is long enough that a drag announces
// once, when it stops.
const ANNOUNCE_DELAY = 400;

// Both heights are 14px taller than the plot itself needs, and both margins'
// `bottom` is 14px deeper than a single tick line — that's the "Age: xx" row
// under each year, and both numbers moved together so plotH (the actual chart
// area) stays what it was. $retirement-chart-height/-sm in app.scss reserve
// these same totals, since the vertical spend slider is sized to match.
//
// Below NARROW there is no room to name a line where it is drawn, so
// `markerLabels` goes off and buildKey() names every one of them under the
// chart instead. The two are one switch: a mark is never left unnamed.
function geometry(width) {
    return width < NARROW
        ? { height: 234, margin: { top: 18, right: 14, bottom: 54, left: 52 }, markerLabels: false }
        : { height: 344, margin: { top: 30, right: 22, bottom: 60, left: 70 }, markerLabels: true };
}

/**
 * The series with its a/b pair swapped for the match piece a contribution sits
 * in. Mirrors RetirementBasis::at(); a series with one piece is itself.
 */
export function pieceAt(series, contribution) {
    if (!series.pieces || series.pieces.length === 0) return series;

    let chosen = series.pieces[0];
    for (const piece of series.pieces) {
        if (contribution >= piece.from) chosen = piece;
    }

    return {
        ...series,
        a: chosen.a,
        b: chosen.b,
        a_at_retirement: chosen.a_at_retirement,
        b_at_retirement: chosen.b_at_retirement,
    };
}

/**
 * The contribution that lands the ending balance on zero, solved piece by
 * piece. Mirrors RetirementBasis::requiredContribution(): the ending balance
 * only rises with the contribution and is continuous across the pieces, so
 * the first piece whose own root falls before the next one starts holds it.
 */
export function requiredContribution(series, annualSpend) {
    const pieces = series.pieces && series.pieces.length > 0
        ? series.pieces
        : [{ from: 0, a: series.a, b: series.b }];
    const last = series.a.length - 1;
    const need = annualSpend * series.d[last];

    if (!(pieces[0].b[last] > 0)) return null;

    for (let p = 0; p < pieces.length; p += 1) {
        const b = pieces[p].b[last];
        if (b > 0) {
            const root = (need - pieces[p].a[last]) / b;
            const next = p + 1 < pieces.length ? pieces[p + 1].from : Infinity;
            if (root < next) return Math.max(pieces[p].from, root);
        }
    }

    return null;
}

/**
 * The browser half of the affine identity. Mirrors RetirementAxis::compose(),
 * including `atRetirement`: the pot at the exact retirement month, from the
 * pair basis() picked up where the walk arrived. A figure that names the pot at
 * retirement reads that, never `balances` at the rounded offset — that is the
 * nearest January, before the merge that counts pre-tax money after tax, so it
 * once quoted a gross figure beside the Outlook's net one.
 */
function compose(whole, contribution, annualSpend) {
    const series = pieceAt(whole, contribution);
    const balances = [];
    let depleted = null;
    let funded = false;

    for (let k = 0; k < series.a.length; k += 1) {
        const value = series.a[k] + contribution * series.b[k] - annualSpend * series.d[k];

        // A pot that has never held anything has not "run out", it has not
        // started, so zero counts only after money and below zero always does.
        // The rule is RetirementOutlook::depletion()'s.
        if (k > 0 && depleted === null && (value < 0 || (funded && value <= 0))) depleted = k;
        funded ||= value > 0;

        balances.push(Math.max(0, value));
    }

    return {
        balances,
        depleted,
        funded,
        atRetirement: series.a_at_retirement + contribution * series.b_at_retirement,
    };
}

/**
 * Put a figure on an axis as an *exact* sample and answer where it landed.
 *
 * The server does this for every figure it prints (RetirementAxis::grid() folds
 * its anchors into the grid), and the worksheet's total needs the same
 * treatment for two reasons. Snapping $4,237.11 to a $4,250 grid point would
 * make the confirm modal quote a figure the commit does not write — the rows
 * are what gets stored, not the handle. And a total above the axis top is
 * reachable whenever the reader is already retired, where `top` is only 1.4x
 * today's budget, so snapping would silently clamp it.
 *
 * Composing is exact at any value — the basis is affine — so widening the grid
 * costs nothing but the point itself.
 */
function insertPoint(axis, value) {
    const at = axis.points.indexOf(value);
    if (at !== -1) return at;

    axis.points = [...axis.points, value].sort((a, b) => a - b);
    axis.top = axis.points[axis.points.length - 1];

    return axis.points.indexOf(value);
}

/**
 * The two tracking figures, from the current course's coefficients.
 *
 * curve.series[0] is always the current course, which is the series
 * RetirementOutlook reads on the server — so this and the marker the page
 * rendered are the same arithmetic on the same numbers.
 */
function tracking(whole, contribution, annualSpend) {
    const series = pieceAt(whole, contribution);
    const last = series.a.length - 1;
    const a = series.a[last];
    const b = series.b[last];
    const d = series.d[last];

    return {
        // Guarded the way the outlook guards them: a zero coefficient means the
        // question has no answer on this course rather than an answer of zero.
        required: b > 0 ? Math.max(0, requiredContribution(whole, annualSpend)) : null,
        sustainable: d > 0 ? Math.max(0, (a + contribution * b) / d) / 12 : null,
    };
}

/**
 * Move one threshold to a figure: the line, its label, and the shaded region on
 * the losing side of it.
 *
 * "Makes the money last" is a threshold rather than a landmark — on the spend
 * axis everything above it drains the pot, on the contribution axis everything
 * below it does — so it is drawn as a region with a colored edge. The line and
 * the region are two elements, not one, because the contribution axis cannot
 * express "the ground to my left" from an element whose own `left` is its
 * position; the percentage is computed once here and written to both, which is
 * what keeps them on the same pixel.
 *
 * The off-scale cases are states of the plan rather than defensive branches,
 * and they invert with the axis. Past the top: on the spend axis nothing drawn
 * runs the pot dry, so the region is empty; on the contribution axis nothing
 * drawn is enough, so it covers the whole track. At or below the floor it is
 * the other way round. The line goes in every one of those cases — there is no
 * boundary on the axis to draw — which is exactly when the region is carrying
 * the answer on its own.
 */
// Each axis names the threshold in the terms of its own handle, not the
// generic "makes the money last" — the contribution axis is a floor to
// clear, the spend axis is a ceiling the funding buys.
const MARK_LABELS = {
    required: 'Min to support spend',
    sustainable: 'Max funding supports',
};

function placeMark(scale, { key, value, axis, edge, zoneEdge, danger }) {
    const mark = scale?.querySelector(`[data-mark="${key}"]`);
    const zone = scale?.querySelector(`[data-zone="${key}"]`);
    if (!mark && !zone) return;

    // Null is "this course cannot answer the question" (a zero coefficient),
    // which is not the same as an answer that falls off the axis.
    if (value === null) {
        if (mark) mark.hidden = true;
        if (zone) zone.hidden = true;
        return;
    }

    const pct = (100 * (value - axis.floor)) / Math.max(0.01, axis.top - axis.floor);
    const clamped = Math.min(100, Math.max(0, pct));
    const above = danger === 'above';

    if (mark) {
        mark.hidden = pct <= 0 || pct > 100;
        mark.style[edge] = `${clamped}%`;

        const label = mark.firstElementChild;
        if (label) label.textContent = `${MARK_LABELS[key] ?? key} ${wholeMoney.format(value)}/mo`;
    }

    if (zone) {
        zone.hidden = above ? clamped >= 100 : clamped <= 0;
        zone.style[zoneEdge] = `${above ? clamped : 100 - clamped}%`;
    }
}

function nearestIndex(points, value) {
    let best = 0;
    for (let i = 1; i < points.length; i += 1) {
        if (Math.abs(points[i] - value) < Math.abs(points[best] - value)) best = i;
    }
    return best;
}

export function initRetirementChart(curve) {
    const el = document.getElementById('retirementChart');
    if (!el || !curve || !Array.isArray(curve.series) || curve.series.length === 0) return;

    const contributionSlider = document.getElementById('contributionSlider');
    const spendSlider = document.getElementById('spendSlider');
    const contributionValue = document.getElementById('contributionValue');
    const spendValue = document.getElementById('spendValue');
    const readout = document.getElementById('retirementReadout');
    const legend = document.getElementById('retirementChartLegend');
    const bands = document.getElementById('retirementChartBands');
    const spendFuture = document.getElementById('spendFutureValue');
    const contributionScale = document.querySelector('.retirement-contribution-scale');
    const spendScale = document.querySelector('.retirement-spend-scale');
    const contributionTrack = document.querySelector('.retirement-contribution-track');

    const state = {
        contributionIndex: curve.contribution.selected ?? 0,
        spendIndex: curve.spend.selected ?? 0,
        // The Monte Carlo fan, when one has been run: {course, p10, p50, p90}.
        // Held here rather than fetched here — retirement-simulation.js owns the
        // button and the request, and hands the result over the event contract
        // like everything else on this page.
        fan: null,
        // How much of the axis to draw (the retirement.chart_span preference),
        // read off the server-rendered picker. Absent picker, absent choice:
        // visibleEnd() then resolves 'auto' from the stage, which is the same
        // answer the picker would have given.
        span: document.getElementById('retirementChartSpan')?.value ?? 'auto',
    };

    buildLegend(legend, curve);
    buildBands(bands, curve);
    mountMarks(contributionTrack);
    mount(el, curve, state);

    let announceTimer = null;

    const apply = () => {
        const contribution = curve.contribution.points[state.contributionIndex];
        const spend = curve.spend.points[state.spendIndex];

        if (contributionSlider) {
            contributionSlider.value = contribution;
            contributionSlider.setAttribute('aria-valuetext', `${wholeMoney.format(contribution)} a month in`);
        }

        if (spendSlider) {
            spendSlider.value = spend;
            spendSlider.setAttribute('aria-valuetext', `${wholeMoney.format(spend)} a month out`);
        }

        // The label beside each handle, undebounced — this is what makes the
        // figure move with the drag rather than only the chart underneath it.
        // #retirementReadout gets the richer, course-specific sentence and can
        // afford to lag; these two cannot.
        if (contributionValue) contributionValue.textContent = wholeMoney.format(contribution);
        if (spendValue) spendValue.textContent = wholeMoney.format(spend);

        // What that spending costs by the retirement year. It is the figure
        // that used to be a marker on this axis, in the wrong currency; here it
        // is a statement about the plan and can be as large as it likes.
        if (spendFuture) {
            const factor = curve.spend.inflation_factor ?? 1;
            spendFuture.textContent = `≈ ${wholeMoney.format(spend * factor)}/mo by ${curve.retirement_year}`;
        }

        // The two ticks that are facts about the opposing handle.
        const track = tracking(curve.series[0], contribution, spend * 12);

        placeMark(contributionScale, {
            key: 'required', value: track.required, axis: curve.contribution,
            edge: 'left', zoneEdge: 'right', danger: 'below',
        });

        placeMark(spendScale, {
            key: 'sustainable', value: track.sustainable, axis: curve.spend,
            edge: 'bottom', zoneEdge: 'bottom', danger: 'above',
        });

        // A moved label can overlap its neighbors, so the packing has to be
        // redone. Six getBoundingClientRect() calls against a full SVG rebuild
        // on the same event: this is not where a drag gets expensive.
        layoutMarks(contributionTrack);

        // One writer for each committed figure, exactly as the payment axis
        // hands its chosen payment to a hidden input rather than to the button.
        setHidden('[data-curve-contribution]', contribution);
        setHidden('[data-curve-spend]', spend);

        draw(el, curve, state);
        updateCourseTable(curve, state);
        updateTierChip(curve, state);
        updateMatchUnclaimed(curve, state);

        clearTimeout(announceTimer);
        announceTimer = setTimeout(() => updateReadout(readout, curve, state), ANNOUNCE_DELAY);

        // Undebounced, unlike the readout: retirement-model.js decides from
        // this whether the Save button may be pressed, and a button that stays
        // gray for 400ms after a drag reads as broken.
        document.dispatchEvent(new CustomEvent('retirement:change', {
            detail: { contribution, spend },
        }));
    };

    // Both sliders are value-based rather than index-based, so each handle
    // lines up with the scale printed beside it — neither grid is evenly
    // spaced, since figures that get printed are inserted as exact samples.
    // Snapping on input is what keeps every drawn curve a real projection.
    bindSlider(contributionSlider, curve.contribution, (i) => {
        state.contributionIndex = i;
        apply();
    });

    bindSlider(spendSlider, curve.spend, (i) => {
        state.spendIndex = i;
        apply();
    });

    // The guided worksheet's answer, pushed onto the handle rather than saved.
    // It arrives as a figure rather than an index because the worksheet knows
    // nothing about this axis's grid, which is exactly the boundary the event
    // contract is drawn on.
    document.addEventListener('retirement:set-spend', (event) => {
        const value = Number(event.detail?.value);
        if (!Number.isFinite(value) || value < 0) return;

        state.spendIndex = insertPoint(curve.spend, value);
        // The grid may have grown past the input's stated ceiling, which was
        // written once at bind time and would otherwise clamp the handle back.
        if (spendSlider) spendSlider.max = curve.spend.top;

        apply();
        updateReadout(readout, curve, state);
    });

    // Back to the positions the server rendered, which are the committed ones —
    // `selected` is where RetirementAxis put each handle from the stored figures.
    // Any point set() widened the grid with stays; it costs a sample nobody is
    // on and re-inserting it later is a no-op.
    document.addEventListener('retirement:reset', () => {
        state.contributionIndex = curve.contribution.selected ?? 0;
        state.spendIndex = curve.spend.selected ?? 0;

        apply();
        updateReadout(readout, curve, state);
    });

    // A finished simulation, or null to clear one. Null arrives whenever the
    // fan stops being true — a handle moved, the course picker changed, Reset —
    // and clearing is the honest response rather than leaving a shape on the
    // chart that belongs to figures nobody is looking at any more.
    document.addEventListener('retirement:simulation', (event) => {
        const fan = event.detail ?? null;

        state.fan = fan && Array.isArray(fan.p10) && Array.isArray(fan.p50) && Array.isArray(fan.p90)
            ? fan
            : null;

        // draw() rather than apply(): nothing about the handles has changed, and
        // apply() would dispatch retirement:change straight back at the module
        // that just sent this — which would clear the fan it is drawing.
        draw(el, curve, state);
    });

    // The span picker zooms the drawing and nothing else. view-prefs.js saves
    // it on the same change event; this only redraws. draw() rather than
    // apply() for the fan's reason above: the handles have not moved, and an
    // echoed retirement:change would clear a simulation the reader just ran.
    document.getElementById('retirementChartSpan')?.addEventListener('change', (event) => {
        state.span = event.target.value;
        draw(el, curve, state);
    });

    apply();
    updateReadout(readout, curve, state);
}

/**
 * The last year index to draw for a span.
 *
 * 'whole_plan' is the whole horizon, to life expectancy. 'saving_years' runs
 * to the latest retirement across the drawn courses plus five years — enough
 * to show the bend and the first of the drawdown, which is where a plan visibly
 * holds or does not — with a ten-year floor so a plan a year from retiring
 * still gets a chart rather than a sliver. 'auto' is the saving years until
 * the stage says retired, when there are none left to zoom to; a retired
 * plan's offset is zero, so it is always the whole plan whatever was stored.
 *
 * Exported because it is the one decision in the zoom that is not drawing,
 * and the drawing is what jsdom cannot see.
 */
export function visibleEnd(curve, span = 'auto') {
    const last = Math.max(0, (curve.years?.length ?? 1) - 1);

    if (span === 'whole_plan' || curve.stage === 'retired') return last;

    const retiresBy = Math.max(0, ...(curve.series ?? []).map((s) => Number(s.retirement_offset) || 0));

    return Math.min(last, Math.max(Math.ceil(retiresBy) + 5, 10));
}

function bindSlider(slider, axis, onIndex) {
    if (!slider) return;

    slider.min = axis.floor;
    slider.max = axis.top;
    slider.step = 1;

    const move = (index) => onIndex(Math.max(0, Math.min(axis.points.length - 1, index)));

    slider.addEventListener('input', () => move(nearestIndex(axis.points, Number(slider.value))));

    // Arrows move by one *sample*, not by one dollar. Without this a keyboard
    // user presses Right repeatedly and nothing happens until the value crosses
    // the midpoint between two sampled points.
    slider.addEventListener('keydown', (event) => {
        const step = {
            ArrowLeft: -1, ArrowDown: -1, ArrowRight: 1, ArrowUp: 1,
            PageDown: -5, PageUp: 5,
        }[event.key];

        if (step === undefined && event.key !== 'Home' && event.key !== 'End') return;

        event.preventDefault();

        const current = nearestIndex(axis.points, Number(slider.value));
        if (event.key === 'Home') move(0);
        else if (event.key === 'End') move(axis.points.length - 1);
        else move(current + step);
    });
}

function setHidden(selector, value) {
    document.querySelectorAll(selector).forEach((input) => { input.value = value; });
}

// The __vizSpec + ResizeObserver idiom: keep the spec on the element and redraw
// only when its width actually changes.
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
    // design minimum — .viz-chart svg is capped at max-width: 100%.
    const width = Math.max(el.clientWidth || 720, 280);
    const { height, margin, markerLabels } = geometry(width);
    const plotW = width - margin.left - margin.right;
    const plotH = height - margin.top - margin.bottom;

    const contribution = curve.contribution.points[state.contributionIndex];
    const annualSpend = curve.spend.points[state.spendIndex] * 12;

    const composed = curve.series.map((series) => ({
        series,
        ...compose(series, contribution, annualSpend),
    }));

    // The scale follows the *lines* and the target, never the fan's upper edge
    // — the rule the old best/worst-case band was written under, kept for the
    // fan that replaced it. Compounding is why: an aggressive profile's best
    // case ran 4.5 points above its middle, and over a fifty-year horizon that
    // is not a wider ribbon but a different order of magnitude — $150M against
    // $2.5M, measured. The fan's 90th percentile is far tamer, around 2.25x its
    // median at forty years, but letting it in would still visibly compress the
    // curve at the exact moment the reader pressed a button to look at it. So
    // the fan is clipped to the plot instead, and running one never moves the
    // line underneath it.
    //
    // And it follows only the lines *on screen*: with the saving years in view,
    // a course still growing after retirement (spend below what the pot
    // supports) would otherwise set the top from a year that is not drawn and
    // flatten the years that are.
    const end = visibleEnd(curve, state.span);
    const peaks = composed.map((c) => Math.max(...c.balances.slice(0, end + 1)));

    const highest = Math.max(...peaks, curve.target_amount || 0, curve.required_pot || 0);
    const { top: yMax, ticks: scaleTicks } = niceScale(Math.max(1000, highest));

    // With nothing to plot the scale is only the $1,000 floor above, a range
    // nobody's money is on, and its $500 gridline runs straight at the spend
    // handle beside the plot and reads as that handle's value. So only $0 is
    // drawn, which is the one figure on the axis that is true.
    const ticks = highest > 0 ? scaleTicks : [0];

    const x = (index) => margin.left + (index / Math.max(1, end)) * plotW;
    const y = (value) => margin.top + plotH - (value / yMax) * plotH;

    const svg = svgEl('svg', {
        width,
        height,
        // The viewBox is what makes .viz-chart's max-width cap *scale* the
        // drawing rather than clip it. insurance-chart.js omits one and loses
        // its right-hand columns in a narrow container; do not repeat that here.
        viewBox: `0 0 ${width} ${height}`,
        role: 'img',
        'aria-label': describe(curve, composed, contribution, annualSpend, end),
    });

    // A clip over the plot rectangle, so a band edge running off the top stops
    // at the top of the plot rather than painting across the marker labels and
    // out through the card. One chart per page, so a document-wide id is safe —
    // the same assumption _retirement-axis.blade.php's ids rest on.
    const defs = svgEl('defs');
    const clip = svgEl('clipPath', { id: 'retirementPlotClip' });
    clip.appendChild(svgEl('rect', {
        x: margin.left, y: margin.top, width: plotW, height: plotH,
    }));
    defs.appendChild(clip);
    svg.appendChild(defs);

    // 1. Gridlines and the y axis.
    for (const tick of ticks) {
        svg.appendChild(svgEl('line', {
            class: 'viz-grid', x1: margin.left, x2: margin.left + plotW, y1: y(tick), y2: y(tick),
        }));

        const label = svgEl('text', {
            class: 'viz-tick', x: margin.left - 8, y: y(tick) + 4, 'text-anchor': 'end',
        });
        label.textContent = compactMoney.format(tick);
        svg.appendChild(label);
    }

    const drawsTarget = curve.target_amount > 0 && curve.target_amount <= yMax;
    const drawsNeeds = curve.required_pot > 0 && curve.required_pot <= yMax && curve.required_pot !== curve.target_amount;

    // 2a. The honest bar, when an override has moved the target line away
    //     from it — drawn first so the (visually dominant) target line below
    //     paints over it if the two ever sit close together. Absent whenever
    //     there is no override, since the two are then the same figure.
    if (drawsNeeds) {
        svg.appendChild(svgEl('line', {
            class: 'viz-target-secondary', x1: margin.left, x2: margin.left + plotW,
            y1: y(curve.required_pot), y2: y(curve.required_pot),
        }));

        if (markerLabels) {
            const label = svgEl('text', {
                class: 'viz-marker-label', x: margin.left + plotW, y: y(curve.required_pot) - 5,
                'text-anchor': 'end',
            });
            label.textContent = `Needs ${compactMoney.format(curve.required_pot)}`;
            svg.appendChild(label);
        }
    }

    // 2b. The target, as a line to clear rather than a series — it is a
    //    standing figure, not something that moves with the sliders.
    if (drawsTarget) {
        svg.appendChild(svgEl('line', {
            class: 'viz-target', x1: margin.left, x2: margin.left + plotW,
            y1: y(curve.target_amount), y2: y(curve.target_amount),
        }));

        if (markerLabels) {
            const label = svgEl('text', {
                class: 'viz-marker-label', x: margin.left + plotW, y: y(curve.target_amount) - 5,
                'text-anchor': 'end',
            });
            label.textContent = `Target ${compactMoney.format(curve.target_amount)}`;
            svg.appendChild(label);
        }
    }

    svg.appendChild(svgEl('line', {
        class: 'viz-axis', x1: margin.left, x2: margin.left + plotW,
        y1: margin.top + plotH, y2: margin.top + plotH,
    }));

    // yearTicks() picks round steps without knowing the width, so the last year
    // can land right beside the step before it. packTicks() then drops what does
    // not fit, by the wider of the two lines each tick prints.
    const candidates = yearTicks(curve.years.slice(0, end + 1)).map((index) => ({
        index,
        year: String(curve.years[index]),
        age: `Age: ${curve.years[index] - curve.birth_year}`,
    }));
    const yearWidths = measureLabels(el, 'viz-tick', candidates.map((t) => t.year));
    const ageWidths = measureLabels(el, 'viz-tick viz-tick-age', candidates.map((t) => t.age));
    const packed = packTicks(candidates.map((t, i) => ({
        x: x(t.index), width: Math.max(yearWidths[i], ageWidths[i]),
    })), 2, width - 2);

    for (const { index: i, center } of packed) {
        const label = svgEl('text', {
            class: 'viz-tick', x: center, y: margin.top + plotH + 18, 'text-anchor': 'middle',
        });
        label.textContent = candidates[i].year;
        svg.appendChild(label);

        // A second line under the year rather than beside it — beside would
        // crowd two labels into the space yearTicks() already sized for one,
        // and packTicks() has measured this one too.
        const age = svgEl('text', {
            class: 'viz-tick viz-tick-age', x: center, y: margin.top + plotH + 30, 'text-anchor': 'middle',
        });
        age.textContent = candidates[i].age;
        svg.appendChild(age);
    }

    // 2b. Milestone notches on the axis. A small triangle rather than a rule to
    //     the top of the plot: a plan can carry a dozen of these, and twelve
    //     vertical lines would read as a grid rather than as annotations. The
    //     year and the label live in a <title>, which is what a hover and a
    //     screen reader both get; a phone has no hover, so there the key says it.
    const notches = (curve.milestones || [])
        .map((milestone) => ({ ...milestone, at: milestone.offset ?? (milestone.year - curve.years[0]) }))
        .filter(({ at }) => at >= 0 && at <= end);

    for (const milestone of notches) {
        // The fractional offset, not the rounded year: the notch lands where the
        // milestone actually falls, the same way the retirement marker does,
        // while the year in the title is the one the axis labels.
        const cx = x(milestone.at);
        const base = margin.top + plotH;

        const notch = svgEl('polygon', {
            class: 'viz-milestone',
            points: `${cx},${base - 7} ${cx - 4},${base} ${cx + 4},${base}`,
        });

        // A tick every course agrees on is a fact and stays neutral; one only a
        // strategy puts here is tinted to that strategy's own line.
        if (milestone.slot) notch.setAttribute('fill', `var(--viz-s${milestone.slot})`);

        const title = svgEl('title', {});
        title.textContent = milestoneName(milestone);
        notch.appendChild(title);

        svg.appendChild(notch);
    }

    // 3. Retirement lines, one per *distinct* date. Usually that is one; a
    //    strategy that moves the age gets its own, because the kink in its
    //    curve is somewhere else and an unlabelled second bend reads as noise.
    //    Their labels share the payment axis's layout (placeLabels in viz.js),
    //    held to the two rows the top margin already has room for: the spend
    //    slider beside the chart is sized to this plot, so the plot cannot give
    //    up height to a third.
    const markers = retirementMarkers(composed).filter((marker) => marker.offset <= end);
    const widths = markerLabels ? measureLabels(el, 'viz-marker-label', markers.map((m) => m.label)) : [];
    const placed = markerLabels
        ? placeLabels(markers.map((m, i) => ({ x: x(m.offset), width: widths[i] })), margin.left - 4, width - 2, 2)
        : [];

    markers.forEach((marker, i) => {
        svg.appendChild(svgEl('line', {
            class: 'viz-marker', x1: x(marker.offset), x2: x(marker.offset),
            y1: margin.top, y2: margin.top + plotH,
        }));

        if (!markerLabels) return;

        const label = svgEl('text', {
            class: 'viz-marker-label',
            x: placed[i].start.toFixed(1), y: labelBaseline(margin.top, placed[i].row),
            'text-anchor': 'start',
        });
        label.textContent = marker.label;
        svg.appendChild(label);
    });

    // 4. The Monte Carlo fan first, so every line draws over it.
    //
    // Drawn from **values**, never through compose(). That is the whole
    // difference between this and the band it replaced: a percentile of a
    // distribution of paths is not a path, so there are no coefficients to
    // recompose and the fan belongs to exactly the contribution and spend it
    // was run at. retirement-simulation.js is what guarantees it is cleared the
    // moment either moves. See the Monte Carlo rule.
    if (state.fan) {
        const target = composed.find(({ series }) => series.key === state.fan.course);
        const color = `var(--viz-s${target?.series.slot ?? 1})`;
        const [p10, p50, p90] = ['p10', 'p50', 'p90'].map((k) => state.fan[k].slice(0, end + 1));

        let d = '';

        p90.forEach((value, k) => {
            d += `${k === 0 ? 'M' : 'L'}${x(k).toFixed(1)} ${y(value).toFixed(1)}`;
        });

        for (let k = p10.length - 1; k >= 0; k -= 1) {
            d += `L${x(k).toFixed(1)} ${y(p10[k]).toFixed(1)}`;
        }

        svg.appendChild(svgEl('path', {
            class: 'viz-area', d: `${d}Z`, fill: color, 'clip-path': 'url(#retirementPlotClip)',
        }));

        let median = '';

        p50.forEach((value, k) => {
            median += `${k === 0 ? 'M' : 'L'}${x(k).toFixed(1)} ${y(value).toFixed(1)}`;
        });

        svg.appendChild(svgEl('path', {
            class: 'viz-median', d: median, stroke: color, 'clip-path': 'url(#retirementPlotClip)',
        }));
    }

    // 5. One line per course.
    composed.forEach(({ series, balances, depleted, funded }, i) => {
        const color = `var(--viz-s${series.slot ?? i + 1})`;
        let d = '';

        balances.slice(0, end + 1).forEach((value, k) => {
            d += `${k === 0 ? 'M' : 'L'}${x(k).toFixed(1)} ${y(value).toFixed(1)}`;
        });

        svg.appendChild(svgEl('path', {
            class: 'viz-line', d, stroke: color, 'clip-path': 'url(#retirementPlotClip)',
        }));

        // Where the money runs out, marked on the line rather than only in the
        // table — it is the single most consequential thing this chart can say.
        if (funded && depleted !== null && depleted <= end) {
            svg.appendChild(svgEl('circle', {
                class: 'viz-dot viz-dot-empty', cx: x(depleted), cy: y(0), r: 4, fill: color,
            }));
        }
    });

    el.appendChild(svg);

    buildKey(document.getElementById('retirementChartKey'), markerLabels ? [] : [
        ...markers.map((marker) => ({
            mark: 'retirement',
            // Every one of these is the same dashed line, so the year is what
            // ties a name to its place on the axis.
            text: `Retirement ${marker.year}${marker.whose ? `: ${marker.whose}` : ''}`,
        })),
        ...notches.map((milestone) => ({
            mark: 'milestone', slot: milestone.slot, text: milestoneName(milestone),
        })),
        ...(drawsTarget ? [{ mark: 'target', text: `Target ${compactMoney.format(curve.target_amount)}` }] : []),
        ...(drawsNeeds ? [{ mark: 'needs', text: `Needs ${compactMoney.format(curve.required_pot)}` }] : []),
        // The one mark a slider can add or remove. It keeps its place while it
        // is not drawn, or the key would grow a line in the middle of a drag and
        // push the slider out from under the thumb.
        {
            mark: 'depleted',
            text: 'Money runs out',
            absent: !composed.some(({ depleted, funded }) => funded && depleted !== null && depleted <= end),
        },
    ]);
}

function milestoneName(milestone) {
    return `${milestone.year}: ${milestone.label}`;
}

/** A key entry's swatch: the mark itself, in the class the chart draws it with. */
const KEY_MARKS = {
    retirement: () => svgEl('line', { class: 'viz-marker', x1: 8, x2: 8, y1: 0, y2: 12 }),
    milestone: () => svgEl('polygon', { class: 'viz-milestone', points: '8,2.5 4,9.5 12,9.5' }),
    target: () => svgEl('line', { class: 'viz-target', x1: 0, x2: 16, y1: 6, y2: 6 }),
    needs: () => svgEl('line', { class: 'viz-target-secondary', x1: 0, x2: 16, y1: 6, y2: 6 }),
    depleted: () => svgEl('circle', { class: 'viz-dot viz-dot-empty', cx: 8, cy: 6, r: 4, fill: 'none' }),
};

/**
 * Name every line and marker under the chart, where it is too narrow to name
 * them on it. Real text rather than part of the drawing, so it wraps at the
 * reader's own font size and a screen reader reads it.
 */
function buildKey(el, entries) {
    if (!el) return;

    el.hidden = entries.length === 0;
    el.replaceChildren(...entries.map(({ mark, slot, text, absent }) => {
        const item = document.createElement('span');
        item.className = 'viz-legend-item';
        item.classList.toggle('invisible', Boolean(absent));

        const swatch = svgEl('svg', { width: 16, height: 12, viewBox: '0 0 16 12', 'aria-hidden': 'true' });
        const shape = KEY_MARKS[mark]();
        if (slot) shape.setAttribute('fill', `var(--viz-s${slot})`);
        swatch.appendChild(shape);

        item.append(swatch, document.createTextNode(text));

        return item;
    }));
}

/**
 * One entry per distinct retirement date across the drawn courses.
 */
function retirementMarkers(composed) {
    const seen = new Map();

    for (const { series } of composed) {
        const offset = Math.round(series.retirement_offset * 10) / 10;
        if (!seen.has(offset)) seen.set(offset, series);
    }

    const markers = [];
    for (const [offset, { label, retirement_year: year }] of seen) {
        // The dashed line already says "retires", so a second date is named by
        // whose it is and nothing more — a strategy the user called "Retire at
        // 62" was otherwise labeled "Retire at 62 retires".
        const whose = seen.size === 1 ? null : label;
        markers.push({ offset, year, whose, label: whose ?? 'Retires' });
    }

    return markers;
}

// Four or five year labels, always including the first and last so the span is
// readable even when the middle is sparse.
function yearTicks(years) {
    const count = years.length;
    if (count <= 6) return years.map((_, i) => i);

    const step = Math.ceil(count / 5);
    const ticks = [];
    for (let i = 0; i < count; i += step) ticks.push(i);
    if (ticks[ticks.length - 1] !== count - 1) ticks.push(count - 1);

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

        item.append(key, document.createTextNode(series.label));
        el.appendChild(item);
    });
}

// How many rows of marker labels the track will stack before it gives up and
// drops one. Three is what fits under a slider without the control starting to
// read as a chart; past that the labels are further from the tick they name
// than from the one beside it.
const MARK_ROWS = 3;

// Air between two labels sharing a row, in px. Below this they read as one
// run-on string rather than as two figures.
const MARK_GAP = 10;

/**
 * Pack the contribution slider's marker labels into as few rows as they fit in.
 *
 * Blade stripes them across two rows by position, which is right often enough
 * to paint with and wrong whenever two marks are close — "what you contribute
 * now" and "what makes the money last" are routinely within a few dollars of
 * each other, and how much room their labels need is a fact about the rendered
 * text at this width, which only the browser knows.
 *
 * Greedy in position order: each label takes the first row whose last label has
 * cleared it. A label with no row left loses its words and keeps its tick,
 * which is what yearTicks() does to the chart's year labels for the same
 * reason. The track then reserves exactly the rows that got used, so a page
 * with two marks does not carry three rows of air.
 */
function layoutMarks(track) {
    if (!track) return;

    // Hidden marks are excluded rather than measured: an off-scale threshold is
    // still in the DOM (placeMark has to be able to bring it back), and a hidden
    // element measures zero, which the zero-width guard below would read as "the
    // browser has not laid out yet" and abandon the whole packing over.
    const marks = [...track.querySelectorAll('.retirement-contribution-mark')]
        .filter((mark) => !mark.hidden)
        .sort((a, b) => parseFloat(a.style.left) - parseFloat(b.style.left));

    if (marks.length === 0) return;

    // Reset first: a repack after a resize must measure the labels, not the
    // last layout's decisions about them.
    for (const mark of marks) {
        mark.classList.remove('is-row1', 'is-row2', 'is-label-hidden');
    }

    // A label's horizontal extent does not depend on which row it lands in, so
    // one measuring pass before any row is assigned is enough. Guard against a
    // zero-width measurement (a hidden container, or a browser that has not
    // laid out yet) by leaving Blade's stagger alone.
    const boxes = marks.map((mark) => mark.firstElementChild?.getBoundingClientRect());
    if (boxes.some((box) => !box || box.width === 0)) return;

    // The right edge reached so far in each row, or -Infinity while it is empty.
    const rowEnds = new Array(MARK_ROWS).fill(-Infinity);

    marks.forEach((mark, i) => {
        const box = boxes[i];
        const row = rowEnds.findIndex((end) => box.left > end + MARK_GAP);

        if (row === -1) {
            mark.classList.add('is-label-hidden');
            return;
        }

        rowEnds[row] = box.right;
        if (row > 0) mark.classList.add(`is-row${row}`);
    });

    const used = rowEnds.filter((end) => end !== -Infinity).length;
    track.style.setProperty('--mark-rows', String(used));
}

// Labels are laid out from measured text, so the packing has to be redone
// whenever the track's width changes — the same __vizObserver idiom the chart
// itself uses, and for the same reason.
function mountMarks(track) {
    if (!track) return;

    if (!track.__markObserver) {
        track.__markObserver = new ResizeObserver(() => {
            if (track.clientWidth !== track.__markWidth) {
                track.__markWidth = track.clientWidth;
                layoutMarks(track);
            }
        });
        track.__markObserver.observe(track);
    }

    track.__markWidth = track.clientWidth;
    layoutMarks(track);
}

// The funding bands as a text strip under the contribution slider. Color is
// never the only carrier — the same information is in this strip and in the
// readout sentence.
function buildBands(el, curve) {
    if (!el) return;
    el.replaceChildren();

    const zones = curve.contribution.zones ?? [];
    const labels = curve.contribution.tier_labels ?? {};
    const seen = new Set();

    for (const zone of zones) {
        if (seen.has(zone.tier)) continue;
        seen.add(zone.tier);

        const item = document.createElement('span');
        item.className = 'payment-band-item';

        const key = document.createElement('span');
        key.className = 'payment-band-key';
        key.dataset.tier = zone.tier;

        item.append(key, document.createTextNode(labels[zone.tier] ?? zone.tier));
        el.appendChild(item);
    }
}

/**
 * Patch the comparison table's live columns. The server rendered them at the
 * sliders' opening positions; this keeps them in step without a repaint.
 */
function updateCourseTable(curve, state) {
    const contribution = curve.contribution.points[state.contributionIndex];
    const annualSpend = curve.spend.points[state.spendIndex] * 12;

    for (const series of curve.series) {
        const { depleted, funded, atRetirement } = compose(series, contribution, annualSpend);

        const pot = document.querySelector(`[data-course-pot="${series.key}"]`);
        // The exact retirement month, not the nearest January — the same pair
        // RetirementAxis::compose() reads, so the cell this patches never
        // disagrees with the one the server rendered into it.
        if (pot) pot.textContent = wholeMoney.format(atRetirement);

        const runs = document.querySelector(`[data-course-depleted="${series.key}"]`);
        if (!runs) continue;

        const lastsYear = depleted === null ? curve.years[curve.years.length - 1] : curve.years[depleted];

        const age = document.createElement('span');
        age.className = 'text-body-secondary';
        age.textContent = `(Age: ${lastsYear - curve.birth_year})`;

        if (funded) {
            runs.replaceChildren(
                document.createTextNode(`${depleted === null ? `Not before ${lastsYear}` : lastsYear} `),
                age,
            );
        } else {
            runs.textContent = 'Nothing saved yet';
        }
        // Toggled rather than assigned: the cell carries layout classes too
        // (stack-half, the table-stack rule) that a className write would drop.
        runs.classList.toggle('text-success', funded && depleted === null);
        runs.classList.toggle('text-danger', funded && depleted !== null);
        runs.classList.toggle('text-body-secondary', !funded);
    }
}

/**
 * The employer match the handle's position leaves unpaid: each match is its
 * slope times the contribution, up to its cap. Hidden at or past the full match.
 */
export function matchUnclaimed(terms, contribution) {
    return (terms ?? []).reduce(
        (sum, { slope, cap }) => sum + Math.max(0, cap - slope * contribution),
        0,
    );
}

function updateMatchUnclaimed(curve, state) {
    const line = document.querySelector('[data-match-unclaimed]');
    const amount = document.querySelector('[data-match-unclaimed-amount]');
    if (!line || !amount) return;

    const contribution = curve.contribution.points[state.contributionIndex];
    const unclaimed = matchUnclaimed(curve.contribution.match?.terms, contribution);

    line.hidden = unclaimed < 0.005;
    amount.textContent = `${wholeMoney.format(unclaimed)}/mo`;
}

/**
 * What funds the chosen contribution, as a chip beside the figure.
 */
function updateTierChip(curve, state) {
    const chip = document.querySelector('[data-contribution-tier]');
    if (!chip) return;

    const tier = (curve.contribution.tiers ?? [])[state.contributionIndex];
    const labels = curve.contribution.tier_labels ?? {};

    if (!tier || (curve.contribution.zones ?? []).length === 0) {
        chip.textContent = '';
        chip.hidden = true;
        return;
    }

    chip.hidden = false;

    // Up to what goes in today, accounts linked to no budget line are paid from
    // outside the budget, so naming a pool the money came from would be a guess.
    const paying = curve.contribution.points[state.contributionIndex];
    const unbudgeted = curve.contribution.unbudgeted_to ?? 0;
    chip.textContent = paying > 0 && paying <= unbudgeted + 0.005
        ? 'Not in your budget'
        : labels[tier] ?? tier;
    chip.dataset.tier = tier;
}

function updateReadout(el, curve, state) {
    if (!el) return;

    const contribution = curve.contribution.points[state.contributionIndex];
    const spend = curve.spend.points[state.spendIndex];
    const first = curve.series[0];
    const { depleted, funded, atRetirement } = compose(first, contribution, spend * 12);

    if (!funded) {
        el.textContent = `Nothing saved yet, so there is no pot for ${first.label} to draw on.`;
        return;
    }

    const lasts = depleted === null
        ? `and still has money past ${curve.years[curve.years.length - 1]}`
        : `and runs out in ${curve.years[depleted]}`;

    el.textContent = `Paying in ${wholeMoney.format(contribution)} a month and spending `
        + `${wholeMoney.format(spend)} a month in today's money, ${first.label} reaches `
        + `${wholeMoney.format(atRetirement)} by ${curve.retirement_year} ${lasts}.`;
}

function describe(curve, composed, contribution, annualSpend, end = curve.years.length - 1) {
    const parts = composed.map(({ series, depleted, funded, atRetirement }) => {
        if (!funded) return `${series.label} has nothing saved yet`;

        const end = depleted === null
            ? `lasting past ${curve.years[curve.years.length - 1]}`
            : `running out in ${curve.years[depleted]}`;

        return `${series.label} reaches ${wholeMoney.format(atRetirement)}, ${end}`;
    });

    // The span drawn, but each course's own fate over the whole horizon: a zoom
    // must not stop a screen reader hearing that the money runs out at 84.
    return `Projected retirement balance from ${curve.years[0]} to ${curve.years[end]}, `
        + `paying in ${wholeMoney.format(contribution)} a month and spending `
        + `${wholeMoney.format(annualSpend / 12)} a month in today's money. ${parts.join('. ')}.`;
}
