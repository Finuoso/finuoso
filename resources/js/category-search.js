// Category search — a filter box over every category <select>.
//
// A long category list is slow to pick from: the browser's type-ahead only
// jumps to a name's first letters, and only in document order. This opens a
// small panel over the select instead, with a search field and the same list,
// narrowed as you type. The category search rule in docs/frontend-rules.md.
//
// The native <select> stays the real control, and that is the whole design.
// Page scripts write to it directly: the import previews' fanOut sets .value
// and insertCategoryOption adds options; bulk edit, splits and suggestion
// review copy its innerHTML; the ledger row autosaves on its 'change'. So the
// panel replaces nothing. It is drawn from the select's *current* options
// every time it opens, and a pick sets select.value and dispatches 'input' and
// 'change', exactly what a native pick does. Nothing else on the page knows
// the panel exists, and whenever it stays shut the select is simply native.
//
// Markup contract: a select opts in with `data-category-picker`
// (CategorySearchTest checks every category select carries it). Listeners are
// delegated from `document`, so a select added later (a split row) needs no
// wiring.
//
// It stands down — leaves the event alone, so the browser's own dropdown
// opens — when any of these hold, checked at every open:
//   - <body> lacks data-category-search (FINUOSO_CATEGORY_SEARCH=false);
//   - the pointer is touch or pen, or the device's primary pointer is coarse:
//     the phone's own picker beats a list half-hidden by the keyboard;
//   - the select has fewer than MIN_OPTIONS options: nothing to filter;
//   - the select is disabled (the ledger row, while saving), multiple or a
//     listbox;
//   - this tab has tripped the fallback below.
//
// Automatic fallback: anything that throws while the panel opens or runs
// removes it, marks the tab (sessionStorage) so every later open is native,
// and hands the same gesture to select.showPicker(), so the click the reader
// made still opens a list.

export const MIN_OPTIONS = 12;
export const TRIP_KEY = 'finuoso-category-search-off';

/** The panel on screen, or null. One at a time. */
let active = null;
let tripped = false;
let lastPointerType = 'mouse';
let counter = 0;

/** Lowercase, with accents folded, so "cafe" finds "Café". */
export function fold(text) {
    return String(text ?? '').normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase();
}

/**
 * The select's options as a flat list, read fresh: group headers, then the
 * options under each. An option outside any optgroup (a placeholder, Split)
 * has an empty group.
 */
export function readEntries(select) {
    const entries = [];
    for (const child of select.children) {
        if (child.tagName === 'OPTGROUP') {
            entries.push({ type: 'group', label: child.label });
            for (const option of child.children) {
                if (option.tagName === 'OPTION') entries.push(optionEntry(option, child.label));
            }
        } else if (child.tagName === 'OPTION') {
            entries.push(optionEntry(child, ''));
        }
    }

    return entries;
}

function optionEntry(option, group) {
    return { type: 'option', value: option.value, text: option.textContent.trim(), group, disabled: option.disabled };
}

/**
 * What a query leaves. Every word typed must appear in the option's text or its
 * group's label, so "housing" keeps the whole Housing group and "out fuel"
 * narrows to Fuel under Cash Out. A group header stays while any of its
 * options does.
 */
export function filterEntries(entries, query) {
    const words = fold(query).split(/\s+/).filter(Boolean);
    if (words.length === 0) return entries;

    const kept = [];
    let header = null;
    for (const entry of entries) {
        if (entry.type === 'group') {
            header = entry;
            continue;
        }
        const haystack = fold(`${entry.text} ${entry.group}`);
        if (!words.every((word) => haystack.includes(word))) continue;
        if (entry.group !== '' && header && header.label === entry.group) {
            kept.push(header);
            header = null;
        }
        kept.push(entry);
    }

    return kept;
}

function isTripped() {
    if (tripped) return true;
    try {
        return window.sessionStorage.getItem(TRIP_KEY) === '1';
    } catch {
        return false;
    }
}

function trip() {
    tripped = true;
    try {
        window.sessionStorage.setItem(TRIP_KEY, '1');
    } catch {
        // Storage refused (private mode, quota): the in-memory flag still holds
        // for this page, which is the page that failed.
    }
}

function coarsePointer() {
    if (lastPointerType === 'touch' || lastPointerType === 'pen') return true;

    return typeof window.matchMedia === 'function' && window.matchMedia('(pointer: coarse)').matches;
}

/** Whether this select gets the panel, or is left to the browser. */
export function eligible(select) {
    return document.body.hasAttribute('data-category-search')
        && !coarsePointer()
        && !select.disabled
        && !select.multiple
        && select.size <= 1
        && select.options.length >= MIN_OPTIONS
        && !isTripped();
}

function pickerFrom(target) {
    return target instanceof Element ? target.closest('select[data-category-picker]') : null;
}

function onPointerDown(e) {
    lastPointerType = e.pointerType || 'mouse';
}

function onMouseDown(e) {
    if (active && !active.panel.contains(e.target)) {
        const reopening = active.select === e.target;
        close(false);
        if (reopening) {
            // A second click on the select it belongs to shuts the panel, as a
            // second click on a native select shuts its list.
            e.preventDefault();

            return;
        }
    }
    if (e.button !== 0) return;
    const select = pickerFrom(e.target);
    if (!select || !eligible(select)) return;
    e.preventDefault();
    open(select, '');
}

function onKeyDown(e) {
    if (active) return;
    const select = pickerFrom(e.target);
    if (!select || e.target !== select || e.ctrlKey || e.metaKey) return;
    const opens = e.key === 'Enter' || e.key === ' ' || e.key === 'F4'
        || (e.altKey && (e.key === 'ArrowDown' || e.key === 'ArrowUp'));
    const printable = !e.altKey && e.key.length === 1 && e.key !== ' ';
    if (!(opens || printable) || !eligible(select)) return;
    e.preventDefault();
    open(select, printable ? e.key : '');
}

function onScroll(e) {
    if (active && !active.panel.contains(e.target)) close(false);
}

function onResize() {
    if (active) close(false);
}

function onModalHide() {
    if (active) close(false);
}

/** Open the panel over `select`, its filter seeded with `seed`. */
export function open(select, seed = '') {
    try {
        close(false);
        const id = `category-search-${++counter}`;
        const panel = document.createElement('div');
        panel.className = 'dropdown-menu show category-search-panel d-print-none';
        panel.setAttribute('data-category-search-panel', '');

        const input = document.createElement('input');
        input.type = 'search';
        input.className = 'form-control form-control-sm';
        input.placeholder = 'Type to filter…';
        input.autocomplete = 'off';
        input.spellcheck = false;
        input.setAttribute('role', 'combobox');
        input.setAttribute('aria-expanded', 'true');
        input.setAttribute('aria-autocomplete', 'list');
        input.setAttribute('aria-controls', `${id}-list`);
        input.setAttribute('aria-label', 'Filter categories');

        const list = document.createElement('div');
        list.id = `${id}-list`;
        list.className = 'category-search-list';
        list.setAttribute('role', 'listbox');

        panel.append(input, list);
        const modal = select.closest('.modal');
        // Inside a modal, or Bootstrap's focus trap pulls focus straight back.
        (modal ?? document.body).append(panel);

        active = { select, panel, input, list, modal, id, entries: readEntries(select), shown: [], index: -1 };
        place(panel, select);

        input.value = seed;
        render(seed === '');
        input.addEventListener('input', guard(() => render(false)));
        input.addEventListener('keydown', guard(onPanelKey));
        list.addEventListener('mousedown', (e) => e.preventDefault()); // keep focus in the field
        list.addEventListener('click', guard(onListClick));
        list.addEventListener('mousemove', guard(onListHover));
        modal?.addEventListener('hide.bs.modal', onModalHide);

        input.focus({ preventScroll: true });
    } catch (err) {
        fallBack(select, err);
    }
}

/** Shut the panel without choosing anything. */
export function close(refocus = true) {
    if (!active) return;
    const { panel, select, modal } = active;
    active = null;
    modal?.removeEventListener('hide.bs.modal', onModalHide);
    panel.remove();
    if (refocus) select.focus({ preventScroll: true });
}

function fallBack(select, err) {
    try {
        active?.panel.remove();
    } catch {
        // Nothing left to tidy.
    }
    active = null;
    trip();
    console.warn('category-search: using the browser’s own dropdown from now on', err);
    try {
        if (typeof select.showPicker === 'function') select.showPicker();
        else select.focus();
    } catch {
        select.focus();
    }
}

/** A handler that falls back rather than leave a half-working panel. */
function guard(fn) {
    return (e) => {
        if (!active) return;
        const { select } = active;
        try {
            fn(e);
        } catch (err) {
            fallBack(select, err);
        }
    };
}

function place(panel, select) {
    const rect = select.getBoundingClientRect();
    const margin = 8;
    const rem = parseFloat(getComputedStyle(document.documentElement).fontSize) || 16;
    const width = Math.min(Math.max(rect.width, 16 * rem), window.innerWidth - 2 * margin);
    const left = Math.max(margin, Math.min(rect.left, window.innerWidth - width - margin));
    const below = window.innerHeight - rect.bottom - margin;
    const above = rect.top - margin;
    const tallest = 24 * rem;

    panel.style.width = `${width}px`;
    panel.style.left = `${left}px`;
    if (below >= Math.min(tallest, 12 * rem) || below >= above) {
        panel.style.top = `${rect.bottom + 2}px`;
        panel.style.maxHeight = `${Math.max(Math.min(below, tallest), 6 * rem)}px`;
    } else {
        panel.style.bottom = `${window.innerHeight - rect.top + 2}px`;
        panel.style.maxHeight = `${Math.min(above, tallest)}px`;
    }
}

/** Redraw the list for the field's query. On open, start on the current value. */
function render(startOnCurrent) {
    const { list, input, select, entries, id } = active;
    const shown = filterEntries(entries, input.value);
    list.replaceChildren();
    const options = [];
    shown.forEach((entry) => {
        if (entry.type === 'group') {
            const header = document.createElement('div');
            header.className = 'dropdown-header';
            header.setAttribute('role', 'presentation');
            header.textContent = entry.label;
            list.append(header);

            return;
        }
        const item = document.createElement('div');
        item.id = `${id}-o${options.length}`;
        item.className = 'dropdown-item';
        item.setAttribute('role', 'option');
        item.dataset.value = entry.value;
        item.textContent = entry.text;
        if (entry.value === select.value) item.classList.add('current');
        if (entry.disabled) {
            item.classList.add('disabled');
            item.setAttribute('aria-disabled', 'true');
        }
        list.append(item);
        options.push(item);
    });

    if (options.length === 0) {
        const empty = document.createElement('div');
        empty.className = 'dropdown-item-text text-body-secondary';
        empty.textContent = 'No matching category';
        list.append(empty);
    }

    active.shown = options;
    const current = startOnCurrent ? options.findIndex((item) => item.dataset.value === select.value) : -1;
    highlight(current >= 0 ? current : options.findIndex((item) => !item.classList.contains('disabled')));
}

function highlight(index) {
    const { shown, input } = active;
    shown[active.index]?.classList.remove('active');
    shown[active.index]?.setAttribute('aria-selected', 'false');
    active.index = index;
    const item = shown[index];
    if (!item) {
        input.removeAttribute('aria-activedescendant');

        return;
    }
    item.classList.add('active');
    item.setAttribute('aria-selected', 'true');
    input.setAttribute('aria-activedescendant', item.id);
    item.scrollIntoView?.({ block: 'nearest' });
}

function step(direction) {
    const { shown } = active;
    let index = active.index;
    for (let i = 0; i < shown.length; i++) {
        index = (index + direction + shown.length) % shown.length;
        if (!shown[index].classList.contains('disabled')) {
            highlight(index);

            return;
        }
    }
}

function onPanelKey(e) {
    switch (e.key) {
        case 'ArrowDown':
            e.preventDefault();
            step(1);
            break;
        case 'ArrowUp':
            e.preventDefault();
            step(-1);
            break;
        case 'Enter': {
            e.preventDefault();
            const item = active.shown[active.index];
            if (item) pick(item.dataset.value);
            break;
        }
        case 'Escape':
            // Not the modal's Escape: this one only shuts the panel.
            e.preventDefault();
            e.stopPropagation();
            close(true);
            break;
        case 'Tab':
            e.preventDefault();
            close(true);
            break;
        default:
    }
}

function itemFrom(target) {
    const item = target instanceof Element ? target.closest('[role="option"]') : null;

    return item && !item.classList.contains('disabled') ? item : null;
}

function onListClick(e) {
    const item = itemFrom(e.target);
    if (item) pick(item.dataset.value);
}

function onListHover(e) {
    const item = itemFrom(e.target);
    const index = item ? active.shown.indexOf(item) : -1;
    if (index >= 0 && index !== active.index) highlight(index);
}

/**
 * Write the choice to the select as a native pick would. Focus goes back first,
 * because a listener may disable the select (the ledger row, while it saves).
 */
function pick(value) {
    const { select } = active;
    close(true);
    if (select.value === value) return;
    select.value = value;
    select.dispatchEvent(new Event('input', { bubbles: true }));
    select.dispatchEvent(new Event('change', { bubbles: true }));
}

/** Bind once. Returns the unbinding, for tests. */
export function initCategorySearch() {
    document.addEventListener('pointerdown', onPointerDown, true);
    document.addEventListener('mousedown', onMouseDown, true);
    document.addEventListener('keydown', onKeyDown, true);
    document.addEventListener('scroll', onScroll, true);
    window.addEventListener('resize', onResize);

    return () => {
        close(false);
        document.removeEventListener('pointerdown', onPointerDown, true);
        document.removeEventListener('mousedown', onMouseDown, true);
        document.removeEventListener('keydown', onKeyDown, true);
        document.removeEventListener('scroll', onScroll, true);
        window.removeEventListener('resize', onResize);
    };
}
