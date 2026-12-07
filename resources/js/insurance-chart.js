// Multi-series money-over-years chart for the life-insurance planner.
// Marks: 2px lines (optionally stepped per-year), a ~10%-opacity area wash,
// hairline solid gridlines, end dots with a surface ring, and a crosshair
// tooltip that reads every series at the hovered year (arrow keys work too).
// Colors come from CSS custom properties (--viz-s1, --viz-s2, …) declared in
// app.scss per theme, so a light/dark toggle restyles the chart without a
// re-render. Series are positional: slot 1, 2, … keep their hue no matter
// which series are shown, so a future "compare policy plans" overlay can add
// coverage series without repainting the existing ones.

import { compactMoney, fullMoney, niceScale, svgEl } from './viz';

// Below this the desktop margins stop being margins and start being most of the chart:
// 190px of them against a ~375px card leaves under half the width for the plot itself.
const NARROW = 560;

/**
 * Geometry is a function of width, not a constant, because the right margin exists
 * solely to hold the direct end labels — and on a phone there is no room to hold them,
 * so they are dropped and the margin goes with them (the legend carries identity
 * regardless). The left margin still has to fit a compact y-tick like "$1.5M", which is
 * drawn text-anchor:end at `left - 8`.
 *
 * Anything returned here as `height` must stay in step with .insurance-chart's
 * min-height in app.scss, which reserves the space before this script runs. That
 * reservation is what stops an already-resolved #needs / #plans anchor from landing
 * short when the SVG is injected — see the insurance drill-down rule in docs/architecture.md.
 */
function geometry(width) {
    return width < NARROW
        ? { height: 220, margin: { top: 14, right: 14, bottom: 26, left: 52 }, endLabels: false }
        : { height: 280, margin: { top: 18, right: 120, bottom: 30, left: 70 }, endLabels: true };
}

/**
 * Render (or re-render) the chart into `el`.
 *
 * spec: {
 *   years:  [2026, 2027, …],
 *   series: [{ label, values: {year: amount}, slot: 1-based color slot,
 *              step?: hold each value through its year, area?: wash under the line }],
 *   legend: element to build the legend into (optional; defaults to a div inside el),
 *   yTitle: words rotated into the left margin (optional; the health outlay's),
 * }
 */
export function renderInsuranceChart(el, spec) {
    el.__vizSpec = spec;
    if (!el.__vizObserver) {
        el.__vizObserver = new ResizeObserver(() => {
            if (el.clientWidth !== el.__vizWidth) draw(el, el.__vizSpec);
        });
        el.__vizObserver.observe(el);
    }
    draw(el, spec);
}

function draw(el, { years, series, legend = null, yTitle = null }) {
    el.__vizWidth = el.clientWidth;
    el.replaceChildren();

    // The floor is a guard against a zero-width measurement (a hidden tab), not a design
    // minimum. The <svg> is drawn at a literal width, and .viz-chart svg's max-width:100%
    // in app.scss is the net for a floor above the container's real width — which scales
    // the drawing down, rather than clipping its right-hand years, only because the svg
    // carries a viewBox (the report-charts.js reasoning; paper is the narrow case).
    const width = Math.max(el.clientWidth || 640, 280);
    const { height: HEIGHT, margin: MARGIN, endLabels } = geometry(width);
    const n = years.length;
    const data = series.map((s, i) => ({
        ...s,
        color: `var(--viz-s${s.slot ?? i + 1})`,
        points: years.map((year) => Number(s.values[year] ?? 0)),
    }));

    const { top: yMax, ticks } = niceScale(Math.max(1000, ...data.flatMap((s) => s.points)));
    const plotW = width - MARGIN.left - MARGIN.right;
    const plotH = HEIGHT - MARGIN.top - MARGIN.bottom;
    const x = (i) => MARGIN.left + (n === 1 ? plotW / 2 : (plotW * i) / (n - 1));
    const y = (v) => MARGIN.top + plotH * (1 - v / yMax);
    const baseline = y(0);

    buildLegend(legend ?? el.appendChild(document.createElement('div')), data);

    // A titled chart on a phone gives up type rather than plot, as the
    // break-even chart does: the rotated title and the ticks share 52px.
    const narrow = yTitle && width < NARROW;
    const svg = svgEl('svg', { width, height: HEIGHT, viewBox: `0 0 ${width} ${HEIGHT}`, role: 'img', class: narrow ? 'viz-narrow' : '' });
    svg.setAttribute('aria-label', data.map((s) => s.label).join(' and ') + ' by year');
    el.appendChild(svg);

    if (yTitle) {
        const title = svgEl('text', {
            class: 'viz-axis-title viz-y-title', x: -(MARGIN.top + plotH / 2), y: narrow ? 11 : 13,
            'text-anchor': 'middle', transform: 'rotate(-90)',
        });
        title.textContent = yTitle;
        svg.appendChild(title);
    }

    // Grid + y ticks (skip the zero line: the baseline axis draws it)
    for (const tick of ticks) {
        if (tick > 0) {
            svg.appendChild(svgEl('line', {
                class: 'viz-grid', x1: MARGIN.left, x2: MARGIN.left + plotW, y1: y(tick), y2: y(tick),
            }));
        }
        const label = svgEl('text', { class: 'viz-tick', x: MARGIN.left - 8, y: y(tick) + 4, 'text-anchor': 'end' });
        label.textContent = compactMoney.format(tick);
        svg.appendChild(label);
    }
    svg.appendChild(svgEl('line', {
        class: 'viz-axis', x1: MARGIN.left, x2: MARGIN.left + plotW, y1: baseline, y2: baseline,
    }));

    // X ticks: at most ~8 year labels, and always the last year
    const xStep = Math.max(1, Math.ceil(n / 8));
    for (let i = 0; i < n; i += xStep) {
        if (n - 1 - i < xStep && i !== n - 1) continue; // too close to the forced last label
        const label = svgEl('text', { class: 'viz-tick', x: x(i), y: baseline + 18, 'text-anchor': 'middle' });
        label.textContent = years[i];
        svg.appendChild(label);
    }
    if ((n - 1) % xStep !== 0) {
        const label = svgEl('text', { class: 'viz-tick', x: x(n - 1), y: baseline + 18, 'text-anchor': 'middle' });
        label.textContent = years[n - 1];
        svg.appendChild(label);
    }

    // Marks
    for (const s of data) {
        const line = s.points
            .map((v, i) => (i === 0 ? `M${x(0)},${y(v)}` : s.step ? `H${x(i)}V${y(v)}` : `L${x(i)},${y(v)}`))
            .join('');
        if (s.area) {
            svg.appendChild(svgEl('path', {
                class: 'viz-area', d: `${line}L${x(n - 1)},${baseline}L${x(0)},${baseline}Z`, fill: s.color,
            }));
        }
        svg.appendChild(svgEl('path', { class: 'viz-line', d: line, stroke: s.color }));
        svg.appendChild(svgEl('circle', {
            class: 'viz-dot', cx: x(n - 1), cy: y(s.points[n - 1]), r: 4, fill: s.color,
        }));
    }

    // Direct end labels — only when the line ends are far enough apart to
    // label without collisions; the legend always carries identity anyway.
    const endYs = data.map((s) => y(s.points[n - 1])).sort((a, b) => a - b);
    if (endLabels && endYs.every((v, i) => i === 0 || v - endYs[i - 1] >= 14)) {
        for (const s of data) {
            const label = svgEl('text', {
                class: 'viz-end-label', x: x(n - 1) + 10, y: y(s.points[n - 1]) + 4,
            });
            label.textContent = s.label;
            svg.appendChild(label);
        }
    }

    buildHoverLayer(el, svg, { years, data, n, x, y, baseline, width, plotW, margin: MARGIN });
}

function buildLegend(target, data) {
    target.replaceChildren();
    target.classList.add('viz-legend');
    for (const s of data) {
        const item = document.createElement('span');
        item.className = 'viz-legend-item';
        const key = document.createElement('span');
        key.className = 'viz-legend-key';
        key.style.background = s.color;
        item.appendChild(key);
        item.appendChild(document.createTextNode(s.label));
        target.appendChild(item);
    }
}

// Crosshair + one tooltip reading every series at the snapped year. The whole
// plot is the hit target; ←/→/Home/End walk the years from the keyboard.
function buildHoverLayer(el, svg, { years, data, n, x, y, baseline, width, plotW, margin: MARGIN }) {
    const crosshair = svgEl('line', { class: 'viz-crosshair', y1: MARGIN.top, y2: baseline, hidden: '' });
    svg.appendChild(crosshair);
    const hoverDots = data.map((s) => svg.appendChild(svgEl('circle', {
        class: 'viz-dot', r: 4, fill: s.color, hidden: '',
    })));

    const tooltip = document.createElement('div');
    tooltip.className = 'viz-tooltip';
    tooltip.hidden = true;
    el.appendChild(tooltip);

    const show = (idx) => {
        el.__vizIdx = idx;
        const px = x(idx);
        crosshair.setAttribute('x1', px);
        crosshair.setAttribute('x2', px);
        crosshair.removeAttribute('hidden');
        data.forEach((s, i) => {
            hoverDots[i].setAttribute('cx', px);
            hoverDots[i].setAttribute('cy', y(s.points[idx]));
            hoverDots[i].removeAttribute('hidden');
        });

        tooltip.replaceChildren();
        const header = document.createElement('div');
        header.className = 'viz-tooltip-year';
        header.textContent = years[idx];
        tooltip.appendChild(header);
        for (const s of data) {
            const row = document.createElement('div');
            row.className = 'viz-tooltip-row';
            const key = document.createElement('span');
            key.className = 'viz-legend-key';
            key.style.background = s.color;
            const value = document.createElement('strong');
            value.textContent = fullMoney.format(s.points[idx]);
            const label = document.createElement('span');
            label.className = 'viz-tooltip-label';
            label.textContent = s.label;
            row.append(key, value, label);
            tooltip.appendChild(row);
        }

        tooltip.hidden = false;
        // Flip to the left of the crosshair when there is no room to the right — but
        // clamp at 0, because on a phone the tooltip (nowrap, one full currency figure
        // per series) is easily wider than the plot, and .insurance-chart has no
        // overflow:hidden to catch it. Unclamped, it hangs off the card and drags the
        // page's scroll width out with it.
        const flip = px + 12 + tooltip.offsetWidth > width;
        const left = flip ? px - tooltip.offsetWidth - 12 : px + 12;
        tooltip.style.left = `${Math.max(0, Math.min(left, width - tooltip.offsetWidth))}px`;
        tooltip.style.top = `${Math.max(0, MARGIN.top + (baseline - MARGIN.top - tooltip.offsetHeight) / 2)}px`;
    };
    const hide = () => {
        el.__vizIdx = null;
        crosshair.setAttribute('hidden', '');
        hoverDots.forEach((dot) => dot.setAttribute('hidden', ''));
        tooltip.hidden = true;
    };

    const hit = svgEl('rect', {
        class: 'viz-hit', x: MARGIN.left - 12, y: MARGIN.top - 12,
        width: plotW + 24, height: baseline - MARGIN.top + 24,
    });
    hit.addEventListener('pointermove', (e) => {
        const px = e.clientX - svg.getBoundingClientRect().left;
        show(Math.max(0, Math.min(n - 1, Math.round(((px - MARGIN.left) / plotW) * (n - 1)))));
    });
    hit.addEventListener('pointerleave', hide);
    svg.appendChild(hit);

    el.tabIndex = 0;
    if (!el.__vizKeysBound) {
        el.__vizKeysBound = true;
        el.addEventListener('keydown', (e) => {
            const count = el.__vizSpec.years.length;
            const current = el.__vizIdx ?? count - 1;
            const next = { ArrowLeft: current - 1, ArrowRight: current + 1, Home: 0, End: count - 1 }[e.key];
            if (e.key === 'Escape') return el.__vizHide();
            if (next === undefined) return;
            e.preventDefault();
            el.__vizShow(Math.max(0, Math.min(count - 1, next)));
        });
        el.addEventListener('blur', () => el.__vizHide());
    }
    el.__vizShow = show;
    el.__vizHide = hide;
}
