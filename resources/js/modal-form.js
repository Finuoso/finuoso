// Modal forms — the submit → reject → stay open loop for every Bootstrap modal
// that posts a Blade form. A plain post inside a modal is a data-loss bug: the
// browser navigates, the modal is gone, and everything typed with it, while the
// reason lands in a top-of-page alert the user may never scroll to. So the post
// goes out over fetch asking for JSON, and a rejection is painted onto the
// fields of the still-open modal.
//
// Nothing here re-implements a validation rule. The browser's own constraint
// validation runs first (a submit event only fires once the form is valid), and
// the server's rules are the authority for everything it cannot check — this
// module only carries the answer back to the right field.

import { releaseModalScrollLock } from './modal-scroll-lock';

const BUSY = 'modalFormBusy';
const ERROR_MARK = 'data-modal-form-error';

/**
 * Wire every current and future `form[data-modal-form]` on the page. Called once
 * from app.js; both listeners are delegated from `document`, so there is nothing
 * to re-run when markup arrives later and no DOM-ready wait.
 */
export function initModalForms() {
    // Delegated, deliberately: app.js is a head module and runs before each
    // page's inline <script type="module">, so a listener bound per form would
    // fire *before* the page's own — and the needs page's #itemForm packs
    // #itemLink into two hidden fields in exactly such a handler. Bubbling to
    // document guarantees those have already run when FormData is read.
    document.addEventListener('submit', handleSubmit);

    // Bootstrap 5 events bubble, so one listener clears stale marks for every
    // modal on the page as it re-opens.
    document.addEventListener('show.bs.modal', (e) => {
        e.target.querySelectorAll('form[data-modal-form]').forEach(clearFormErrors);
    });
}

async function handleSubmit(e) {
    const form = e.target;
    if (!(form instanceof HTMLFormElement) || !form.matches('form[data-modal-form]')) return;

    e.preventDefault();
    if (form.dataset[BUSY]) return; // Enter in a text field can fire twice
    form.dataset[BUSY] = '1';

    const submitter = e.submitter ?? form.querySelector('button[type="submit"]');
    if (submitter) submitter.disabled = true;
    clearFormErrors(form);

    // The pressed button's own name and value, which a native submit sends and
    // FormData leaves out ("Use that instead" beside the retirement target).
    const body = new URLSearchParams(new FormData(form));
    if (e.submitter?.name) body.append(e.submitter.name, e.submitter.value);

    try {
        const response = await fetch(form.action, {
            method: 'POST', // _method in the body still spoofs PUT/DELETE
            headers: {
                'Accept': 'application/json',
                // What RedirectAsJson keys off. Named rather than relying on the
                // Accept header alone, because every apiFetch caller sends that
                // too and none of them wants a redirect as a payload.
                'X-Modal-Form': '1',
            },
            // A native submit sends urlencoded, so send that — and no CSRF
            // header, because @csrf puts _token in the body, which is the whole
            // reason this posts the form rather than a hand-built payload.
            // Disabled controls are omitted here exactly as they would be
            // natively (the policy modal disables #policyEnd for whole life).
            body,
            // Nothing may redirect: success is converted by RedirectAsJson and
            // failure is JSON by way of shouldRenderJsonWhen. A 3xx arriving
            // here means one of those two halves is missing, and following it
            // would silently spend the flashed status message.
            redirect: 'error',
        });

        // 401 = session gone, 419 = CSRF token stale; the same rule apiFetch
        // follows, since the page's state is unusable either way.
        if (response.status === 401 || response.status === 419) {
            window.location.assign('/login');
            return;
        }

        if (response.status === 422) {
            const body = await response.json();
            applyFormErrors(form, body.errors ?? {}, body.message);
            return;
        }

        if (!response.ok) {
            const body = await response.json().catch(() => ({}));
            applyFormErrors(form, {}, response.status < 500 && body.message
                ? body.message
                : 'Could not save.');
            return;
        }

        navigate((await response.json().catch(() => ({}))).redirect);
    } catch {
        applyFormErrors(form, {}, 'Could not reach the server.');
    } finally {
        delete form.dataset[BUSY];
        if (submitter) submitter.disabled = false;
    }
}

/**
 * Go where the server said, reproducing what a native post would have landed on.
 * @param {string} [url]
 */
function navigate(url) {
    // Before anything is asked of the browser's scroll restoration, since the
    // modal that is still open has the page pinned and reporting a scroll
    // position of 0 — which is exactly what the reload below would come back
    // to. See modal-scroll-lock.js.
    releaseModalScrollLock();

    if (!url) return window.location.reload();

    const target = new URL(url, window.location.href);
    const samePage = target.href.split('#')[0] === window.location.href.split('#')[0];
    if (!samePage) return window.location.assign(target.href);

    // Same document. A *new* fragment has to be applied by replace() first, and
    // only then reloaded: replace() is what lands on the anchor (honouring its
    // .scroll-anchor offset past the fixed navbar) and the reload keeps that
    // position while fetching fresh content. The order matters both ways — a
    // reload alone restores wherever the page sat and ignores the fragment, so a
    // saved line item came back at the top instead of on the grid, and a replace()
    // to the *same* URL is a real navigation that would spend the flashed status
    // message before the reload could ever show it.
    //
    // The reload restores a *number*, not the anchor, so when the save adds a row
    // the landing sits a little short of where a cold load of the same URL would
    // put it. Always short, never past, so the header stays clear of the navbar —
    // and nothing can close the gap from here, since the growth is content the
    // pre-reload page did not have.
    if (target.hash && target.hash !== window.location.hash) {
        window.location.replace(target.href);
    }
    window.location.reload();
}

/**
 * Paint a validation response onto a form, leaving its modal open.
 *
 * Exported for the AJAX modals that predate this module (see ROADMAP) — they
 * stay open already but print hardcoded text, and this is what they need.
 *
 * @param {HTMLFormElement} form
 * @param {Record<string, string[]>} errors  Laravel's `errors` bag, keyed by field name.
 * @param {string} [message]  Shown only when it is all there is to say.
 */
export function applyFormErrors(form, errors, message = null) {
    const orphaned = [];
    let firstField = null;

    for (const [key, messages] of Object.entries(errors)) {
        const text = Array.isArray(messages) ? messages[0] : String(messages);
        const field = findField(form, key);

        // An invalid field inside a collapsed block cannot show its own message,
        // so that one goes to the summary rather than nowhere — unless there is
        // no text to show, in which case there is nothing for the summary to say
        // either.
        if (!field || field.offsetParent === null) {
            if (text) orphaned.push(text);
            continue;
        }

        field.classList.add('is-invalid');
        // A blank message (a bare "required" left for the reader to infer — see
        // the milestone handlers) highlights the field and stops there, rather
        // than printing back the field's own dotted param name.
        if (text) addFeedback(field, text);
        firstField ??= field;
    }

    // Only what could not be attached to a field — never a second copy of it.
    const summary = orphaned.length ? orphaned : (Object.keys(errors).length ? [] : [message].filter(Boolean));
    const alert = summary.length ? showSummary(form, summary) : null;

    (firstField ?? alert)?.focus();
}

/** @param {HTMLFormElement} form */
export function clearFormErrors(form) {
    form.querySelectorAll('.is-invalid').forEach((el) => el.classList.remove('is-invalid'));
    form.querySelectorAll(`[${ERROR_MARK}]`).forEach((el) => el.remove());
}

/**
 * Laravel keys an array field `account_ids.0`; the DOM names it `account_ids[]`.
 * A nested field is keyed `params.percent`; the DOM names it `params[percent]` —
 * without this, that error had no field to land on and fell back to the
 * summary alert, printing the dotted key straight from Laravel's message.
 * @param {HTMLFormElement} form
 */
function findField(form, key) {
    const escaped = CSS.escape(key);
    const parts = key.split('.');
    const root = CSS.escape(parts[0]);
    const bracketed = CSS.escape(parts[0] + parts.slice(1).map((p) => `[${p}]`).join(''));

    return form.querySelector(`[name="${escaped}"]`)
        ?? form.querySelector(`[name="${bracketed}"]`)
        ?? form.querySelector(`[name="${root}[]"]`);
}

function addFeedback(field, text) {
    const el = document.createElement('div');
    // d-block, not the bare class: Bootstrap only reveals .invalid-feedback as a
    // *sibling* of the .is-invalid control, and every money field's input sits
    // inside an .input-group with the $ prefix, so it never is one.
    el.className = 'invalid-feedback d-block';
    el.setAttribute(ERROR_MARK, '');
    el.textContent = text;

    // Past the $ prefix or the checkbox label, rather than between them and the box.
    (field.closest('.input-group, .form-check') ?? field).after(el);
}

function showSummary(form, messages) {
    const body = form.querySelector('.modal-body') ?? form;
    const alert = document.createElement('div');
    alert.className = 'alert alert-danger';
    alert.setAttribute('role', 'alert');
    alert.setAttribute(ERROR_MARK, '');
    alert.tabIndex = -1;
    messages.forEach((text, i) => {
        if (i) alert.append(document.createElement('br'));
        alert.append(text); // append(), not innerHTML — these are server strings
    });
    body.prepend(alert);

    return alert;
}
