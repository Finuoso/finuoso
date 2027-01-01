// A reader sent here by a nudge's button lands with the work already open.
//
// The server decides everything (App\Guidance\Arrival): which row's trigger is
// marked data-guidance-arrival, which section to open, and the note to show.
// This module only acts on it, and acts through the page's own controls, never
// around them:
//
// 1. It presses the marked trigger, so the modal's own show.bs.modal handler
//    reads relatedTarget and fills the form exactly as for a click by hand.
// 2. Once the modal is shown, it moves the note template into the modal body,
//    at the top or just above the section it opens. The note carries the two hidden fields FollowThrough reads
//    after the save, so they sit inside the form and go with its post.
// 3. It opens the named section, scrolls it into view and pulses it once.
// 4. It takes the arrival parameters off the address, so a reload or Back does
//    not open the modal a second time.
//
// The note leaves with the modal. A reader who cancels and then edits a
// different row must not have that save credited to the suggestion.
// See the arrival rule in docs/guidance-framework.md.

export const PARAMS = ['guidance', 'target', 'focus', 'save_for'];

// What each focus opens, looked up inside the opened modal only, so an id a
// different page happens to reuse can never be reached (the page-module rule).
// `press` is a disclosure button clicked while it is still showing; `mark` is
// what gets scrolled to and pulsed; `noteBefore` puts the note directly above
// that block instead of atop the modal body, because scrolling a long modal to
// the section would otherwise carry the note out of view, and the note is the
// one line that says why the reader is looking at it.
export const FOCUSES = {
    charges: { press: '#chargeAdd', mark: '#chargeSection', noteBefore: true },
    insured: { mark: '#scenarioInsured', focus: true },
    closeout: {},
    finish: {},
    // Not from a nudge: the debt Overview's "save for it", which carries no note.
    saving: {},
    cushion: { mark: '#goalCushion', focus: true },
    months: { mark: '#goalMonths', focus: true },
    asset: { press: '#assetAdd', mark: '#assetFields', noteBefore: true },
};

function isShowing(el) {
    return !el.classList.contains('d-none') && !el.closest('.d-none');
}

export function clearArrivalParams(win = window) {
    const url = new URL(win.location.href);
    const had = PARAMS.some((name) => url.searchParams.has(name));
    PARAMS.forEach((name) => url.searchParams.delete(name));

    if (had) {
        win.history.replaceState(win.history.state, '', url.pathname + url.search + url.hash);
    }
}

export function applyFocus(modal, focus) {
    const spec = FOCUSES[focus] ?? {};

    const press = spec.press ? modal.querySelector(spec.press) : null;
    if (press && isShowing(press)) {
        press.click();
    }

    const mark = spec.mark ? modal.querySelector(spec.mark) : null;
    if (!mark) return null;

    mark.scrollIntoView?.({ block: 'center', behavior: 'smooth' });
    if (spec.focus) mark.focus({ preventScroll: true });

    // Restarted rather than added once, so a second arrival in the same
    // document (a test, or a page that re-renders) still pulses.
    mark.classList.remove('arrival-pulse');
    void mark.offsetWidth;
    mark.classList.add('arrival-pulse');
    mark.addEventListener('animationend', () => mark.classList.remove('arrival-pulse'), { once: true });

    return mark;
}

export function placeNote(modal, template, focus) {
    const body = modal.querySelector('.modal-body');
    if (!body || !template) return null;

    const note = template.content.firstElementChild.cloneNode(true);
    const spec = FOCUSES[focus] ?? {};
    const anchor = spec.noteBefore && spec.mark ? body.querySelector(spec.mark) : null;

    if (anchor) {
        anchor.before(note);
    } else {
        body.prepend(note);
    }

    return note;
}

/** Wired once from app.js, after every other DOM-ready initialiser has run. */
export function initGuidanceArrival(doc = document, win = window) {
    const trigger = doc.querySelector('[data-guidance-arrival]');

    // A plural arrival marks no trigger and needs nothing here: its strip and
    // highlighted rows are plain server markup. Its parameters still go.
    if (!trigger) {
        clearArrivalParams(win);
        return null;
    }

    const modal = doc.querySelector(trigger.dataset.bsTarget);
    if (!modal) return null;

    const focus = trigger.dataset.guidanceArrival;
    const template = doc.getElementById('guidanceArrivalNote');

    modal.addEventListener('shown.bs.modal', () => {
        const note = placeNote(modal, template, focus);
        applyFocus(modal, focus);

        modal.addEventListener('hidden.bs.modal', () => note?.remove(), { once: true });
    }, { once: true });

    clearArrivalParams(win);
    trigger.click();

    return { trigger, modal };
}
