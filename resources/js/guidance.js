// The answer half of the guidance framework — dismiss, snooze, done.
//
// Delegated from document, the convention modal-form.js and view-prefs.js follow,
// so it serves both surfaces from one listener and keeps working for a widget
// whose markup arrived over fetch (the dashboard's add-widget flow inserts HTML).
//
// Markup contract:
//   data-guidance-nudge   on the wrapper, carrying the registry key
//   data-guidance-action  on a button inside it that answers at once (restore)
//   data-guidance-dismiss on the one Dismiss button inside it, which opens the
//                         chooser whose rows (data-guidance-choice) answer
//                         snooze | dismiss for it
//   data-guidance-act     on a button that carries out the nudge's own answer,
//                         valued with its token; with data-confirm-text it
//                         opens #guidanceActModal first
//   data-guidance-reload  on the wrapper, opting out of the optimistic removal
//
// The element is removed optimistically. This is guidance, not data: the worst
// case for a failed dismiss is that it comes back on the next page load, whereas
// a control that sat there disabled while the request went out would be a
// heavier interaction than the thing it is dismissing.
//
// The guidance page opts out with data-guidance-reload, because there an answer
// *moves* a row between sections rather than getting rid of it — and `restore`
// only makes sense as a move. Reloading is also what re-reads the snapshot the
// server just dropped, and reload() keeps the scroll position, so a row answered
// far down a long list comes back where it was.

import { apiFetch } from './api';

/** Wired once from app.js. */
export function initGuidance() {
    document.addEventListener('click', handleClick);
    document.addEventListener('click', handleChoice);
    document.addEventListener('show.bs.modal', fillChooser);
    document.addEventListener('show.bs.modal', fillConfirm);
    document.addEventListener('click', handleAct);
    document.addEventListener('keydown', handleCarouselKeydown);
}

// The Dismiss chooser (the dismiss choice rule). A nudge carries one Dismiss
// button (x-guidance-dismiss) that opens the page's single #guidanceDismissModal
// and holds the copy for it, since one chooser serves every nudge on the page.
// Bootstrap's show event names the button as relatedTarget: the copy is read off
// it, and it is remembered so a row's click answers for that button's nudge.
let chooserOpener = null;

function fillChooser(e) {
    if (e.target.id !== 'guidanceDismissModal' || !e.relatedTarget) return;

    const opener = e.relatedTarget;
    chooserOpener = opener;

    const modal = e.target;
    modal.querySelector('[data-guidance-dismiss-subject]').textContent = opener.dataset.subject || '';
    for (const [action, prefix] of [['snooze', 'later'], ['dismiss', 'dismiss']]) {
        const row = modal.querySelector(`[data-guidance-choice="${action}"]`);
        row.querySelector('[data-choice-title]').textContent = opener.dataset[`${prefix}Title`] || '';
        row.querySelector('[data-choice-text]').textContent = opener.dataset[`${prefix}Text`] || '';
    }
}

function handleChoice(e) {
    const row = e.target.closest('#guidanceDismissModal [data-guidance-choice]');
    if (!row) return;

    const wrapper = chooserOpener?.closest('[data-guidance-nudge]');
    chooserOpener = null;

    const modal = row.closest('.modal');
    window.bootstrap?.Modal.getInstance(modal)?.hide();

    if (wrapper) answer(wrapper, row.dataset.guidanceChoice);
}

// Act in place: a button that does what the nudge asks for. One with something to
// say first is a Bootstrap modal trigger, so the press only opens the dialog and
// the dialog's own button acts; one without acts on the press. Never removed
// optimistically, unlike an answer: this writes the reader's own figures, so the
// page waits for the server and then reloads to show them.
let actOpener = null;

function fillConfirm(e) {
    if (e.target.id !== 'guidanceActModal' || !e.relatedTarget) return;

    actOpener = e.relatedTarget;

    const modal = e.target;
    modal.querySelector('.modal-title').textContent = actOpener.dataset.confirmTitle || '';
    modal.querySelector('[data-guidance-act-text]').textContent = actOpener.dataset.confirmText || '';
    modal.querySelector('[data-guidance-act-confirm]').textContent = actOpener.textContent.trim();
    modal.querySelector('[data-guidance-act-error]').classList.add('d-none');
}

async function handleAct(e) {
    const confirm = e.target.closest('#guidanceActModal [data-guidance-act-confirm]');
    const direct = e.target.closest('[data-guidance-act]:not([data-confirm-text])');
    const pressed = confirm ?? direct;
    const opener = confirm ? actOpener : direct;
    const wrapper = opener?.closest('[data-guidance-nudge]');
    if (!wrapper) return;

    pressed.disabled = true;

    try {
        await apiFetch(`/guidance/${encodeURIComponent(wrapper.dataset.guidanceNudge)}/act`, {
            method: 'POST',
            body: { token: opener.dataset.guidanceAct },
        });

        // The modal scroll-lock rule: a reload under an open modal comes back at
        // the top of the page.
        window.releaseModalScrollLock?.();
        window.location.reload();
    } catch (err) {
        pressed.disabled = false;
        const message = err.message || 'Could not do that.';

        if (confirm) {
            const error = confirm.closest('.modal').querySelector('[data-guidance-act-error]');
            error.textContent = message;
            error.classList.remove('d-none');
        } else {
            window.showToast?.(message, { variant: 'danger' });
        }
    }
}

// ArrowLeft/ArrowRight paging for the Next Steps carousel, handled explicitly
// rather than relying on Bootstrap's own (focus-bubbling) keyboard support —
// the range-input rule's precedent for hand-rolling arrow-key behavior rather
// than trusting a library's implicit handling. Scoped to an element carrying
// .next-steps-carousel that currently has focus (the widget's tabindex="0"),
// so arrow keys elsewhere on the page are untouched.
function handleCarouselKeydown(e) {
    if (e.key !== 'ArrowLeft' && e.key !== 'ArrowRight') return;

    const carousel = e.target.closest('.next-steps-carousel');
    if (!carousel) return;

    e.preventDefault();

    const instance = window.bootstrap.Carousel.getOrCreateInstance(carousel);
    if (e.key === 'ArrowLeft') {
        instance.prev();
    } else {
        instance.next();
    }
}

async function handleClick(e) {
    const button = e.target.closest('[data-guidance-action]');
    if (!button) return;

    const wrapper = button.closest('[data-guidance-nudge]');
    if (!wrapper) return;

    await answer(wrapper, button.dataset.guidanceAction);
}

/** Sends one answer for the nudge `wrapper` draws, removing it first unless it reloads. */
async function answer(wrapper, action) {
    const key = wrapper.dataset.guidanceNudge;
    const reload = wrapper.hasAttribute('data-guidance-reload');

    if (!reload) wrapper.remove();

    try {
        await apiFetch(`/guidance/${encodeURIComponent(key)}`, { method: 'PUT', body: { action } });

        if (reload) window.location.reload();
    } catch (err) {
        // Said out loud rather than swallowed: the row is already gone from the
        // page, so silence would leave the user believing it had stuck.
        window.showToast?.(err.message || 'Could not save that.', { variant: 'danger' });
    }
}
