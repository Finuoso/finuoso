// Note popovers — read a note without opening the thing that edits it.
//
// A note is written once and read many times, but every note icon in the app
// used to charge the read at the write's price. On the budget planner and the
// insurance needs grid the icon opened a textarea, which you then dismissed
// without typing; on the coverage plans and manage-scenarios cards it was a
// bare `title` attribute, i.e. hover-only, so on a phone the note could not be
// read at all and on a desktop the browser truncated it with no say from us.
//
// So: clicking a note icon that *has* a note opens a dismissible popover
// showing it, carrying an Edit button that goes on to wherever the icon already
// went. An icon with no note is an "Add a note" affordance and is left alone —
// see the empty-text fall-through below, which is what lets a trigger carry the
// opt-in attribute unconditionally.
//
// Markup contract, resolved at click time so nothing has to be re-wired when a
// row is repainted:
//
//   data-note-popover          opts the element in (it must be a <button>)
//   data-note="…"              the text; also read off the nearest ancestor
//                              carrying it, which is how the planner's row
//                              serves its own note button
//   data-note-edit="#someId"   optional: what the Edit button clicks. Absent
//                              means "click me again", so the page's existing
//                              handler opens its own editor and no page script
//                              had to learn about any of this.

/** The trigger whose popover is on screen, or null. One at a time. */
let openTrigger = null;

/**
 * Set while the Edit button re-dispatches a click on a trigger, so the capture
 * handler below lets that one through instead of reopening the popover it is
 * trying to leave.
 */
let passThrough = null;

/** The note a trigger speaks for: its own, else the nearest ancestor's. */
function noteFor(trigger) {
    const own = trigger.dataset.note;
    if (own !== undefined && own !== '') return own;

    return trigger.closest('[data-note]')?.dataset.note ?? '';
}

/**
 * The popover's inner markup, rebuilt on every show. Bootstrap evaluates the
 * `content` option each time, so a note edited since the last look is picked up
 * with no cache to invalidate — which matters on the planner, where the note
 * autosaves and the row is repainted underneath us.
 */
function buildContent(trigger) {
    const wrap = document.createElement('div');

    const body = document.createElement('div');
    body.className = 'note-popover-body';
    // textContent, never innerHTML: this is user-supplied text. It is also what
    // makes `sanitize: false` below safe — nothing here is ever parsed as HTML.
    body.textContent = noteFor(trigger);
    wrap.append(body);

    const actions = document.createElement('div');
    actions.className = 'note-popover-actions';

    const edit = document.createElement('button');
    edit.type = 'button';
    edit.className = 'btn btn-sm btn-outline-primary';
    edit.textContent = 'Edit';
    edit.addEventListener('click', () => editFrom(trigger));
    actions.append(edit);

    wrap.append(actions);

    return wrap;
}

/** Hand off to the editor this note icon already reached. */
function editFrom(trigger) {
    const selector = trigger.dataset.noteEdit;
    const target = selector ? document.querySelector(selector) : trigger;

    close({ restoreFocus: false });

    if (! target) return;

    // Re-clicking the trigger is the no-selector case: the page's own delegated
    // handler is what opens its editor, and it must not be intercepted on the
    // way back out.
    passThrough = target;
    target.click();
    passThrough = null;
}

function popoverFor(trigger) {
    // Bootstrap moves a `title` into the popover *header* at construction, so a
    // trigger that still carried its note there would say it twice. Triggers are
    // named by aria-label instead; this is the backstop.
    trigger.removeAttribute('title');

    return window.bootstrap.Popover.getOrCreateInstance(trigger, {
        // Every grid trigger sits inside a `.table-responsive`, which is
        // `overflow-x: auto` and would clip the popover and stretch its
        // scroller. Body containment also leaves the popover un-scaled inside a
        // <x-grid-zoom>-zoomed grid, since Popper measures through
        // getBoundingClientRect(), which already accounts for CSS `zoom`.
        container: 'body',
        html: true,
        sanitize: false,
        // Not Bootstrap's documented `.popover-dismiss` pattern
        // (`trigger: 'focus'`): a focus-triggered popover cannot hold a button.
        // Pressing Edit blurs the trigger, `focusout` hides and *removes* the
        // popover, and the click never lands on an element that is no longer in
        // the document. Dismissal is ours, below.
        trigger: 'manual',
        placement: 'top',
        fallbackPlacements: ['top', 'bottom', 'right', 'left'],
        customClass: 'note-popover',
        content: () => buildContent(trigger),
    });
}

function open(trigger) {
    close();

    const popover = popoverFor(trigger);
    trigger.setAttribute('aria-expanded', 'true');
    popover.show();
    openTrigger = trigger;

    // Focus the Edit button so the popover is reachable and dismissable from the
    // keyboard the moment it appears. `aria-describedby` is Bootstrap's own
    // public link from a trigger to its tip, set synchronously by show().
    // preventScroll: the button can land near/below the viewport edge and the
    // browser's default focus-scroll would jump the page under the user.
    const tipId = trigger.getAttribute('aria-describedby');
    if (tipId) document.getElementById(tipId)?.querySelector('button')?.focus({ preventScroll: true });
}

function close({ restoreFocus = true } = {}) {
    if (! openTrigger) return;

    const trigger = openTrigger;
    openTrigger = null;
    trigger.setAttribute('aria-expanded', 'false');
    window.bootstrap.Popover.getInstance(trigger)?.hide();

    if (restoreFocus && document.activeElement === document.body) trigger.focus({ preventScroll: true });
}

/**
 * Wire every current and future note icon on the page. Called once from app.js;
 * the listeners are delegated from `document`, so there is nothing to re-run
 * when markup arrives later and no DOM-ready wait.
 */
export function initNotePopovers() {
    // Capture, not bubble — and this is the one deliberate inversion of the
    // convention modal-form.js and modal-scroll-lock.js follow. Both pages that
    // own a note button delegate their own click handler from an element much
    // closer to it (the planner from #categoryTable, the needs grid from
    // `.insurance-grid tbody`), so by the time a bubbling document listener runs,
    // those have already fired and opened their modal — stopPropagation on the
    // way up cannot un-ring a bell rung on the way up before it. Capturing runs
    // from the document down, which is the only place left where the click can
    // still be claimed.
    document.addEventListener('click', (e) => {
        const trigger = e.target.closest('[data-note-popover]');

        if (trigger && trigger !== passThrough) {
            // No note means this icon is an "Add a note" button. Fall straight
            // through to whatever the page already does with it.
            if (noteFor(trigger) === '') return;

            e.preventDefault();
            e.stopPropagation();

            if (trigger === openTrigger) close();
            else open(trigger);

            return;
        }

        // Anywhere else on the page dismisses, except inside the popover itself
        // — its Edit button has its own listener and closes on its own terms.
        if (openTrigger && ! e.target.closest('.popover')) close();
    }, true);

    document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape') close();
    });

    // A popover left floating over an edit modal would sit above it (Bootstrap
    // gives popovers z-index 1070 and modals 1055), which is exactly what the
    // Edit hand-off would produce if it did not close first. This covers every
    // other way a modal can open too.
    document.addEventListener('show.bs.modal', () => close({ restoreFocus: false }));

    // Best-effort: a popover is appended to <body> and would otherwise be part
    // of a cached page restored by the back button.
    window.addEventListener('pagehide', () => close({ restoreFocus: false }));
}
