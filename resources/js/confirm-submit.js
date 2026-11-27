/**
 * "Are you sure?" on a destructive form, as one delegated listener instead of
 * thirteen `onsubmit="return confirm('…')"` attributes.
 *
 * The move is for the Content-Security-Policy: an event-handler *attribute* is
 * inline script, and unlike a `<script>` block it cannot carry a nonce — so
 * those thirteen were the difference between a policy that needs
 * `'unsafe-inline'` in script-src and one that does not. Which is the whole
 * value of the policy, since `'unsafe-inline'` readmits exactly the injected
 * script the policy exists to stop.
 *
 * Two things it buys beyond that. The message is now written by Blade into an
 * attribute it escapes, rather than interpolated into a JavaScript string
 * literal — so a message containing an apostrophe stops being a syntax error
 * waiting to happen. And there is one implementation to change rather than
 * thirteen, should these ever want a real modal instead of the browser's dialog.
 */
export function initConfirmSubmit() {
    // Registered before initModalForms in app.js, and cancelling stops the event
    // dead rather than merely preventing the default — so a form that is both a
    // data-confirm form and a data-modal-form never reaches the fetch either.
    document.addEventListener('submit', (event) => {
        const form = event.target;

        if (!(form instanceof HTMLFormElement)) return;

        const message = form.dataset.confirm;

        if (!message) return;

        if (!window.confirm(message)) {
            event.preventDefault();
            event.stopImmediatePropagation();
        }
    });
}
