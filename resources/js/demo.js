// Demo mode: the app rendered as a static snapshot with no server behind it,
// flagged by `data-demo` on <body> (config `finuoso.demo.snapshot`). Reads and
// writes through apiFetch are answered in resources/js/api.js; this module makes
// sure the reader is never invited to change anything in the first place. The
// one exception is the dashboard's edit mode: moving and removing widgets is
// answered in the browser and lasts until a reload (LOCAL_LISTS below, and
// DEMO_LOCAL_WRITES in api.js).
//
// Refusing a save is not enough on its own: by the time it is refused the
// reader has already typed, ticked or dragged, and the page shows a change that
// never happened. So every control that would write is **locked before it can
// be touched**, and the refusal stays only as a backstop. Three things here are
// deliberate.
//
// The lock is **by default, with exceptions**, rather than a list of what to
// lock: a field added to the app later is locked without anyone remembering
// this module. The exceptions are the controls that explore rather than write —
// anything in a GET form (filters, pickers), a range slider (the analysis
// curves compose in the browser), the view toggles and grid zoom, the chart
// pickers on the budget report and the health Overview (they navigate, redraw
// from data already on the page, or fetch a view the snapshot wrote), and
// anything carrying `data-demo-live`.
//
// Text fields go **readonly, not disabled**, so the worksheet and planner grids
// keep their ordinary look; a page of grayed cells reads as broken, which is
// the opposite of a showcase. Everything readonly cannot express — a select, a
// checkbox, a submit button — is disabled.
//
// A suggestion's action button ("Add it", "Close it out") is disabled rather
// than hidden: the next step Finuoso offers is part of what the demo shows. It
// writes from a click instead of a submit, so it is named in lockKind(), and
// locking it is what keeps its confirm dialog shut. A line under it says why,
// in the page rather than in a tooltip, which a disabled button may never show
// and a phone cannot.
//
// It is **enforced, not applied once**: pages fill their modals as they open,
// build rows in script (split rows, the Next Steps widget) and toggle `disabled`
// on their own buttons (the retirement model's Save follows its pending state).
// A MutationObserver relocks whatever appears or is unlocked, so no page has to
// know the demo exists.

import { isDemo, DEMO_WRITE_MESSAGE } from './api';

export const DEMO_LOCK_NOTE = 'Demo: editing is turned off.';

const FIELDS = 'input, select, textarea, button';
const LIVE = [
    '[type="range"]', '[data-view-pref]', '[data-grid-zoom]', '[data-grid-zoom-step]', '[data-grid-zoom-fit]',
    '#simulationCourse',
    // The budget report: the report and Category Detail pickers only navigate,
    // and the section and category pickers redraw from the payload the page
    // was rendered with.
    '#reportSelect', '#categoryReportPicker', '#stackedSection', '.category-chart-select',
    // The health Overview: the break-even curve's views (answered from files
    // the snapshot wrote) and the pickers that redraw a chart already drawn.
    '#healthCurveDriver', '#healthCurveService', '#healthCurveBearer', '#healthCurveBase',
    '#healthPeopleLevel', '#healthOutlayLevel', '#healthOutlayYears', '#healthScenarioLevel',
    '[data-tier-picker] select',
    '[data-demo-live]',
].join(', ');
// The one type="button" that writes: see guidance-cta.blade.php.
const ACTION = '[data-guidance-act]';
const TEXT_TYPES = new Set(['text', 'search', 'email', 'number', 'tel', 'url', 'password', 'date', 'month', 'week', 'time', 'datetime-local']);

function isGetForm(form) {
    return form instanceof HTMLFormElement && form.method.toLowerCase() === 'get';
}

/**
 * How a control is locked: 'readonly', 'disabled', or null for one left alone.
 */
export function lockKind(el) {
    if (el.matches(LIVE) || el.closest('[data-demo-live]')) return null;
    if (el.matches(ACTION)) return 'disabled';

    const form = el.form ?? el.closest('form');
    if (isGetForm(form)) return null;

    if (el instanceof HTMLButtonElement) {
        // Any other button only writes by submitting; one that opens a modal or
        // moves a carousel is left alone.
        return el.type === 'submit' && form ? 'disabled' : null;
    }
    if (el instanceof HTMLInputElement) {
        if (el.type === 'hidden') return null;
        if (el.type === 'submit' || el.type === 'image') return form ? 'disabled' : null;
        return TEXT_TYPES.has(el.type) ? 'readonly' : 'disabled';
    }
    if (el instanceof HTMLTextAreaElement) return 'readonly';

    return 'disabled'; // select
}

function lockOne(el) {
    const kind = lockKind(el);
    if (kind === 'readonly' && !el.readOnly) el.readOnly = true;
    if (kind === 'disabled' && !el.disabled) el.disabled = true;
    if (kind === null) return;
    if (el.matches(ACTION)) noteAction(el);
    else noteModal(el);
}

function lockNote(className) {
    const note = document.createElement('span');
    note.className = `demo-lock-note small ${className}`;
    note.textContent = DEMO_LOCK_NOTE;

    return note;
}

/** One line in the footer of any dialog whose form was locked. */
function noteModal(el) {
    const footer = el.closest('.modal')?.querySelector('.modal-footer');
    if (!footer || footer.querySelector('.demo-lock-note')) return;

    footer.prepend(lockNote('text-body-secondary me-auto'));
}

let actionNotes = 0;

/**
 * The same line under a suggestion's action, last in its row so the button and
 * the link stay side by side, and named as the button's description so a screen
 * reader gives the reason with it.
 */
function noteAction(el) {
    const row = el.parentElement;
    if (!row) return;

    let note = row.querySelector(':scope > .demo-lock-note');
    if (!note) {
        note = lockNote('demo-action-note');
        note.id = `demo-action-note-${++actionNotes}`;
        row.append(note);
    }
    if (el.getAttribute('aria-describedby') !== note.id) el.setAttribute('aria-describedby', note.id);
}

export function lockFields(root = document) {
    if (root instanceof Element && root.matches(FIELDS)) lockOne(root);
    root.querySelectorAll?.(FIELDS).forEach(lockOne);
}

/**
 * Locks the page now and keeps it locked. Returns the observer (null on a real
 * page) so a test can disconnect it.
 */
export function initDemoLock(root = document) {
    if (!isDemo()) return null;

    lockFields(root);

    const observer = new MutationObserver((mutations) => {
        for (const mutation of mutations) {
            if (mutation.type === 'attributes') {
                if (mutation.target.matches?.(FIELDS)) lockOne(mutation.target);
                continue;
            }
            mutation.addedNodes.forEach((node) => {
                if (node instanceof Element) lockFields(node);
            });
        }
    });
    observer.observe(root instanceof Document ? root.documentElement : root, {
        subtree: true,
        childList: true,
        attributes: true,
        attributeFilter: ['disabled', 'readonly', 'type', 'method'],
    });

    return observer;
}

/**
 * Stops every non-GET form on a demo page before anything else sees it — the
 * capture phase, so it precedes the confirm and modal-form listeners — and says
 * why instead. With the lock above nothing should get this far; this is the
 * backstop for a write the lock did not foresee. GET forms still navigate.
 */
export function initDemoGuard(notify = (message) => window.showToast?.(message, { variant: 'secondary' })) {
    if (!isDemo()) return false;

    document.addEventListener('submit', (event) => {
        const form = event.target;
        if (!(form instanceof HTMLFormElement) || isGetForm(form)) return;

        event.preventDefault();
        event.stopImmediatePropagation();
        notify(DEMO_WRITE_MESSAGE);
    }, true);

    return true;
}

// Drag lists a demo reader may rearrange for the length of the visit. Each one's
// save must be answered locally in api.js (DEMO_LOCAL_WRITES); otherwise the
// refusal arrives after the row has moved, which is the reason every other list
// is locked.
export const LOCAL_LISTS = '#dashboardGrid';

/**
 * The SortableJS constructor the page scripts are handed on a demo page: every
 * list is created disabled and cannot be re-enabled, since a drag moves the row
 * on screen before its save is ever refused. The exception is a list in
 * LOCAL_LISTS, which behaves as on a real page.
 */
export function demoSortable(Sortable) {
    class DemoSortable extends Sortable {
        constructor(el, options = {}) {
            const local = el instanceof Element && el.matches(LOCAL_LISTS);
            super(el, local ? options : { ...options, disabled: true });
            this.demoLocal = local;
        }

        option(name, value) {
            return name === 'disabled' && value !== undefined && !this.demoLocal
                ? super.option(name, true)
                : super.option(name, value);
        }
    }

    return DemoSortable;
}
