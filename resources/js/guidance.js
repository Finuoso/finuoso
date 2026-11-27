// The answer half of the guidance framework — dismiss, snooze, done.
//
// Delegated from document, the convention modal-form.js and view-prefs.js follow,
// so it serves both surfaces from one listener and keeps working for a widget
// whose markup arrived over fetch (the dashboard's add-widget flow inserts HTML).
//
// Markup contract, three attributes:
//   data-guidance-nudge   on the wrapper, carrying the registry key
//   data-guidance-action  on a button inside it: dismiss | snooze | done | restore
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
    document.addEventListener('keydown', handleCarouselKeydown);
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

    const key = wrapper.dataset.guidanceNudge;
    const action = button.dataset.guidanceAction;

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
