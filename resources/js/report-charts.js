// Chart primitives for the budget report: an arc gauge, a diverging column
// chart, horizontal stacked year bars with a filtering legend, and vertical
// year bars with hatched fills. Page-agnostic — budget-report.js does the
// wiring. Every color is written as a CSS custom property (var(--viz-…)), so
// a theme flip restyles a live chart without a re-render, the insurance
// chart's model. Heights are constants that must stay in step with the
// .report-chart min-heights in app.scss (the reservation pattern).

import { compactMoney, niceScale, svgEl } from './viz';

const GAUGE_HEIGHT = 150;
const COLUMNS_HEIGHT = 180;
const YEAR_BARS_HEIGHT = 260;

let patternSeq = 0;

// The __vizSpec + ResizeObserver idiom from insurance-chart.js: keep the last
// spec on the element and redraw when its width actually changes.
function mount(el, spec, draw) {
    el.__vizSpec = spec;
    el.__vizDraw = draw;
    if (!el.__vizObserver) {
        el.__vizObserver = new ResizeObserver(() => {
            if (el.clientWidth !== el.__vizWidth) el.__vizDraw(el, el.__vizSpec);
        });
        el.__vizObserver.observe(el);
    }
    draw(el, spec);
}

function measure(el) {
    el.__vizWidth = el.clientWidth;
    // Floor guards a zero-width measurement (hidden container), not a design
    // minimum — .viz-chart svg { max-width: 100% } is the safety net.
    return Math.max(el.clientWidth || 640, 240);
}

// One floating tooltip per chart, rebuilt each draw. Marks are their own hit
// targets; rows are textContent only (labels are data, never markup).
function makeTooltip(el, width) {
    const tooltip = document.createElement('div');
    tooltip.className = 'viz-tooltip';
    tooltip.hidden = true;
    el.appendChild(tooltip);

    return {
        show(px, py, header, rows) {
            tooltip.replaceChildren();
            const head = document.createElement('div');
            head.className = 'viz-tooltip-year';
            head.textContent = header;
            tooltip.appendChild(head);
            for (const { color, value, label } of rows) {
                const row = document.createElement('div');
                row.className = 'viz-tooltip-row';
                if (color) {
                    const key = document.createElement('span');
                    key.className = 'viz-legend-swatch';
                    key.style.background = color;
                    row.appendChild(key);
                }
                const strong = document.createElement('strong');
                strong.textContent = value;
                row.appendChild(strong);
                if (label) {
                    const span = document.createElement('span');
                    span.className = 'viz-tooltip-label';
                    span.textContent = label;
                    row.appendChild(span);
                }
                tooltip.appendChild(row);
            }
            tooltip.hidden = false;
            const left = Math.max(0, Math.min(px + 12, width - tooltip.offsetWidth));
            tooltip.style.left = `${left}px`;
            tooltip.style.top = `${Math.max(0, py - tooltip.offsetHeight - 10)}px`;
        },
        hide() {
            tooltip.hidden = true;
        },
    };
}

function hoverable(mark, tooltip, buildArgs) {
    mark.addEventListener('pointermove', (e) => {
        const host = mark.ownerSVGElement.parentElement;
        const rect = host.getBoundingClientRect();
        tooltip.show(e.clientX - rect.left, e.clientY - rect.top, ...buildArgs());
    });
    mark.addEventListener('pointerleave', tooltip.hide);
}

const toneColor = (tone) => `var(--viz-${tone})`;

/**
 * Arc gauge: a ~210° dial with status bands, a needle, and an HTML readout
 * below the arc. spec: { value, min?, max, bands: [{from, to, tone}],
 * reference?, format, caption, label }.
 */
export function renderGauge(el, spec) {
    mount(el, spec, drawGauge);
}

function drawGauge(el, spec) {
    const width = measure(el);
    el.replaceChildren();

    const { value, max, bands, format, caption, label } = spec;
    const min = spec.min ?? 0;
    const span = max - min || 1;
    const cx = width / 2;
    const radius = Math.min(width / 2 - 16, 110);
    const cy = GAUGE_HEIGHT - 22;
    const START = 195; // degrees; sweeps clockwise 210° to -15°
    const SWEEP = 210;

    const angle = (v) => {
        const t = Math.max(0, Math.min(1, (v - min) / span));
        return START - SWEEP * t;
    };
    const point = (deg, r) => {
        const rad = (deg * Math.PI) / 180;
        return [cx + r * Math.cos(rad), cy - r * Math.sin(rad)];
    };
    const arcPath = (from, to, r) => {
        const [x1, y1] = point(angle(from), r);
        const [x2, y2] = point(angle(to), r);
        const largeArc = Math.abs(angle(from) - angle(to)) > 180 ? 1 : 0;
        return `M${x1},${y1}A${r},${r} 0 ${largeArc} 1 ${x2},${y2}`;
    };

    const svg = svgEl('svg', { width, height: GAUGE_HEIGHT, viewBox: `0 0 ${width} ${GAUGE_HEIGHT}`, role: 'img' });
    svg.setAttribute('aria-label', `${label}: ${format(value)}`);
    el.appendChild(svg);

    for (const band of bands) {
        const from = Math.max(min, band.from);
        const to = Math.min(max, band.to);
        if (to <= from) continue;
        svg.appendChild(svgEl('path', {
            d: arcPath(from, to, radius),
            fill: 'none',
            stroke: toneColor(band.tone),
            'stroke-width': 12,
            'stroke-linecap': 'butt',
        }));
    }

    // Reference tick across the band (e.g. the budget line the needle is
    // measured against).
    if (spec.reference !== undefined && spec.reference > min && spec.reference < max) {
        const deg = angle(spec.reference);
        const [x1, y1] = point(deg, radius - 10);
        const [x2, y2] = point(deg, radius + 10);
        svg.appendChild(svgEl('line', {
            x1, y1, x2, y2, stroke: 'var(--bs-emphasis-color)', 'stroke-width': 2,
        }));
    }

    const [nx, ny] = point(angle(value), radius - 16);
    svg.appendChild(svgEl('line', {
        x1: cx, y1: cy, x2: nx, y2: ny,
        stroke: 'var(--bs-emphasis-color)', 'stroke-width': 2.5, 'stroke-linecap': 'round',
    }));
    svg.appendChild(svgEl('circle', { cx, cy, r: 5, fill: 'var(--bs-emphasis-color)' }));

    // Domain end labels under the arc's open mouth.
    for (const [v, anchor] of [[min, 'start'], [max, 'end']]) {
        const [tx, ty] = point(angle(v), radius + 4);
        const text = svgEl('text', { class: 'viz-tick', x: tx, y: ty + 14, 'text-anchor': anchor });
        text.textContent = compactMoney.format(v);
        svg.appendChild(text);
    }

    // The big line defaults to the measured figure, but a gauge may lead with a
    // different one (the spend gauge leads with over/under, which is the number
    // the reader came for). aria-label above keeps naming the measured figure.
    //
    // An object splits that line in two: `amount` stays the figure this slot is
    // sized for, and `tail` is the few words giving it meaning — "left for 2026",
    // "mo. avg." — a step down in size and back to normal weight, so the figure
    // still reads first without the words shrinking into the caption below.
    const readout = document.createElement('div');
    readout.className = 'viz-gauge-value';
    const lead = spec.readout ?? format(value);
    if (typeof lead === 'string') {
        readout.textContent = lead;
    } else {
        readout.append(lead.amount);
        const tail = document.createElement('span');
        tail.className = 'viz-gauge-value-tail';
        tail.textContent = ` ${lead.tail}`;
        readout.appendChild(tail);
    }
    el.appendChild(readout);

    const sub = document.createElement('div');
    sub.className = 'viz-gauge-caption';
    sub.textContent = caption;
    el.appendChild(sub);
}

/**
 * Diverging column chart around a bold zero line. spec: { labels,
 * values (null = not tracked, renders nothing), format,
 * tones: {positive, negative}, href?, linkLabel? }.
 *
 * `href(i)` makes each drawn column a real link, so it opens in a new tab and
 * takes focus like any other; a null value draws nothing and links nowhere.
 * `linkLabel` says where it goes, after the column's own figure.
 */
export function renderColumns(el, spec) {
    mount(el, spec, drawColumns);
}

function drawColumns(el, spec) {
    const width = measure(el);
    el.replaceChildren();

    const { labels, values, format, tones } = spec;
    const margin = { top: 10, right: 8, bottom: 24, left: 52 };
    const n = labels.length;
    const present = values.filter((v) => v !== null);
    // The floor guards the all-zero case; percent-scale callers pass their own.
    // A side with no values gets no room and no tick — a "−$1" gridline under a
    // chart of all-positive bars is pure noise.
    const floor = spec.axisFloor ?? 1;
    const hasPos = present.some((v) => v > 0);
    const hasNeg = present.some((v) => v < 0);
    const posTop = hasPos || !hasNeg ? niceScale(Math.max(floor, ...present.map((v) => Math.max(0, v))), 2).top : 0;
    const negTop = hasNeg ? niceScale(Math.max(floor, ...present.map((v) => Math.max(0, -v))), 2).top : 0;
    const plotW = width - margin.left - margin.right;
    const plotH = COLUMNS_HEIGHT - margin.top - margin.bottom;
    const zero = margin.top + plotH * (posTop + negTop > 0 ? posTop / (posTop + negTop) : 1);
    const y = (v) => (v >= 0
        ? zero - (posTop > 0 ? (v / posTop) * (zero - margin.top) : 0)
        : zero + (negTop > 0 ? (-v / negTop) * (margin.top + plotH - zero) : 0));
    const x = (i) => margin.left + (plotW * (i + 0.5)) / n;
    const barW = Math.min(28, (plotW / n) * 0.6);

    const svg = svgEl('svg', {
        width,
        height: COLUMNS_HEIGHT,
        viewBox: `0 0 ${width} ${COLUMNS_HEIGHT}`,
        // An img hides everything inside it from a screen reader, links included.
        role: spec.href ? 'group' : 'img',
    });
    svg.setAttribute('aria-label', spec.label ?? 'Column chart');
    el.appendChild(svg);

    for (const [top, sign] of [[posTop, 1], [negTop, -1]]) {
        if (top <= 0) continue;
        const tick = top * sign;
        svg.appendChild(svgEl('line', {
            class: 'viz-grid', x1: margin.left, x2: margin.left + plotW, y1: y(tick), y2: y(tick),
        }));
        const text = svgEl('text', { class: 'viz-tick', x: margin.left - 8, y: y(tick) + 4, 'text-anchor': 'end' });
        text.textContent = format(tick, true);
        svg.appendChild(text);
    }

    // The bold zero line the columns diverge around.
    svg.appendChild(svgEl('line', {
        class: 'viz-axis', x1: margin.left, x2: margin.left + plotW, y1: zero, y2: zero, 'stroke-width': 2,
    }));

    const step = Math.max(1, Math.ceil(n / 12));
    labels.forEach((label, i) => {
        if (i % step !== 0) return;
        const text = svgEl('text', { class: 'viz-tick', x: x(i), y: COLUMNS_HEIGHT - 8, 'text-anchor': 'middle' });
        text.textContent = label;
        svg.appendChild(text);
    });

    const tooltip = makeTooltip(el, width);
    values.forEach((v, i) => {
        if (v === null) return;
        const top = Math.min(y(v), zero);
        const height = Math.max(2, Math.abs(y(v) - zero));
        const color = toneColor(v >= 0 ? tones.positive : tones.negative);
        const href = spec.href?.(i);
        const column = href ? svgEl('a', { class: 'viz-link', href }) : svg;
        if (href) {
            const figure = [format(v), spec.tooltipLabel].filter(Boolean).join(' ');
            column.setAttribute('aria-label', [`${labels[i]}: ${figure}`, spec.linkLabel].filter(Boolean).join(', '));
            svg.appendChild(column);
        }
        column.appendChild(svgEl('rect', {
            class: 'viz-bar', x: x(i) - barW / 2, y: top, width: barW, height, rx: 2, fill: color,
        }));
        // The hit target is the whole column, far bigger than a short bar, and
        // a link's takes in the label under it, which reads as part of the link.
        const hit = svgEl('rect', {
            class: 'viz-hit',
            x: x(i) - (plotW / n) / 2,
            y: margin.top,
            width: plotW / n,
            height: href ? COLUMNS_HEIGHT - margin.top - 2 : plotH,
            fill: 'transparent',
        });
        hoverable(hit, tooltip, () => [labels[i], [{ color, value: format(v), label: spec.tooltipLabel ?? '' }]]);
        column.appendChild(hit);
    });
}

/**
 * Horizontal stacked bars, one per year. spec: { years, yearLabels?, groups:
 * [{name, slot, values: {year: amount}, categories?: [{name, values}]}],
 * format, legend: element }. Legend entries are buttons: clicking one toggles
 * its group out of the layout and rescales; survivors keep their slot color
 * (color follows the entity). A group carrying `categories` also gets an
 * expand arrow: expanding it swaps its one segment for its categories' own
 * segments, tinted off the group's own color, with no change to the year's
 * total or axis — the categories sum to exactly the group's value by
 * construction (`BudgetReportService::stacked()`), so only the drawn
 * segment list changes, never the scale. An open group's categories are
 * appended into the legend's own inline flow, right after it, rather than a
 * row underneath. Categories are themselves click-to-hide, same as a group,
 * and hiding one shrinks its parent group's total the same way hiding a
 * whole group would. Hiding a group force-closes it and removes its arrow
 * entirely (an expanded, hidden group would show detail for a bar that isn't
 * drawn, and there is nothing left to expand while it's hidden); showing it
 * back brings the arrow back collapsed, not re-expanded — the reader opens
 * it again themselves.
 */
export function renderStackedYears(el, spec) {
    // A fresh render (new section, new payload) resets the filter; resize
    // redraws keep it because they re-enter through __vizDraw with this spec.
    spec.hidden = new Set();
    spec.expanded = new Set();
    // Per-group Set of hidden category names, keyed by group name so the same
    // category name in two groups (e.g. "Other") is tracked independently.
    spec.hiddenCategories = new Map();
    mount(el, spec, drawStackedYears);
}

// A tint of the group's own color, stepped by position so a reader scans an
// expanded group's segments as "shades of Housing" rather than an unrelated
// palette. Anchored on the group's `--viz-s{slot}` rather than new custom
// properties, since a group can carry more categories than there are slots.
function categoryTint(slotVar, index, count) {
    const pct = count > 1 ? 85 - index * (65 / (count - 1)) : 70;
    return `color-mix(in srgb, ${slotVar} ${Math.round(pct)}%, white)`;
}

// A group's own per-year value, minus any of its categories the reader has
// hidden individually. Hiding a category has to reduce the group's total the
// same way hiding a whole group does — both the axis/split computation and
// the collapsed-group bar read through this rather than `group.values`
// directly, so painting and totals can never disagree (the same reasoning
// that keeps credits from making a bar fall short of its own end label).
function effectiveGroupValue(group, year, hiddenCategories) {
    const raw = Number(group.values[year]) || 0;
    const hiddenSet = hiddenCategories.get(group.name);
    if (!hiddenSet?.size || !group.categories?.length) return raw;
    let excluded = 0;
    for (const category of group.categories) {
        if (hiddenSet.has(category.name)) excluded += Number(category.values[year]) || 0;
    }
    return raw - excluded;
}

// The rows actually drawn/stacked for one year: a collapsed group contributes
// its own segment (at its *effective* value, past any hidden categories), an
// expanded one contributes its non-hidden categories' segments in its place —
// computed once and shared by every year row rather than re-derived per row.
function stackedRows(visible, years, expanded, hiddenCategories) {
    return visible.flatMap((group) => {
        if (!expanded.has(group.name) || !group.categories?.length) {
            const values = Object.fromEntries(
                years.map((year) => [year, effectiveGroupValue(group, year, hiddenCategories)]),
            );
            return [{ name: group.name, values, color: `var(--viz-s${group.slot})` }];
        }
        const slotVar = `var(--viz-s${group.slot})`;
        const hiddenSet = hiddenCategories.get(group.name);
        return group.categories
            .filter((category) => !hiddenSet?.has(category.name))
            .map((category, index) => ({
                name: `${group.name} → ${category.name}`,
                values: category.values,
                color: categoryTint(slotVar, index, group.categories.length),
            }));
    });
}

function drawStackedYears(el, spec) {
    const width = measure(el);
    el.replaceChildren();

    const { years, groups, format, legend, hidden, expanded, hiddenCategories } = spec;
    const yearLabels = spec.yearLabels ?? {};
    const visible = groups.filter((g) => !hidden.has(g.name));
    const rows = stackedRows(visible, years, expanded, hiddenCategories);

    // Each side of zero is measured separately. A group total can be negative now
    // that the worksheet stores credits, and the axis has to be scaled to what is
    // actually *drawn* rather than to the net: scaling to the net while the
    // segment loop skipped negatives is what made a bar fall visibly short of its
    // own end label. A group holds one value per year, so it draws on one side
    // only and the two cursors never interleave. Reading through
    // `effectiveGroupValue` (rather than `g.values[year]`) is what keeps a hidden
    // category out of the axis too, not just off the painted bar.
    const split = years.map((year) => {
        let pos = 0;
        let neg = 0;
        for (const g of visible) {
            const v = effectiveGroupValue(g, year, hiddenCategories);
            if (v >= 0) pos += v; else neg -= v;
        }
        return { pos, neg };
    });
    const totals = split.map((s) => s.pos - s.neg);
    const hasNeg = split.some((s) => s.neg > 0);

    const rowH = 24;
    const gap = 10;
    const margin = { top: 6, right: 70, bottom: 26, left: 74 };
    const height = margin.top + years.length * (rowH + gap) + margin.bottom;
    const plotW = width - margin.left - margin.right;
    const { top: xMax, ticks } = niceScale(Math.max(1, ...split.map((s) => s.pos)), 4);
    const negMax = hasNeg ? niceScale(Math.max(1, ...split.map((s) => s.neg)), 2).top : 0;
    const xSpan = xMax + negMax;
    const zeroX = margin.left + (negMax / xSpan) * plotW;
    const x = (v) => zeroX + (v / xSpan) * plotW;

    buildFilterLegend(legend, spec, el);

    const svg = svgEl('svg', { width, height, viewBox: `0 0 ${width} ${height}`, role: 'img' });
    // `ariaLabel` is for a caller whose rows are not years (the health
    // per-person chart stacks people within plans).
    svg.setAttribute('aria-label', spec.ariaLabel ?? `${spec.label ?? 'Totals'} by year, stacked by group`);
    el.appendChild(svg);

    // One tick at the negative extent rather than a mirrored ladder: the two
    // sides are independent nice scales, so mirrored ticks would land off-plot.
    for (const tick of hasNeg ? [...ticks, -negMax] : ticks) {
        if (tick !== 0) {
            svg.appendChild(svgEl('line', {
                class: 'viz-grid', x1: x(tick), x2: x(tick), y1: margin.top, y2: height - margin.bottom,
            }));
        }
        const text = svgEl('text', { class: 'viz-tick', x: x(tick), y: height - margin.bottom + 16, 'text-anchor': 'middle' });
        text.textContent = compactMoney.format(tick);
        svg.appendChild(text);
    }
    svg.appendChild(svgEl('line', {
        class: 'viz-axis', x1: x(0), x2: x(0), y1: margin.top, y2: height - margin.bottom,
    }));

    const tooltip = makeTooltip(el, width);
    years.forEach((year, row) => {
        const top = margin.top + row * (rowH + gap);
        const yearText = svgEl('text', {
            class: 'viz-tick', x: margin.left - 8, y: top + rowH / 2 + 4, 'text-anchor': 'end',
        });
        yearText.textContent = yearLabels[year] ?? String(year);
        svg.appendChild(yearText);

        // One cursor per side of zero. The skip is `=== 0` rather than the old
        // `<= 0`, which dropped credit groups from the paint while still counting
        // them into the total the end label prints.
        let posCursor = 0;
        let negCursor = 0;
        for (const row of rows) {
            const value = Number(row.values[year]) || 0;
            if (value === 0) continue;
            const [from, to] = value > 0
                ? [posCursor, posCursor += value]
                : [negCursor += value, negCursor - value];
            const segX = x(from);
            const segW = x(to) - segX;
            const rect = svgEl('rect', {
                class: 'viz-bar', x: segX, y: top, width: Math.max(segW, 1), height: rowH, rx: 2, fill: row.color,
            });
            hoverable(rect, tooltip, () => [
                yearLabels[year] ?? String(year),
                [{ color: row.color, value: format(value), label: row.name }],
            ]);
            svg.appendChild(rect);
        }

        // One selective direct label per bar: the year's net total, past whichever
        // side runs longer. The net can now legitimately differ from the drawn
        // extent, and that is honest — the credit segment is on the other side of
        // zero where the reader can see where the difference went.
        if (totals[row] !== 0) {
            const endX = split[row].pos > 0 ? x(split[row].pos) : zeroX;
            const total = svgEl('text', {
                class: 'viz-end-label', x: endX + 6, y: top + rowH / 2 + 4,
            });
            total.textContent = compactMoney.format(totals[row]);
            svg.appendChild(total);
        }
    });
}

function buildFilterLegend(target, spec, el) {
    if (!target) return;
    target.replaceChildren();
    target.classList.add('viz-legend');
    for (const group of spec.groups) {
        const off = spec.hidden.has(group.name);
        // A hidden group draws nothing, so there is nothing left to expand —
        // the arrow itself disappears rather than just staying closed.
        // Showing the group back brings the arrow back too, collapsed; the
        // reader re-expands it themselves rather than it reopening on its own.
        const expandable = Boolean(group.categories?.length) && !off;
        const isOpen = expandable && spec.expanded.has(group.name);

        const row = document.createElement('div');
        row.className = 'viz-legend-row';

        const item = document.createElement('button');
        item.type = 'button';
        item.className = `viz-legend-item${off ? ' viz-off' : ''}${isOpen ? ' viz-legend-heading' : ''}`;
        item.setAttribute('aria-pressed', String(!off));
        // An open group draws no bar of its own — its categories stand in its
        // place — so a swatch would key a color the chart never shows. It
        // becomes a bold heading over its categories' entries instead.
        if (!isOpen) {
            const key = document.createElement('span');
            key.className = 'viz-legend-swatch';
            key.style.background = `var(--viz-s${group.slot})`;
            item.appendChild(key);
        }
        item.appendChild(document.createTextNode(group.name));
        item.addEventListener('click', () => {
            if (spec.hidden.has(group.name)) {
                spec.hidden.delete(group.name);
            } else {
                spec.hidden.add(group.name);
                // A hidden group draws nothing, so an open category sub-row
                // left behind would show detail for a bar that isn't there —
                // force it closed rather than leaving the legend and the
                // chart disagreeing. Re-showing the group doesn't reopen it;
                // that's a fresh collapsed state, not restored expand state.
                spec.expanded.delete(group.name);
            }
            drawStackedYears(el, spec);
        });
        row.appendChild(item);

        if (expandable) {
            const toggle = document.createElement('button');
            toggle.type = 'button';
            toggle.className = 'viz-legend-expand collapse-toggle';
            toggle.classList.toggle('collapsed', !isOpen);
            toggle.setAttribute('aria-expanded', String(isOpen));
            toggle.setAttribute('aria-label', isOpen
                ? `Collapse ${group.name} back into one bar`
                : `Break ${group.name} into its categories`);
            toggle.innerHTML = '<span class="when-collapsed">▸</span><span class="when-expanded">◂</span>';
            toggle.addEventListener('click', () => {
                if (spec.expanded.has(group.name)) spec.expanded.delete(group.name);
                else spec.expanded.add(group.name);
                drawStackedYears(el, spec);
            });
            row.appendChild(toggle);
        }

        target.appendChild(row);

        if (isOpen) {
            const slotVar = `var(--viz-s${group.slot})`;
            // Appended straight onto `target`, the same flex-wrap flow the
            // group rows themselves sit in — no wrapper forcing a line break,
            // so a category takes its place in the wrapping list right after
            // its group rather than opening a row underneath it.
            for (const [index, category] of group.categories.entries()) {
                const catOff = spec.hiddenCategories.get(group.name)?.has(category.name) ?? false;
                const sub = document.createElement('button');
                sub.type = 'button';
                sub.className = `viz-legend-item viz-legend-subitem${catOff ? ' viz-off' : ''}`;
                sub.setAttribute('aria-pressed', String(!catOff));
                const subKey = document.createElement('span');
                subKey.className = 'viz-legend-swatch';
                subKey.style.background = categoryTint(slotVar, index, group.categories.length);
                sub.appendChild(subKey);
                sub.appendChild(document.createTextNode(category.name));
                sub.addEventListener('click', () => {
                    if (!spec.hiddenCategories.has(group.name)) {
                        spec.hiddenCategories.set(group.name, new Set());
                    }
                    const set = spec.hiddenCategories.get(group.name);
                    if (set.has(category.name)) set.delete(category.name);
                    else set.add(category.name);
                    drawStackedYears(el, spec);
                });
                target.appendChild(sub);
            }
        }
    }
}

/**
 * Vertical bars, one per labeled entry. spec: { bars: [{label, value, paint,
 * hatch?}], format }. `paint` names a token suffix (past-3, s1, s2); hatch
 * fills with a striped SVG pattern in that color.
 *
 * The one-series form of renderGroupedYearBars: each bar is a slot holding a
 * single mark, which draws exactly the chart this function always drew.
 */
export function renderYearBars(el, spec) {
    const slots = spec.bars.map(({ label, ...mark }) => ({ label, marks: [mark] }));
    mount(el, { ...spec, slots }, drawYearBars);
}

/**
 * Vertical bars grouped side by side under one label per slot. spec: { slots:
 * [{label, marks: [{value, paint, hatch?, name?}]}], format }. A mark's `name`
 * captions its tooltip row, which lists every mark in the slot — the whole
 * point of grouping is reading the categories against each other.
 */
export function renderGroupedYearBars(el, spec) {
    mount(el, spec, drawYearBars);
}

function drawYearBars(el, spec) {
    const width = measure(el);
    el.replaceChildren();

    const { slots, format } = spec;
    const margin = { top: 12, right: 8, bottom: 56, left: 52 };
    const n = slots.length;
    const plotW = width - margin.left - margin.right;
    const plotH = YEAR_BARS_HEIGHT - margin.top - margin.bottom;
    // A category-year can be negative now that the worksheet stores credits, so
    // this diverges around a zero line exactly as drawColumns does — that is the
    // in-repo precedent and the shape is lifted from it. It also retires a
    // pre-existing defect: the old `value > 0 ? … : 2` drew a genuine $0 and a
    // -$400 as the identical 2px stub. A side with no values gets no room and no
    // tick, drawColumns' stated reason. Math.max(1, …) stays on both because
    // niceScale(0) is NaN.
    const present = slots.flatMap((s) => s.marks.map((m) => Number(m.value) || 0));
    const hasNeg = present.some((v) => v < 0);
    const { top: posTop, ticks } = niceScale(Math.max(1, ...present.map((v) => Math.max(0, v))), 4);
    const negTop = hasNeg ? niceScale(Math.max(1, ...present.map((v) => Math.max(0, -v))), 2).top : 0;
    const span = posTop + negTop;
    const baseline = margin.top + plotH * (posTop / span);
    const y = (v) => baseline - (v / span) * plotH;
    const x = (i) => margin.left + (plotW * (i + 0.5)) / n;
    // The slot's group keeps the width a lone bar always had; its marks share
    // it, abutting, so a slot of three reads as one unit per year rather than
    // three bars that happen to be near each other. The 46px cap is per mark,
    // so a single-mark slot is unchanged.
    const markCount = Math.max(1, ...slots.map((s) => s.marks.length));
    const groupW = Math.min(46 * markCount, (plotW / n) * 0.62 * (markCount > 1 ? 1.25 : 1));
    const markW = groupW / markCount;

    const svg = svgEl('svg', { width, height: YEAR_BARS_HEIGHT, viewBox: `0 0 ${width} ${YEAR_BARS_HEIGHT}`, role: 'img' });
    svg.setAttribute('aria-label', spec.label ?? 'Amounts by year');
    el.appendChild(svg);

    const defs = svgEl('defs');
    svg.appendChild(defs);
    const patterns = {};
    const hatchFill = (paint) => {
        if (!patterns[paint]) {
            const id = `viz-hatch-${++patternSeq}`;
            const color = `var(--viz-${paint})`;
            const pattern = svgEl('pattern', {
                id, width: 6, height: 6, patternUnits: 'userSpaceOnUse', patternTransform: 'rotate(45)',
            });
            pattern.appendChild(svgEl('rect', { width: 6, height: 6, fill: color, opacity: 0.22 }));
            pattern.appendChild(svgEl('line', { x1: 0, y1: 0, x2: 0, y2: 6, stroke: color, 'stroke-width': 2.5 }));
            defs.appendChild(pattern);
            patterns[paint] = `url(#${id})`;
        }
        return patterns[paint];
    };

    // The positive side keeps its ladder; the negative side gets a single tick at
    // its extent, drawColumns' treatment. They are two independent nice scales,
    // so mirroring the positive ticks would put gridlines outside the plot.
    const tickValues = hasNeg ? [...ticks, -negTop] : ticks;
    for (const tick of tickValues) {
        if (tick !== 0) {
            svg.appendChild(svgEl('line', {
                class: 'viz-grid', x1: margin.left, x2: margin.left + plotW, y1: y(tick), y2: y(tick),
            }));
        }
        const text = svgEl('text', { class: 'viz-tick', x: margin.left - 8, y: y(tick) + 4, 'text-anchor': 'end' });
        text.textContent = compactMoney.format(tick);
        svg.appendChild(text);
    }
    svg.appendChild(svgEl('line', {
        class: 'viz-axis', x1: margin.left, x2: margin.left + plotW, y1: baseline, y2: baseline,
    }));

    const tooltip = makeTooltip(el, width);
    // Labels sit at the foot of the plot, not at the baseline: with a credit on
    // screen the baseline floats up the chart and they would strike through the
    // bars hanging below it. Identical to the old position whenever nothing is
    // negative, since the baseline is then the plot floor.
    const labelY = margin.top + plotH + 12;
    slots.forEach((slot, i) => {
        const rows = slot.marks.map((mark) => ({
            color: `var(--viz-${mark.paint})`,
            value: format(mark.value),
            label: mark.name,
        }));
        const left = x(i) - (markW * slot.marks.length) / 2;

        slot.marks.forEach((mark, j) => {
            const color = `var(--viz-${mark.paint})`;
            const value = Number(mark.value) || 0;
            const height = Math.max(2, Math.abs(y(value) - baseline));
            const rect = svgEl('rect', {
                class: 'viz-bar',
                x: left + markW * j,
                // A zero bar keeps its stub above the line with the positives, where
                // it has always been.
                y: value >= 0 ? baseline - height : baseline,
                width: markW,
                height,
                rx: 2,
                fill: mark.hatch ? hatchFill(mark.paint) : color,
            });
            // Inline style, not an attribute: .viz-bar's CSS stroke would win over
            // a presentation attribute, and a hatched bar wants its outline in the
            // series color rather than the surface gap.
            if (mark.hatch) rect.style.stroke = color;
            hoverable(rect, tooltip, () => [slot.label, rows]);
            svg.appendChild(rect);
        });

        const text = svgEl('text', {
            class: 'viz-tick',
            x: x(i), y: labelY, 'text-anchor': 'end',
            transform: `rotate(-35 ${x(i)} ${labelY})`,
        });
        text.textContent = slot.label;
        svg.appendChild(text);
    });
}
