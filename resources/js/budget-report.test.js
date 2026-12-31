// Category by Year's cards: 1 + n charts, each comparing 1 + n categories,
// remembered between visits. The PHP suite renders the templates this module
// clones and never runs a line of it, so this file is the only cover for how
// many cards there are, what each draws and what survives a reload.

import { afterEach, beforeEach, describe, expect, test, vi } from 'vitest';
import {
    CATEGORY_CARDS_KEY,
    MAX_CATEGORIES_PER_CARD,
    MAX_CATEGORY_CARDS,
    buildSlots,
    cashGaugeCaption,
    initBudgetReport,
    initCategoryChart,
    initCategoryReport,
    mergeRequested,
    restoreCards,
    rowColsFor,
    savingsRateView,
    spendGaugeText,
} from './budget-report';

const picker = `
    <span class="category-chart-picker">
        <span class="category-chart-swatch" hidden></span>
        <select class="category-chart-select">
            <optgroup label="Cash Out · Food">
                <option value="1">Groceries</option>
                <option value="2">Dining</option>
            </optgroup>
            <optgroup label="Cash Out · Auto">
                <option value="3">Fuel</option>
                <option value="4">Repairs</option>
                <option value="5">Tolls</option>
                <option value="6">Parking</option>
                <option value="7">Wash</option>
            </optgroup>
        </select>
        <button type="button" class="category-chart-control category-chart-drop" hidden></button>
    </span>`;

const card = `
    <div class="col category-chart-col">
        <div class="card">
            <div class="card-header">
                <div class="category-chart-pickers">${picker}</div>
                <a class="category-chart-detail" href="#">Details</a>
                <button type="button" class="category-chart-control category-chart-add">+</button>
                <button type="button" class="category-chart-control category-chart-remove" hidden></button>
            </div>
            <div class="card-body"><div class="category-chart"></div></div>
        </div>
    </div>`;

function entry(name, base) {
    return { name, actuals: { 2024: base }, currentBudget: base + 1, currentActual: base + 2, nextBudget: null };
}

function payload() {
    return {
        year: 2025,
        calendarYear: 2025,
        nextBudgetYear: null,
        pastYears: [2024],
        defaultId: 3,
        rankedIds: [3, 1, 2],
        categories: Object.fromEntries(
            ['Groceries', 'Dining', 'Fuel', 'Repairs', 'Tolls', 'Parking', 'Wash'].map((n, i) => [i + 1, entry(n, (i + 1) * 10)]),
        ),
    };
}

const cards = () => [...document.querySelectorAll('#categoryCharts .category-chart-col')];
const stored = () => JSON.parse(localStorage.getItem(CATEGORY_CARDS_KEY));

beforeEach(() => {
    vi.stubGlobal('ResizeObserver', class {
        observe() {}

        disconnect() {}
    });
    localStorage.clear();

    document.body.innerHTML = `
        <div id="category-by-year"><button id="addCategoryChart">Add chart</button></div>
        <div id="categoryCharts" class="row row-cols-1" data-detail-url="/reports/budget/2025/category">${card}</div>
        <template id="categoryChartTemplate">${card}</template>
        <template id="categoryPickerTemplate">${picker}</template>`;
});

afterEach(() => {
    vi.unstubAllGlobals();
    document.body.innerHTML = '';
    localStorage.clear();
});

describe('spendGaugeText', () => {
    const gauge = { monthsWithData: 3, missingMonths: 0, annualBudget: 40632 };

    test('reads against the whole year while every finished month is tracked', () => {
        const { readout, caption } = spendGaugeText('annual_total', 10278, 40632, gauge, 2026);

        expect(`${readout.amount} ${readout.tail}`).toBe('$30,354 left for 2026');
        expect(caption).toBe('$10,278 of $40,632 budgeted for the year');
    });

    test('reads against the tracked months once a finished one is missing', () => {
        const { readout, caption } = spendGaugeText('annual_total', 10278, 10158, { ...gauge, missingMonths: 8 }, 2026);

        expect(`${readout.amount} ${readout.tail}`).toBe('$120 over budget for 3 tracked months');
        expect(caption).toBe('$10,278 of $10,158, from $40,632 budgeted for the year');
    });
});

describe('the cash gauge', () => {
    test('names the plan and the tracked months it covers', () => {
        expect(cashGaugeCaption(1542, 3)).toBe('planned: +$1,542 for 3 tracked months');
        expect(cashGaugeCaption(514, 1)).toBe('planned: +$514 for 1 tracked month');
    });

    test('with no surplus planned, still says which months it covers', () => {
        expect(cashGaugeCaption(0, 3)).toBe('for 3 tracked months; anything above zero is surplus');
    });

    test('draws the net against the plan for the tracked months', () => {
        document.body.innerHTML = '<div id="cashGauge"></div>';
        initBudgetReport({
            summary: {
                year: 2026,
                cashGauge: {
                    trackedViews: { year_to_date: { value: 2322, reference: 1542 } },
                    monthsTracked: 3,
                },
            },
        });

        const gauge = document.getElementById('cashGauge');
        expect(gauge.querySelector('.viz-gauge-value').textContent).toBe('+$2,322');
        expect(gauge.querySelector('.viz-gauge-caption').textContent).toBe('planned: +$1,542 for 3 tracked months');
    });
});

describe('restoreCards', () => {
    const valid = ['1', '2', '3'];

    test('keeps stored cards, dropping unknown ids, duplicates and emptied cards', () => {
        const json = JSON.stringify([['1', '9', '1'], ['9'], [2, 3]]);
        expect(restoreCards(json, null, valid, 1)).toEqual([['1'], ['2', '3']]);
    });

    test('falls back to the legacy single category, then to the default', () => {
        expect(restoreCards(null, '2', valid, 3)).toEqual([['2']]);
        expect(restoreCards('not json', '9', valid, 3)).toEqual([['3']]);
        expect(restoreCards(null, null, [], 3)).toEqual([]);
    });

    test('never restores past the limits', () => {
        const many = Array.from({ length: 9 }, () => ['1', '2', '3']);
        const ids = Array.from({ length: 7 }, (_, i) => String(i + 1));
        const restored = restoreCards(JSON.stringify([ids, ...many]), null, ids, 1);
        expect(restored).toHaveLength(MAX_CATEGORY_CARDS);
        expect(restored[0]).toHaveLength(MAX_CATEGORIES_PER_CARD);
    });
});

describe('mergeRequested', () => {
    const valid = ['1', '2', '3', '4', '5', '6', '7'];

    test('opens a requested category on a new first card', () => {
        expect(mergeRequested([['1'], ['2']], 3, valid)).toEqual({ cards: [['3'], ['1'], ['2']], index: 0 });
    });

    test('leaves the cards alone when one already shows it, and points at that card', () => {
        expect(mergeRequested([['1'], ['2', '3']], '3', valid)).toEqual({ cards: [['1'], ['2', '3']], index: 1 });
    });

    test('drops the last card rather than pass the limit', () => {
        const full = valid.slice(0, MAX_CATEGORY_CARDS).map((id) => [id]);
        const merged = mergeRequested(full, 7, valid);
        expect(merged.cards).toHaveLength(MAX_CATEGORY_CARDS);
        expect(merged.cards[0]).toEqual(['7']);
        expect(merged.cards.flat()).not.toContain(full.at(-1)[0]);
    });

    test('ignores nothing asked for and an id the page does not offer', () => {
        expect(mergeRequested([['1']], null, valid)).toEqual({ cards: [['1']], index: null });
        expect(mergeRequested([['1']], 99, valid)).toEqual({ cards: [['1']], index: null });
    });
});

describe('buildSlots', () => {
    test('one category colors by year, as the chart always has', () => {
        const slots = buildSlots(payload(), ['1']);
        expect(slots.map((s) => s.label)).toEqual(['2024', '2025 Budget', '2025 YTD']);
        expect(slots.map((s) => s.marks[0].paint)).toEqual(['past-6', 's1', 's1']);
    });

    test('several categories color by category, one mark each per year', () => {
        const slots = buildSlots(payload(), ['1', '3']);
        expect(slots.every((s) => s.marks.length === 2)).toBe(true);
        expect(slots[0].marks.map((m) => [m.name, m.paint, m.value])).toEqual([['Groceries', 's1', 10], ['Fuel', 's2', 30]]);
        expect(slots[1].marks.every((m) => m.hatch)).toBe(true);
    });

    test('next year gets a slot only for categories budgeted there', () => {
        const p = { ...payload(), nextBudgetYear: 2026 };
        p.categories[3].nextBudget = 40;
        const slots = buildSlots(p, ['1', '3']);
        expect(slots.at(-1)).toMatchObject({ label: '2026 Budget', marks: [{ name: 'Fuel', value: 40, hatch: true }] });
        expect(buildSlots(p, ['1']).map((s) => s.label)).not.toContain('2026 Budget');
    });
});

test('rowColsFor widens to two then three columns', () => {
    expect(rowColsFor(1)).toEqual(['row-cols-1']);
    expect(rowColsFor(2)).toEqual(['row-cols-1', 'row-cols-md-2']);
    expect(rowColsFor(5)).toEqual(['row-cols-1', 'row-cols-md-2', 'row-cols-xl-3']);
});

describe('the cards', () => {
    test('each card links its first category to its own page', () => {
        localStorage.setItem(CATEGORY_CARDS_KEY, JSON.stringify([['2', '1']]));
        initCategoryChart(payload());
        expect(cards()[0].querySelector('.category-chart-detail').getAttribute('href'))
            .toBe('/reports/budget/2025/category/2');
    });

    test('a requested category joins the remembered cards and is scrolled to under the band', () => {
        const section = document.getElementById('category-by-year');
        section.scrollIntoView = vi.fn();
        // Where the band pins, not where it sits: jsdom has no layout, so give it one.
        const band = document.createElement('div');
        band.className = 'sticky-year-nav';
        band.style.top = '56px';
        Object.defineProperty(band, 'offsetHeight', { value: 72 });
        document.body.prepend(band);
        localStorage.setItem(CATEGORY_CARDS_KEY, JSON.stringify([['1']]));

        initCategoryChart({ ...payload(), requestedId: 5 });

        expect(cards().map((c) => c.querySelector('select').value)).toEqual(['5', '1']);
        expect(stored()).toEqual([['5'], ['1']]);
        expect(section.scrollIntoView).toHaveBeenCalledTimes(1);
        // The margin is what the browser's own fragment scroll also honours.
        expect(section.style.scrollMarginTop).toBe('136px');
    });

    test('a static copy of the page reads the category off its own address', () => {
        const section = document.getElementById('category-by-year');
        section.scrollIntoView = vi.fn();
        window.history.replaceState(null, '', '/reports/budget/2025?category=4');

        initCategoryChart(payload());

        expect(cards().map((c) => c.querySelector('select').value)).toEqual(['4', '3']);
        expect(section.scrollIntoView).toHaveBeenCalledTimes(1);
        window.history.replaceState(null, '', '/');
    });

    test('an address naming a category the page does not offer changes nothing', () => {
        const section = document.getElementById('category-by-year');
        section.scrollIntoView = vi.fn();
        window.history.replaceState(null, '', '/reports/budget/2025?category=99');

        initCategoryChart(payload());

        expect(cards().map((c) => c.querySelector('select').value)).toEqual(['3']);
        expect(section.scrollIntoView).not.toHaveBeenCalled();
        window.history.replaceState(null, '', '/');
    });

    test('with nothing requested the page does not move', () => {
        const section = document.getElementById('category-by-year');
        section.scrollIntoView = vi.fn();
        initCategoryChart(payload());
        expect(section.scrollIntoView).not.toHaveBeenCalled();
        expect(section.style.scrollMarginTop).toBe('');
    });

    test('opens on the default, with no remove button on a lone card', () => {
        initCategoryChart(payload());
        expect(cards()).toHaveLength(1);
        expect(cards()[0].querySelector('select').value).toBe('3');
        expect(cards()[0].querySelector('.category-chart-remove').hidden).toBe(true);
        expect(cards()[0].querySelectorAll('.viz-bar')).toHaveLength(3);
    });

    test('adding a chart opens it on the busiest category not yet shown, and remembers it', () => {
        initCategoryChart(payload());
        document.getElementById('addCategoryChart').click();

        expect(cards().map((c) => c.querySelector('select').value)).toEqual(['3', '1']);
        expect(document.getElementById('categoryCharts').classList.contains('row-cols-md-2')).toBe(true);
        expect(cards().every((c) => !c.querySelector('.category-chart-remove').hidden)).toBe(true);
        expect(stored()).toEqual([['3'], ['1']]);
    });

    test('removing a chart drops it and its remembered entry', () => {
        localStorage.setItem(CATEGORY_CARDS_KEY, JSON.stringify([['1'], ['2'], ['3']]));
        initCategoryChart(payload());
        expect(document.getElementById('categoryCharts').classList.contains('row-cols-xl-3')).toBe(true);

        cards()[1].querySelector('.category-chart-remove').click();
        expect(cards().map((c) => c.querySelector('select').value)).toEqual(['1', '3']);
        expect(stored()).toEqual([['1'], ['3']]);
    });

    test('Add chart disables at the card limit', () => {
        initCategoryChart(payload());
        const add = document.getElementById('addCategoryChart');
        for (let i = 1; i < MAX_CATEGORY_CARDS; i++) add.click();
        expect(cards()).toHaveLength(MAX_CATEGORY_CARDS);
        expect(add.disabled).toBe(true);
    });

    test('a second category turns the card into grouped bars with a legend swatch per picker', () => {
        initCategoryChart(payload());
        cards()[0].querySelector('.category-chart-add').click();

        const pickers = cards()[0].querySelectorAll('.category-chart-picker');
        expect([...pickers].map((p) => p.querySelector('select').value)).toEqual(['3', '1']);
        expect([...pickers].every((p) => !p.querySelector('.category-chart-swatch').hidden)).toBe(true);
        expect(cards()[0].querySelectorAll('.viz-bar')).toHaveLength(6); // 3 slots × 2
        expect(stored()).toEqual([['3', '1']]);

        cards()[0].querySelectorAll('.category-chart-drop')[1].click();
        expect(cards()[0].querySelectorAll('.category-chart-picker')).toHaveLength(1);
        expect(cards()[0].querySelector('.category-chart-swatch').hidden).toBe(true);
    });

    test('a card stops offering another category at the limit', () => {
        initCategoryChart(payload());
        for (let i = 1; i < MAX_CATEGORIES_PER_CARD; i++) cards()[0].querySelector('.category-chart-add').click();
        expect(cards()[0].querySelectorAll('select')).toHaveLength(MAX_CATEGORIES_PER_CARD);
        expect(cards()[0].querySelector('.category-chart-add').disabled).toBe(true);
    });

    test('picking a category the card already shows merges the two', () => {
        localStorage.setItem(CATEGORY_CARDS_KEY, JSON.stringify([['1', '2']]));
        initCategoryChart(payload());
        const second = cards()[0].querySelectorAll('select')[1];
        second.value = '1';
        second.dispatchEvent(new Event('change'));
        expect(stored()).toEqual([['1']]);
    });

    test('restores the legacy single-category choice and retires its key', () => {
        localStorage.setItem('finuoso-report-category', '2');
        initCategoryChart(payload());
        expect(cards()[0].querySelector('select').value).toBe('2');

        cards()[0].querySelector('.category-chart-add').click();
        expect(localStorage.getItem('finuoso-report-category')).toBeNull();
    });
});

describe('initCategoryReport', () => {
    test('draws the one line through the Summary\'s own slots', () => {
        document.body.innerHTML = '<div id="categoryReportChart"></div>';
        const history = { ...payload(), categories: { 3: entry('Fuel', 30) } };

        initCategoryReport(history);

        expect(document.querySelectorAll('#categoryReportChart .viz-bar')).toHaveLength(buildSlots(history, ['3']).length);
    });

    test('does nothing without its chart or a line', () => {
        expect(() => initCategoryReport(payload())).not.toThrow();
        document.body.innerHTML = '<div id="categoryReportChart"></div>';
        initCategoryReport({ ...payload(), categories: {} });
        expect(document.getElementById('categoryReportChart').children).toHaveLength(0);
    });
});

describe('savingsRateView', () => {
    const payload = { years: [2026], rates: [0.3], afterTax: [0.375] };

    test('draws the basis picked and names what it is a share of', () => {
        expect(savingsRateView(payload, 'after_tax')).toEqual({ rates: [0.375], of: 'income after tax' });
        expect(savingsRateView(payload, 'before_tax')).toEqual({ rates: [0.3], of: 'income' });
    });

    test('with no marked tax there is one rate, whatever is asked for', () => {
        expect(savingsRateView({ ...payload, afterTax: null }, 'after_tax')).toEqual({ rates: [0.3], of: 'income' });
    });
});
