// Wires the budget report page's charts to the server-assembled payload.
// Every category figure in the payload is already scaled to the unit chosen in
// the page's View menu (BudgetReportService does the division), so nothing here
// knows about annual-vs-monthly beyond printing the unit label in captions.
//
// The two gauges are the exception: each arrives carrying *all* of its views and
// takes its unit from a select in its own card header, so those two cards are
// redrawn here rather than reloaded. view-prefs.js saves the choice off the same
// change event — this module only draws.

import { fullMoney } from './viz';
import { renderColumns, renderGauge, renderGroupedYearBars, renderStackedYears } from './report-charts';

const MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];

const signedMoney = (v) => (v > 0 ? `+${fullMoney.format(v)}` : fullMoney.format(v));
const percent = (v) => `${Math.round(v * 100)}%`;

// Which section and which category you were reading is a property of the reading
// session, not of the account. The year selector at the top of this page is a full
// reload, so without this both <select>s snap back to the server's default on every
// year move — and comparing one category across years is precisely what the year
// arrows are for, which made the reset land on the page's main use.
//
// localStorage rather than a ViewPreference key, against that rule's grain, for two
// reasons. The registry is typed by its default — a bool declares a toggle, an enum
// case declares a choice whose class is the whitelist — and a category id is neither;
// it is an arbitrary integer whose valid set is per user and changes as categories
// come and go. And this is "where I was looking", the same class of thing as
// <x-grid-zoom>'s level rather than a display preference worth following between
// browsers.
//
// The restore is guarded on the option actually being in the list, so a remembered
// category that has since been deleted — or one belonging to another account sharing
// the browser — falls back to the server's choice instead of selecting nothing and
// drawing an empty chart. That guard is why the stored value is never trusted enough
// to be assigned before it is checked, the grid-zoom.js storedLevel() pattern.
function rememberSelect(select, key) {
    const stored = localStorage.getItem(key);
    if (stored !== null && [...select.options].some((option) => option.value === stored)) {
        select.value = stored;
    }

    select.addEventListener('change', () => localStorage.setItem(key, select.value));
}

export function initBudgetReport(payload) {
    initGauges(payload.summary);
    initMonthlyDeltas(payload.summary);
    // The calendar year, not the report year: this chart lists every tracked
    // year instead of comparing two, so the bar that is short for being
    // in-progress is always today's.
    initStacked(payload.stacked, payload.calendarYear);
    initCategoryChart(payload.category);
    initSavingsRate(payload.savingsRate);
}

// The two readouts under the spend gauge. The over/under figure leads because it
// is the answer — the difference the reader would otherwise take off the gauge by
// subtracting two numbers — and the actual-vs-budget pair it came from follows as
// the caption. Wording differs per view because the windows differ: the annual
// view measures against a whole year of budget, the monthly one against a month's.
//
// The annual line names what is *left*, since that is how a budget with months
// still to run is read, and flips to naming the overspend once there is one. The
// monthly line is signed instead — `+` is over, the same direction (and the same
// bad) as the over/under column chart beside it — because "left" means nothing
// about an average. Its caption keeps the tracked-month count: that count is the
// divisor, so it is part of the figure rather than trivia. The annual caption
// drops it, having divided by nothing.
//
// Unless a finished month was never tracked. "Left for 2026" would then count
// that month as one with nothing spent, so the server measures against the
// tracked months' budget instead and both lines say how many that is.
export function spendGaugeText(viewKey, value, reference, spendGauge, year) {
    const { monthsWithData, missingMonths = 0, annualBudget } = spendGauge;

    if (viewKey === 'monthly_average') {
        const months = `${monthsWithData} tracked ${monthsWithData === 1 ? 'month' : 'months'}`;
        // `|| 0` folds -0, which Intl would otherwise print as "-$0.00" — the
        // Money::plain() / round2() convention, applied to copy.
        const delta = Math.round((value - reference) * 100) / 100 || 0;

        return {
            readout: { amount: signedMoney(delta), tail: 'mo. avg.' },
            caption: `${fullMoney.format(value)} of ${fullMoney.format(reference)} for ${months}`,
        };
    }

    const left = Math.round((reference - value) * 100) / 100 || 0;

    if (missingMonths > 0) {
        const months = `${monthsWithData} tracked ${monthsWithData === 1 ? 'month' : 'months'}`;

        return {
            readout: {
                amount: fullMoney.format(Math.abs(left)),
                tail: `${left < 0 ? 'over' : 'under'} budget for ${months}`,
            },
            caption: `${fullMoney.format(value)} of ${fullMoney.format(reference)}, `
                + `from ${fullMoney.format(annualBudget)} budgeted for the year`,
        };
    }

    return {
        readout: {
            amount: fullMoney.format(Math.abs(left)),
            tail: left < 0 ? `over budget for ${year}` : `left for ${year}`,
        },
        caption: `${fullMoney.format(value)} of ${fullMoney.format(reference)} budgeted for the year`,
    };
}

function drawSpendGauge(el, spendGauge, year, viewKey) {
    const view = spendGauge.views[viewKey] ?? spendGauge.views.annual_total;
    const { value, reference } = view;
    const { warnPct, alertPct } = spendGauge;
    const warnAt = reference * (1 + warnPct / 100);
    const alertAt = reference * (1 + alertPct / 100);
    const max = Math.max(value, alertAt) * 1.05;
    const { readout, caption } = spendGaugeText(viewKey, value, reference, spendGauge, year);

    renderGauge(el, {
        value,
        // A year whose expenses net negative — more refunded than spent — is
        // legal now that the worksheet stores credits, and renderGauge's
        // default floor of 0 would pin the needle silently at the left stop.
        // The cash gauge below already does this.
        min: Math.min(0, value),
        max,
        reference,
        // Under the annual view the needle sits low for most of the year and that
        // is the reading: it is a progress dial against twelve months of budget
        // (or the tracked months' share of it, when a finished one is missing),
        // where the monthly view is the pace dial.
        bands: [
            { from: 0, to: reference, tone: 'good' },
            { from: reference, to: warnAt, tone: 'warn' },
            { from: warnAt, to: max, tone: 'bad' },
        ],
        format: (v) => fullMoney.format(v),
        readout,
        caption,
        label: 'Spending vs budget',
    });
}

// Both gauges, and the savings rate, are drawn from a select in their own card header rather than from
// the page's View menu: the payload carries every view, so a change repaints one
// card instead of reloading the page. view-prefs.js saves the choice off the same
// change event — this only draws. The fallback key is for the card rendering
// without its select, which no branch does today but is one @if away.
function wireCardGauge(select, defaultKey, draw) {
    draw(select?.value ?? defaultKey);
    select?.addEventListener('change', () => draw(select.value));
}

function initGauges(summary) {
    const spendEl = document.getElementById('spendGauge');
    if (spendEl && summary?.spendGauge) {
        wireCardGauge(
            document.getElementById('spendGaugeView'),
            'annual_total',
            (viewKey) => drawSpendGauge(spendEl, summary.spendGauge, summary.year, viewKey),
        );
    }

    const cashEl = document.getElementById('cashGauge');
    if (cashEl && summary?.cashGauge) {
        wireCardGauge(
            document.getElementById('cashGaugeView'),
            'year_to_date',
            (viewKey) => drawCashGauge(cashEl, summary.cashGauge, viewKey),
        );
    }
}

// The line under the cash gauge. It names the tracked months because the plan is
// for those months alone, not for every month the calendar has passed.
export function cashGaugeCaption(reference, monthsTracked) {
    const months = `${monthsTracked} tracked ${monthsTracked === 1 ? 'month' : 'months'}`;

    return reference > 0
        ? `planned: ${signedMoney(reference)} for ${months}`
        : `for ${months}; anything above zero is surplus`;
}

// Unlike the spend gauge, the two views here are one reading in two units — both
// figures divide by the same tracked months — so nothing below branches on the
// view beyond which pair it reads.
function drawCashGauge(el, cashGauge, viewKey) {
    const { value, reference } = cashGauge.trackedViews[viewKey] ?? cashGauge.trackedViews.year_to_date;
    const min = Math.min(0, value, reference) * 1.15 - Math.abs(reference || value || 1) * 0.1;
    const max = Math.max(value, reference, 0) * 1.15 + Math.abs(reference || value || 1) * 0.1;
    const bands = reference > 0
        ? [
            { from: min, to: 0, tone: 'bad' },
            { from: 0, to: reference, tone: 'warn' },
            { from: reference, to: max, tone: 'good' },
        ]
        : [
            { from: min, to: 0, tone: 'bad' },
            { from: 0, to: max, tone: 'good' },
        ];

    renderGauge(el, {
        value,
        min,
        max,
        reference: reference > 0 ? reference : undefined,
        bands,
        format: signedMoney,
        caption: cashGaugeCaption(reference, cashGauge.monthsTracked),
        label: 'Net cash flow before transfers',
    });
}

function initMonthlyDeltas(summary) {
    const el = document.getElementById('monthlyDeltaChart');
    if (!el || !summary?.monthly) return;

    const { budgets, actuals } = summary.monthly;
    // Over budget is the positive direction here, and it is the bad one.
    const values = MONTHS.map((_, i) => {
        const actual = actuals[i + 1];
        return actual === null || actual === undefined ? null : Math.round((actual - budgets[i + 1]) * 100) / 100;
    });

    renderColumns(el, {
        labels: MONTHS,
        values,
        tones: { positive: 'bad', negative: 'good' },
        format: signedMoney,
        tooltipLabel: 'vs budget',
        label: 'Monthly spending over or under budget',
        // Only a tracked month is drawn, so only one Month in Review can open.
        href: el.dataset.monthUrl ? (i) => `${el.dataset.monthUrl}?month=${i + 1}` : undefined,
        linkLabel: 'open Month in Review',
    });
}

function initStacked(stacked, currentYear) {
    const el = document.getElementById('stackedChart');
    const legend = document.getElementById('stackedLegend');
    const select = document.getElementById('stackedSection');

    // Above the guard: the picker renders in the card header even when there are
    // no tracked years to chart, so it is still worth remembering on a page whose
    // chart is an empty state.
    if (select) rememberSelect(select, 'finuoso-report-section');

    if (!el || !stacked) return;

    // The in-progress year's bar is honest but shorter — say so on its label.
    const yearLabels = {};
    if (currentYear && stacked.years.includes(currentYear)) {
        yearLabels[currentYear] = `${currentYear} (YTD)`;
    }

    const draw = () => {
        const section = stacked.sections[select?.value ?? 1];
        if (!section) return;
        renderStackedYears(el, {
            years: stacked.years,
            yearLabels,
            groups: section.groups,
            legend,
            format: (v) => fullMoney.format(v),
            label: section.heading,
        });
    };

    select?.addEventListener('change', draw);
    draw();
}

// ---- Category by Year: 1 + n cards, each 1 + n categories ------------------
//
// A card is a list of category ids and the page is a list of cards, so "another
// chart" and "another category in this chart" are one model at two depths. The
// whole arrangement is remembered under one key, for the rememberSelect reasons
// above (where I was reading, keyed by ids no typed registry can declare). The
// single-category key it replaces is read once as a fallback so a reader's last
// category survives the upgrade.

export const CATEGORY_CARDS_KEY = 'finuoso-report-category-cards';
const LEGACY_CATEGORY_KEY = 'finuoso-report-category';
// Six is two rows of three. Four categories is where a slot of nine year
// groups stops being readable in a third-width card.
export const MAX_CATEGORY_CARDS = 6;
export const MAX_CATEGORIES_PER_CARD = 4;
const SERIES_PAINTS = ['s1', 's2', 's3', 's4'];

/**
 * The cards to open on. Every stored id is checked against the ids the page
 * actually offers — a deleted category, or another account's in the same
 * browser, must fall back rather than draw an empty card — and the limits are
 * applied here too, since storage is not ours to trust.
 */
export function restoreCards(stored, legacy, validIds, fallbackId) {
    const valid = new Set(validIds.map(String));
    let cards = [];
    try {
        const parsed = JSON.parse(stored ?? 'null');
        if (Array.isArray(parsed)) {
            cards = parsed
                .filter(Array.isArray)
                .map((ids) => [...new Set(ids.map(String))].filter((id) => valid.has(id)).slice(0, MAX_CATEGORIES_PER_CARD))
                .filter((ids) => ids.length > 0)
                .slice(0, MAX_CATEGORY_CARDS);
        }
    } catch {
        cards = [];
    }
    if (cards.length > 0) return cards;

    for (const id of [legacy, fallbackId]) {
        if (id !== null && id !== undefined && valid.has(String(id))) return [[String(id)]];
    }

    return [];
}

/**
 * Fold a category the address asked for (`?category=`, the Category Detail
 * report's "Compare on the Summary") into the reader's restored cards. Already
 * on a card: nothing moves, and that card is the one to scroll to. Otherwise it
 * opens a new first card, and past the limit the last card gives way — the
 * reader asked for this one, and the restored set is only where they were.
 * An id the page does not offer is ignored, the restoreCards() rule.
 *
 * @returns {{ cards: string[][], index: number|null }} index of the card showing it
 */
export function mergeRequested(cards, requestedId, validIds) {
    if (requestedId === null || requestedId === undefined) return { cards, index: null };
    const id = String(requestedId);
    if (!validIds.map(String).includes(id)) return { cards, index: null };

    const at = cards.findIndex((ids) => ids.includes(id));
    if (at !== -1) return { cards, index: at };

    return { cards: [[id], ...cards].slice(0, MAX_CATEGORY_CARDS), index: 0 };
}

/** `?category=` on the address the page was opened at, or null. */
function requestedFromAddress() {
    try {
        return new URLSearchParams(window.location.search).get('category');
    } catch {
        return null;
    }
}

/**
 * Scroll a section to sit just under whatever is pinned at the top — the
 * navbar and, on the report, the sticky year band — measured rather than
 * assumed, the sticky-head.js reason. Called after the charts are drawn, since
 * a fragment scroll lands before they have any height.
 *
 * The band is measured where it *pins* (its sticky `top` plus its height), not
 * where it sits now: at load it is still in flow, lower down the page. And the
 * answer goes into the section's own scroll-margin rather than a computed
 * scrollTo, because the browser's fragment scroll for `#category-by-year` can
 * land after this runs — written as the margin, both scrolls agree. Measured
 * in a real browser: a scrollTo alone left the heading 40px under the band.
 */
function scrollUnderPinned(el) {
    const band = document.querySelector('.sticky-year-nav');
    const navbar = document.querySelector('.navbar.fixed-top');
    const pinned = band
        ? (parseFloat(getComputedStyle(band).top) || 0) + band.offsetHeight
        : (navbar?.getBoundingClientRect().bottom ?? 0);
    el.style.scrollMarginTop = `${Math.ceil(pinned) + 8}px`;
    el.scrollIntoView?.({ block: 'start', behavior: 'instant' });
}

/**
 * The chart's slots for one card. One category keeps the chart it always was —
 * color is the *year*, past years in the gray ramp, the vantage year in s1 and
 * next year's budget in s2. Two or more flip that: color is the *category*, in
 * picker order, and the years become the groups the bars sit side by side in.
 * Hatching means budget in both.
 */
export function buildSlots(category, ids) {
    const entries = ids.map((id) => category.categories[id]).filter(Boolean);
    if (entries.length === 0) return [];

    // The report's vantage year, which is the calendar year only until the
    // reader moves the selector — hence the pair below is Budget/Actual for
    // any other year, since a finished year has no "to date" about it.
    const { year, calendarYear, nextBudgetYear, pastYears } = category;
    const pastCount = pastYears.length;
    const single = entries.length === 1;
    const seriesPaint = (i) => SERIES_PAINTS[i % SERIES_PAINTS.length];
    const marks = (value, paint, hatch = false) => entries
        .map((entry, i) => ({ value: value(entry), paint: single ? paint : seriesPaint(i), hatch, name: entry.name }))
        // A category with no budget next year has no mark in that slot, rather
        // than a $0 stub claiming one.
        .filter((mark) => mark.value !== null);

    const slots = pastYears.map((py, i) => {
        // Shade by absolute distance from the most recent past year, not by
        // position within however many past years happen to be on screen —
        // proportional spread put the lightest, faintest step on screen for
        // any two-year-old category and made the ramp abrupt for a small
        // past-year count. 1 year back is always the darkest step; the
        // ramp reaches the lightest step only 6+ years back, and further
        // years clamp there rather than running out of steps.
        const shade = Math.max(1, 7 - (pastCount - i));
        // A past bar can be the calendar year itself — only from a future
        // vantage, and that one is still in progress.
        const label = py === calendarYear ? `${py} YTD` : String(py);
        return { label, marks: marks((e) => e.actuals[py] ?? 0, `past-${shade}`) };
    });
    slots.push({ label: `${year} Budget`, marks: marks((e) => e.currentBudget, 's1', true) });
    slots.push({ label: `${year} ${year === calendarYear ? 'YTD' : 'Actual'}`, marks: marks((e) => e.currentActual, 's1') });
    if (nextBudgetYear) {
        const next = { label: `${nextBudgetYear} Budget`, marks: marks((e) => e.nextBudget, 's2', true) };
        if (next.marks.length > 0) slots.push(next);
    }

    return slots;
}

/** The row's column classes for a card count: one wide, then two, then three. */
export function rowColsFor(count) {
    if (count <= 1) return ['row-cols-1'];
    if (count === 2) return ['row-cols-1', 'row-cols-md-2'];
    return ['row-cols-1', 'row-cols-md-2', 'row-cols-xl-3'];
}

export function initCategoryChart(category) {
    const row = document.getElementById('categoryCharts');
    const cardTemplate = document.getElementById('categoryChartTemplate');
    const pickerTemplate = document.getElementById('categoryPickerTemplate');
    const addCard = document.getElementById('addCategoryChart');
    if (!row || !category || !cardTemplate || !pickerTemplate) return;

    const validIds = [...pickerTemplate.content.querySelectorAll('option')].map((o) => o.value);
    let stored = null;
    let legacy = null;
    try {
        stored = localStorage.getItem(CATEGORY_CARDS_KEY);
        legacy = localStorage.getItem(LEGACY_CATEGORY_KEY);
    } catch {
        // Storage refused (private window, blocked site data): open on the default.
    }
    let cards = restoreCards(stored, legacy, validIds, category.defaultId);
    // A user with no categories at all: leave the server's (empty) card alone.
    if (cards.length === 0) return;
    // The server passes the id it was asked for; a static copy of the page was
    // rendered without one and serves itself for any query, so the address is
    // read here too.
    const requested = mergeRequested(cards, category.requestedId ?? requestedFromAddress(), validIds);
    cards = requested.cards;

    const save = () => {
        try {
            localStorage.setItem(CATEGORY_CARDS_KEY, JSON.stringify(cards));
            localStorage.removeItem(LEGACY_CATEGORY_KEY);
        } catch {
            // Remembering is a convenience; the page works without it.
        }
    };

    // The busiest category not already somewhere on the page, so a new chart
    // or a new series opens on something worth reading rather than a repeat.
    const suggest = () => {
        const shown = new Set(cards.flat());
        const ranked = [...(category.rankedIds ?? []).map(String), ...validIds];
        return ranked.find((id) => validIds.includes(id) && !shown.has(id)) ?? validIds[0];
    };

    const render = () => {
        row.replaceChildren();
        row.classList.remove('row-cols-1', 'row-cols-md-2', 'row-cols-xl-3');
        row.classList.add(...rowColsFor(cards.length));

        cards.forEach((ids, c) => {
            const card = cardTemplate.content.firstElementChild.cloneNode(true);
            const pickers = card.querySelector('.category-chart-pickers');
            pickers.replaceChildren();

            ids.forEach((id, s) => {
                const picker = pickerTemplate.content.firstElementChild.cloneNode(true);
                const select = picker.querySelector('select');
                select.value = id;
                select.addEventListener('change', () => {
                    cards[c][s] = select.value;
                    // Picking a category the card already shows merges the two
                    // series rather than drawing one category twice.
                    cards[c] = [...new Set(cards[c])];
                    save();
                    render();
                });
                if (ids.length > 1) {
                    const swatch = picker.querySelector('.category-chart-swatch');
                    swatch.hidden = false;
                    swatch.style.background = `var(--viz-${SERIES_PAINTS[s % SERIES_PAINTS.length]})`;
                    const drop = picker.querySelector('.category-chart-drop');
                    drop.hidden = false;
                    drop.addEventListener('click', () => {
                        cards[c].splice(s, 1);
                        save();
                        render();
                    });
                }
                pickers.appendChild(picker);
            });

            // The card's first category, read in full on its own page.
            const detail = card.querySelector('.category-chart-detail');
            if (detail && row.dataset.detailUrl) {
                detail.href = `${row.dataset.detailUrl}/${encodeURIComponent(ids[0])}`;
                detail.title = `${category.categories[ids[0]]?.name ?? 'This category'} month by month`;
            }

            const add = card.querySelector('.category-chart-add');
            add.disabled = ids.length >= MAX_CATEGORIES_PER_CARD;
            add.addEventListener('click', () => {
                cards[c].push(suggest());
                save();
                render();
            });

            const remove = card.querySelector('.category-chart-remove');
            remove.hidden = cards.length <= 1;
            remove.addEventListener('click', () => {
                cards.splice(c, 1);
                save();
                render();
            });

            row.appendChild(card);

            // Drawn after insertion, so the chart measures its real column width.
            const entries = ids.map((id) => category.categories[id]).filter(Boolean);
            renderGroupedYearBars(card.querySelector('.category-chart'), {
                slots: buildSlots(category, ids),
                format: (v) => fullMoney.format(v),
                label: `${entries.map((e) => e.name).join(', ')} by year`,
            });
        });

        if (addCard) addCard.disabled = cards.length >= MAX_CATEGORY_CARDS;
    };

    addCard?.addEventListener('click', () => {
        cards.push([suggest()]);
        save();
        render();
    });

    render();

    if (requested.index !== null) {
        save();
        const section = document.getElementById('category-by-year');
        if (section) scrollUnderPinned(section);
    }
}

/**
 * The Category Detail report's one chart: its line's Category by Year card,
 * drawn by the same slots the Summary uses, so the two can never draw one
 * line two ways.
 */
export function initCategoryReport(history) {
    const el = document.getElementById('categoryReportChart');
    if (!el || !history) return;

    const ids = Object.keys(history.categories ?? {});
    if (ids.length === 0) return;

    renderGroupedYearBars(el, {
        slots: buildSlots(history, ids),
        format: (v) => fullMoney.format(v),
        label: `${history.categories[ids[0]].name} by year`,
    });
}

/** One basis of the savings rate (App\Enums\SavingsRateBasis): its figures, and what they are a share of. */
export function savingsRateView({ rates, afterTax }, basis) {
    return basis === 'after_tax' && afterTax
        ? { rates: afterTax, of: 'income after tax' }
        : { rates, of: 'income' };
}

function initSavingsRate(savingsRate) {
    const el = document.getElementById('savingsRateChart');
    if (!el || !savingsRate || savingsRate.years.length === 0) return;

    const of = document.getElementById('savingsRateOf');

    // No select means no line is marked as paycheck tax, and one rate to draw.
    wireCardGauge(document.getElementById('savingsRateBasis'), 'before_tax', (basis) => {
        const { rates, of: share } = savingsRateView(savingsRate, basis);
        if (of) of.textContent = share;

        renderColumns(el, {
            labels: savingsRate.years.map(String),
            values: rates,
            tones: { positive: 'good', negative: 'bad' },
            axisFloor: 0.05,
            format: percent,
            tooltipLabel: `of ${share} kept`,
            label: 'Savings rate by year',
        });
    });
}
