// Modal scroll lock — stops the page behind an open modal from scrolling on a
// touch device.
//
// Bootstrap already "locks" the page by setting `overflow: hidden` on <body>,
// and on a desktop browser that is the whole story. Mobile Safari ignores it:
// a touch that starts anywhere outside the dialog still pans the document, and
// so does focusing a field, because the on-screen keyboard shrinks the visual
// viewport and the browser scrolls the layout viewport to keep the field in
// sight. Both are visible through the backdrop, and both are worse than
// cosmetic — the dialog is `position: fixed`, so while the document moves
// underneath it Safari hit-tests it against a stale position and taps land on
// whatever control *used* to be under the finger. The reported symptom is a
// form whose fields answer to a spot an inch or two from where they are drawn,
// which un-sticks only once the page happens to be back at the top, and which
// every field you focus knocks out of alignment again.
//
// The fix is the one thing mobile Safari does honour: take <body> out of flow
// with `position: fixed` and offset it by the scroll position it was at, so the
// page cannot move because there is no longer anything to scroll. The page does
// not appear to move at all; it simply stops responding to touch, and the modal
// keeps scrolling on its own because it is a scroll container in its own right.
//
// Applied on every device rather than behind a touch query, because on a
// desktop browser it is not a second behavior — Bootstrap's `overflow: hidden`
// has already taken the scrollbar away and compensated for its width, so the
// page looks and measures exactly as it does today. One code path that can be
// tested in any browser beats two that agree only in theory, and a touch query
// would have missed the touchscreen laptops that report `hover: hover`.

const LOCK_CLASS = 'modal-scroll-lock';

/** Modals currently on screen. Empty means nothing is holding the lock. */
const open = new Set();

/** Where the page was when the lock went on; restored when it comes off. */
let scrollY = 0;
let locked = false;

/**
 * Wire the lock for every current and future modal on the page. Called once
 * from app.js; the listeners are delegated from `document`, so there is nothing
 * to re-run when markup arrives later and no DOM-ready wait.
 */
export function initModalScrollLock() {
    // `show`/`hidden` rather than `shown`/`hide`, so the lock spans the fade in
    // both directions and — the case that matters — a confirm handoff never
    // drops it. Those reopen as a second modal from the first one's
    // `hidden.bs.modal` (see the confirm-handoff rule): the new modal's `show`
    // is dispatched from inside that handler and therefore reaches this
    // listener *before* the closing modal's `hidden` finishes bubbling here, so
    // the set is never empty in between and the page never jumps.
    document.addEventListener('show.bs.modal', (e) => {
        if (e.defaultPrevented) return; // a canceled show never fires `hidden`

        open.add(e.target);
        if (open.size === 1) lock();
    });

    document.addEventListener('hidden.bs.modal', (e) => {
        open.delete(e.target);
        // A modal torn out of the DOM while open never fires `hidden`, and one
        // stale entry here would hold the page locked for the rest of the
        // visit — an unscrollable page with no dialog on it and no way back.
        // Cheap insurance, since the set is never more than a couple deep.
        open.forEach((el) => { if (! el.isConnected) open.delete(el); });

        if (open.size === 0) release();
    });

    // Backstop for the pages that reload themselves from inside an open modal
    // without going through modal-form.js — see `release()` for why leaving the
    // lock on across a navigation is not harmless. Best effort: it depends on
    // the browser re-reading the scroll offset after this handler runs, which
    // `navigate()` does not have to gamble on.
    window.addEventListener('pagehide', release);
}

function lock() {
    scrollY = window.scrollY;
    // The offset is what keeps the page looking untouched: taking <body> out of
    // flow parks it at the top of the viewport, and pulling it back up by the
    // distance already scrolled lands every pixel exactly where it was.
    document.body.style.top = `-${scrollY}px`;
    document.body.classList.add(LOCK_CLASS);
    locked = true;
}

/**
 * Let the page scroll again, back where it was.
 *
 * Exported because a locked page reports `window.scrollY` as 0 — the document
 * genuinely has nothing to scroll — and that zero is what the browser files
 * away as the position to restore. Reloading with the lock still on therefore
 * comes back at the top of the page, losing the very scroll position
 * modal-form.js reloads (rather than following a fragment) in order to keep.
 * Anything that navigates while a modal is open calls this first.
 */
export function releaseModalScrollLock() {
    release();
}

function release() {
    if (!locked) return;
    locked = false;
    open.clear();

    document.body.classList.remove(LOCK_CLASS);
    document.body.style.top = '';
    // `behavior: 'instant'`, explicitly: Bootstrap's reboot sets
    // `scroll-behavior: smooth` on the root, and a plain scrollTo() inherits it
    // — so putting the page back would *animate* from the top, sliding the
    // whole document past the reader every time a modal closed. This is a
    // restoration, not a journey.
    window.scrollTo({ top: scrollY, left: 0, behavior: 'instant' });
}
