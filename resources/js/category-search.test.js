import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';

// The module keeps the open panel and the fallback trip at module scope and
// listens on document, so each test imports a fresh copy and unbinds the last
// one (the grid-zoom and sticky-head tests do the same).
let mod;
let unbind;

const NAMES = {
    'Cash In · Income': ['Paycheck', 'Bonus'],
    'Cash Out · Housing': ['Mortgage', 'Utilities', 'Repairs'],
    'Cash Out · Food': ['Groceries', 'Restaurants', 'Café'],
    'Cash Out · Transportation': ['Fuel', 'Car Insurance', 'Parking', 'Transit'],
};

function selectMarkup({ marker = true, extra = '' } = {}) {
    let id = 0;
    const groups = Object.entries(NAMES).map(([label, names]) => `<optgroup label="${label}">${names
        .map((name) => `<option value="${++id}">${name}</option>`).join('')}</optgroup>`).join('');

    return `<select id="pick" ${marker ? 'data-category-picker' : ''} ${extra}>
        <option value="">— Uncategorized —</option>${groups}</select>`;
}

function mount(html = selectMarkup(), { flag = true } = {}) {
    document.body.innerHTML = html;
    if (flag) document.body.setAttribute('data-category-search', '');
    else document.body.removeAttribute('data-category-search');

    return document.getElementById('pick');
}

function mousedown(el) {
    const e = new MouseEvent('mousedown', { bubbles: true, cancelable: true, button: 0 });
    el.dispatchEvent(e);

    return e;
}

function key(el, k, init = {}) {
    const e = new KeyboardEvent('keydown', { key: k, bubbles: true, cancelable: true, ...init });
    el.dispatchEvent(e);

    return e;
}

function type(text) {
    const input = panel().querySelector('input');
    input.value = text;
    input.dispatchEvent(new Event('input', { bubbles: true }));
}

const panel = () => document.querySelector('[data-category-search-panel]');
const shown = () => [...panel().querySelectorAll('[role="option"]')].map((el) => el.textContent);
const headers = () => [...panel().querySelectorAll('.dropdown-header')].map((el) => el.textContent);

beforeEach(async () => {
    vi.resetModules();
    window.sessionStorage.clear();
    vi.stubGlobal('matchMedia', vi.fn(() => ({ matches: false })));
    mod = await import('./category-search');
    unbind = mod.initCategorySearch();
});

afterEach(() => {
    unbind();
    vi.unstubAllGlobals();
    vi.restoreAllMocks();
    document.body.innerHTML = '';
});

describe('filterEntries', () => {
    const entries = () => {
        const select = mount();

        return mod.readEntries(select);
    };
    const texts = (list) => list.filter((e) => e.type === 'option').map((e) => e.text);

    it('keeps everything for an empty query', () => {
        expect(mod.filterEntries(entries(), '  ')).toHaveLength(entries().length);
    });

    it('matches anywhere in a name, not just its start', () => {
        expect(texts(mod.filterEntries(entries(), 'ance'))).toEqual(['Car Insurance']);
    });

    it('matches a group label, keeping the whole group', () => {
        expect(texts(mod.filterEntries(entries(), 'housing'))).toEqual(['Mortgage', 'Utilities', 'Repairs']);
    });

    it('needs every word, across name and group', () => {
        expect(texts(mod.filterEntries(entries(), 'out fu'))).toEqual(['Fuel']);
        expect(texts(mod.filterEntries(entries(), 'in fu'))).toEqual([]);
    });

    it('folds case and accents', () => {
        expect(texts(mod.filterEntries(entries(), 'CAFE'))).toEqual(['Café']);
    });

    it('keeps a group header only while one of its options survives', () => {
        const kept = mod.filterEntries(entries(), 'groc');
        expect(kept.filter((e) => e.type === 'group').map((e) => e.label)).toEqual(['Cash Out · Food']);
    });
});

describe('opening', () => {
    it('opens on mousedown instead of the native list, from the current options', () => {
        const select = mount();
        const added = document.createElement('option');
        added.value = '99';
        added.textContent = 'Pet Care';
        select.querySelector('optgroup[label="Cash Out · Food"]').append(added);

        const e = mousedown(select);

        expect(e.defaultPrevented).toBe(true);
        expect(panel()).not.toBeNull();
        expect(shown()).toContain('Pet Care');
        expect(document.activeElement).toBe(panel().querySelector('input'));
    });

    it('highlights the current value when it opens', () => {
        const select = mount();
        select.value = '4';
        mousedown(select);

        expect(panel().querySelector('.active').textContent).toBe('Utilities');
        expect(panel().querySelector('.current').textContent).toBe('Utilities');
    });

    it('seeds the filter with a printable key typed on the select', () => {
        const select = mount();
        const e = key(select, 'f');

        expect(e.defaultPrevented).toBe(true);
        expect(panel().querySelector('input').value).toBe('f');
        expect(shown()).toEqual(expect.arrayContaining(['Fuel', 'Café']));
        expect(shown()).not.toContain('Mortgage');
    });

    it('leaves plain arrow keys to the browser', () => {
        const select = mount();
        const e = key(select, 'ArrowDown');

        expect(e.defaultPrevented).toBe(false);
        expect(panel()).toBeNull();
    });

    it('opens inside the modal holding the select', () => {
        mount(`<div class="modal"><div class="modal-dialog">${selectMarkup()}</div></div>`);
        mousedown(document.getElementById('pick'));

        expect(panel().parentElement).toBe(document.querySelector('.modal'));
    });

    it('closes when the select is clicked again', () => {
        const select = mount();
        mousedown(select);
        const e = mousedown(select);

        expect(e.defaultPrevented).toBe(true);
        expect(panel()).toBeNull();
    });
});

describe('stands down', () => {
    const native = (select) => {
        const e = mousedown(select);
        expect(e.defaultPrevented).toBe(false);
        expect(panel()).toBeNull();
    };

    it('when the operator has switched it off', () => native(mount(selectMarkup(), { flag: false })));

    it('on a select without the marker', () => native(mount(selectMarkup({ marker: false }))));

    it('on a coarse pointer', () => {
        vi.stubGlobal('matchMedia', vi.fn(() => ({ matches: true })));
        native(mount());
    });

    it('for a touch tap', () => {
        const select = mount();
        select.dispatchEvent(new PointerEvent('pointerdown', { bubbles: true, pointerType: 'touch' }));
        native(select);
    });

    it('on a disabled select', () => native(mount(selectMarkup({ extra: 'disabled' }))));

    it('on a short list', () => {
        mount(`<select id="pick" data-category-picker>${'<option>x</option>'.repeat(mod.MIN_OPTIONS - 1)}</select>`);
        native(document.getElementById('pick'));
    });
});

describe('picking', () => {
    it('writes the value to the select and fires input and change once', () => {
        const select = mount();
        const changes = vi.fn();
        const inputs = vi.fn();
        select.addEventListener('change', changes);
        select.addEventListener('input', inputs);

        mousedown(select);
        type('fuel');
        key(panel().querySelector('input'), 'Enter');

        expect(select.value).toBe('9');
        expect(changes).toHaveBeenCalledTimes(1);
        expect(inputs).toHaveBeenCalledTimes(1);
        expect(panel()).toBeNull();
        expect(document.activeElement).toBe(select);
    });

    it('moves the highlight with the arrows and picks by click', () => {
        const select = mount();
        mousedown(select);
        type('cash out');
        const input = panel().querySelector('input');
        key(input, 'ArrowDown');
        expect(panel().querySelector('.active').textContent).toBe('Utilities');

        panel().querySelectorAll('[role="option"]')[2].click();
        expect(select.value).toBe('5');
    });

    it('fires nothing when the same value is picked again', () => {
        const select = mount();
        select.value = '4';
        const changes = vi.fn();
        select.addEventListener('change', changes);
        mousedown(select);
        key(panel().querySelector('input'), 'Enter');

        expect(changes).not.toHaveBeenCalled();
    });

    it('closes on Escape without a change, and keeps the Escape from the modal', () => {
        const select = mount();
        const changes = vi.fn();
        const outer = vi.fn();
        select.addEventListener('change', changes);
        mousedown(select);
        document.body.addEventListener('keydown', outer);
        type('fuel');
        key(panel().querySelector('input'), 'Escape');

        expect(panel()).toBeNull();
        expect(changes).not.toHaveBeenCalled();
        expect(outer).not.toHaveBeenCalled();
        expect(select.value).toBe('');
    });

    it('closes on a click elsewhere', () => {
        const select = mount();
        mousedown(select);
        mousedown(document.body);

        expect(panel()).toBeNull();
    });

    it('says so when nothing matches', () => {
        mousedown(mount());
        type('zzz');

        expect(shown()).toEqual([]);
        expect(panel().textContent).toContain('No matching category');
    });

    it('shows a group heading over its options', () => {
        mousedown(mount());
        type('groc');

        expect(headers()).toEqual(['Cash Out · Food']);
    });
});

describe('automatic fallback', () => {
    it('hands the gesture to the native picker and stays native for the tab', () => {
        const select = mount();
        select.showPicker = vi.fn();
        vi.spyOn(console, 'warn').mockImplementation(() => {});
        vi.spyOn(select, 'getBoundingClientRect').mockImplementation(() => { throw new Error('boom'); });

        mousedown(select);

        expect(panel()).toBeNull();
        expect(select.showPicker).toHaveBeenCalledTimes(1);
        expect(window.sessionStorage.getItem(mod.TRIP_KEY)).toBe('1');

        const again = mousedown(select);
        expect(again.defaultPrevented).toBe(false);
    });

    it('honours a trip left by an earlier page in the tab', () => {
        window.sessionStorage.setItem(mod.TRIP_KEY, '1');
        const e = mousedown(mount());

        expect(e.defaultPrevented).toBe(false);
    });

    it('falls back if the panel breaks while open', () => {
        const select = mount();
        select.showPicker = vi.fn();
        vi.spyOn(console, 'warn').mockImplementation(() => {});
        mousedown(select);
        vi.spyOn(select, 'dispatchEvent').mockImplementation(() => { throw new Error('boom'); });
        type('fuel');
        key(panel().querySelector('input'), 'Enter');

        expect(panel()).toBeNull();
        expect(select.showPicker).toHaveBeenCalled();
        expect(window.sessionStorage.getItem(mod.TRIP_KEY)).toBe('1');
    });
});
