// The answer half of a sign-in prompt — acted, later, dismiss (docs/prompt-rules.md).
//
// Delegated from document, guidance.js's convention. Markup contract:
//   data-prompt         on the wrapper, carrying the PromptRegistry key
//   data-prompt-action  on a control inside it: acted | later | dismiss
//
// Later and dismiss remove the card optimistically, for guidance.js's reason: the
// worst a failed answer costs is the card returning at the next sign-in.
//
// `acted` is the prompt's own link, and the answer has to reach the server before
// the page unloads or the navigation cancels it. So a plain click waits for the
// write and then follows the link whatever the write did — following a link the
// user asked to follow is never held hostage to bookkeeping. A click that opens
// a new tab (modifier keys, middle button) needs no waiting: this page stays.

import { apiFetch } from './api';

/** Wired once from app.js. */
export function initPrompts() {
    document.addEventListener('click', handleClick);
}

function opensElsewhere(e) {
    return e.button !== 0 || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey;
}

async function handleClick(e) {
    const control = e.target.closest('[data-prompt-action]');
    if (!control) return;

    const wrapper = control.closest('[data-prompt]');
    if (!wrapper) return;

    const action = control.dataset.promptAction;
    const send = () => apiFetch(`/prompts/${encodeURIComponent(wrapper.dataset.prompt)}`, {
        method: 'PUT',
        body: { action },
    });

    if (action === 'acted' && !opensElsewhere(e)) {
        e.preventDefault();
        try {
            await send();
        } catch {
            // Deliberately ignored; see the header.
        }
        window.location.assign(control.href);
        return;
    }

    wrapper.remove();

    try {
        await send();
    } catch (err) {
        window.showToast?.(err.message || 'Could not save that.', { variant: 'danger' });
    }
}
