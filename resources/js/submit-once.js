/**
 * A form that must not be sent twice: `data-submit-once="Restoring…"` disables
 * its button on the first press and says what is happening, for a post slow
 * enough that a reader would otherwise press again.
 *
 * A courtesy, not the guard: a second request can still arrive (another tab, no
 * script), so the endpoint has to answer one safely by itself.
 */
export function initSubmitOnce() {
    document.addEventListener('submit', (event) => {
        const form = event.target;

        // Someone else stopped it (a cancelled confirm), so nothing was sent.
        if (event.defaultPrevented || !(form instanceof HTMLFormElement) || !('submitOnce' in form.dataset)) return;

        if ('submitted' in form.dataset) {
            event.preventDefault();
            return;
        }
        form.dataset.submitted = '';

        const button = form.querySelector('button[type="submit"]');
        if (!button) return;
        button.disabled = true;
        button.dataset.label = button.textContent;
        if (form.dataset.submitOnce) button.textContent = form.dataset.submitOnce;
    });

    // The Back button can show the page exactly as it was left, button disabled.
    window.addEventListener('pageshow', (event) => {
        if (!event.persisted) return;

        document.querySelectorAll('form[data-submitted]').forEach((form) => {
            delete form.dataset.submitted;
            const button = form.querySelector('button[type="submit"]');
            if (!button) return;
            button.disabled = false;
            button.textContent = button.dataset.label;
        });
    });
}
