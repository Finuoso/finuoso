/**
 * The connect modal on the Bank connections card (#bankConnectModal), in two
 * steps shown one at a time: the agreement, when the connection needs one, and
 * then the work, the provider's steps and its token field. The layered notice
 * rule in docs/bank-sync-rules.md.
 *
 * Everything comes from the trigger's data attributes, which the server worked
 * out (ConnectionsPanel): the provider, its field and wording, whether this
 * connection must agree again, and the version being agreed to. Nothing here
 * decides whether consent is needed; the server refuses a connect without it
 * either way (BankConsentTerms::ensureAccepted()).
 *
 * Agreeing is one button, Agree and continue, never a checkbox beside the work:
 * the agreement is its own step, so the reader reaches the token field only
 * through it, and Back returns to it and takes the agreement back. A widget
 * button (bank-widget.js) opens the agreement step alone, and its Agree and
 * continue opens the provider's own window instead of a second step. A review
 * (the card's "Review and agree" for a connection that already works) is the
 * agreement step alone too, and its Agree posts it to the connection's consent
 * endpoint: there is no work to do after it.
 */

const modalId = 'bankConnectModal';

/** One open's worth of state: what opened the modal, and what Agree runs for a widget. */
let current = null;
let pendingWidget = null;

/**
 * Copy a provider's agreement wording (the page's
 * <template data-bank-consent-terms="key">, from BankConsentTerms) into
 * holder. False when the page has none for it, so nothing is agreed unseen.
 */
export function showTerms(holder, provider, root = document) {
    const template = /^[a-z0-9_-]+$/.test(provider || '')
        ? root.querySelector(`template[data-bank-consent-terms="${provider}"]`)
        : null;
    holder.replaceChildren(...(template ? [template.content.cloneNode(true)] : []));
    return template !== null;
}

/**
 * Show one step. `asked` says whether this open has an agreement step at all,
 * which decides Back and the "Step N of 2" labels; `widget` drops the second
 * step's Connect button, since a widget's second step is the provider's window.
 */
export function setStep(modal, step, { asked, widget = false, review = false, focus = false } = {}) {
    modal.querySelectorAll('[data-connect-step]').forEach((pane) => {
        pane.hidden = pane.dataset.connectStep !== step;
    });
    const agreeing = step === 'agree';
    modal.querySelector('[data-connect-agree]').hidden = !agreeing;
    modal.querySelector('#bankConnectSubmit').hidden = agreeing || widget || review;
    modal.querySelector('[data-connect-back]').hidden = agreeing || !asked;
    // "Step N of 2" only when there are two: a second step that had a first,
    // and never on a review, which has one.
    const agreeLabel = modal.querySelector('[data-connect-step="agree"] [data-connect-step-label]');
    if (agreeLabel) agreeLabel.hidden = review;
    const taskLabel = modal.querySelector('[data-connect-step="task"] [data-connect-step-label]');
    if (taskLabel) taskLabel.hidden = !asked;
    if (focus) {
        // Moving focus is what tells a screen reader the step changed: the
        // field to fill on the way forward, the title on the way back.
        const target = agreeing ? modal.querySelector('#bankConnectTitle') : modal.querySelector('#bankConnectToken');
        target?.focus();
    }
}

function fillSteps(modal, trigger) {
    // Built with textContent: the steps and the help URL are the adapter's, but
    // nothing here assembles markup from a string.
    const steps = modal.querySelector('#bankConnectSteps');
    let list = [];
    try { list = JSON.parse(trigger.dataset.steps || '[]'); } catch { list = []; }
    steps.replaceChildren(...list.map((text) => {
        const item = document.createElement('li');
        item.className = 'mb-1';
        item.textContent = text;
        return item;
    }));
    steps.hidden = list.length === 0;

    const holder = modal.querySelector('#bankConnectHelpLink');
    holder.replaceChildren();
    holder.hidden = !trigger.dataset.helpUrl;
    if (trigger.dataset.helpUrl) {
        const link = document.createElement('a');
        link.href = trigger.dataset.helpUrl;
        link.target = '_blank';
        link.rel = 'noopener noreferrer';
        link.className = 'btn btn-sm btn-outline-primary';
        link.textContent = trigger.dataset.helpLabel || 'Get one here';
        holder.append(link);
    }
}

/** Fill the modal for the trigger that is opening it, and pick its first step. */
export function prepare(modal, trigger, root = document) {
    const widget = 'bankWidget' in trigger.dataset;
    const review = trigger.dataset.mode === 'review';
    const reconnect = trigger.dataset.mode === 'reconnect' || (widget && trigger.dataset.method === 'PUT');
    const asked = widget || review || trigger.dataset.consent === '1';
    const form = modal.querySelector('form');
    const consent = modal.querySelector('#bankConsentValue');
    const token = modal.querySelector('#bankConnectToken');

    let title = reconnect ? 'Reconnect your bank' : 'Connect a bank';
    if (reconnect && trigger.dataset.name) title = `Reconnect ${trigger.dataset.name}`;
    if (review) title = 'How Finuoso uses your bank data';
    modal.querySelector('#bankConnectTitle').textContent = title;
    modal.querySelector('[data-connect-agree]').textContent = review ? 'Agree' : 'Agree and continue';
    consent.value = '';
    consent.disabled = true;
    // A review posts no token: disabled, its `required` cannot hold the form back.
    token.disabled = review;

    if (review) {
        modal.querySelector('#bankConnectMethod').value = 'POST';
        modal.querySelector('#bankConnectProvider').disabled = true;
        form.action = `/bank-connections/${trigger.dataset.id}/consent`;
    } else if (!widget) {
        modal.querySelector('#bankConnectSubmit').textContent = reconnect ? 'Reconnect' : 'Connect';
        modal.querySelector('#bankConnectMethod').value = reconnect ? 'PUT' : 'POST';
        modal.querySelector('#bankConnectProvider').disabled = reconnect;
        form.action = reconnect ? `/bank-connections/${trigger.dataset.id}` : form.dataset.storeAction;
        modal.querySelector('#bankConnectLabel').textContent = trigger.dataset.label;
        token.name = trigger.dataset.field;
        token.value = '';
        // What a token of this provider looks like, for bank-token.js; the change
        // event is how it hears the field was emptied and drops a stale hint.
        token.dataset.tokenShape = trigger.dataset.tokenShape || '';
        token.dispatchEvent(new Event('change'));
        fillSteps(modal, trigger);
    }

    const holder = modal.querySelector('#bankConsentTerms');
    const shown = asked && showTerms(holder, trigger.dataset.consentProvider, root);
    if (asked && !shown) {
        // No wording on the page for this provider: say so, and offer nothing to agree to.
        const note = document.createElement('p');
        note.className = 'text-danger mb-0';
        note.textContent = 'The terms for this connection could not be shown. Reload the page and try again.';
        holder.replaceChildren(note);
    }

    current = { trigger, widget, review, asked };
    setStep(modal, asked ? 'agree' : 'task', { asked, widget, review });
    modal.querySelector('[data-connect-agree]').disabled = asked && !shown;
}

/** Agree and continue: the version goes on the form, or the widget opens. */
export function agree(modal) {
    if (!current) return;
    if (current.widget) {
        const run = pendingWidget;
        pendingWidget = null;
        window.bootstrap.Modal.getOrCreateInstance(modal).hide();
        run?.();
        return;
    }
    const consent = modal.querySelector('#bankConsentValue');
    consent.value = current.trigger.dataset.consentVersion || '';
    consent.disabled = false;
    if (current.review) {
        // Through modal-form.js, like Connect: a refusal paints in the open modal.
        modal.querySelector('form').requestSubmit();
        return;
    }
    setStep(modal, 'task', { asked: true, focus: true });
}

/** Back: the agreement is taken back with the step, so it is given again or not at all. */
export function back(modal) {
    const consent = modal.querySelector('#bankConsentValue');
    consent.value = '';
    consent.disabled = true;
    setStep(modal, 'agree', { asked: true, focus: true });
}

/**
 * Ask for the agreement before a widget opens: the connect modal's first step,
 * opened for the widget's button. onAgree runs on Agree and continue; nothing
 * runs on Cancel. False when the page has no connect modal to ask in.
 */
export function askConsent(button, onAgree, root = document) {
    const modal = root.getElementById(modalId);
    if (!modal) return false;
    pendingWidget = onAgree;
    window.bootstrap.Modal.getOrCreateInstance(modal).show(button);
    return true;
}

export function initBankConnect(root = document) {
    const modal = root.getElementById(modalId);
    if (!modal) return;
    modal.addEventListener('show.bs.modal', (e) => {
        if (e.relatedTarget) prepare(modal, e.relatedTarget, root);
    });
    modal.addEventListener('hidden.bs.modal', () => {
        current = null;
        pendingWidget = null;
    });
    modal.querySelector('[data-connect-agree]').addEventListener('click', () => agree(modal));
    modal.querySelector('[data-connect-back]').addEventListener('click', () => back(modal));
}
