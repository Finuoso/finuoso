/**
 * A provider's connect widget on the Bank connections card. No provider in the
 * tree uses one today (SimpleFIN is a pasted token); this is the seam a widget
 * provider plugs into, kept covered by its tests.
 *
 * The button carries everything the server worked out — the provider, its
 * script, the setup options with this page's nonce already in them, and where
 * the answer goes (connect, or Reconnect's update) — so nothing here decides
 * anything. On a click the provider's script is loaded (the page's CSP admits
 * its origin, on this page alone), the widget opens, and its answer is posted
 * as JSON through #bankWidgetForm as an ordinary form, so the redirect and its
 * flash message are the same as every other action on the card.
 *
 * The answer is not trusted for being here: the server spends the nonce and
 * has the provider verify its signature over it before claiming anything. See
 * the connect-flow rule in docs/bank-sync-rules.md.
 */

import { askConsent } from './bank-connect';
import { apiFetch } from './api';

/**
 * How each provider's widget is opened — the one provider-specific line, since
 * every vendor names its setup call differently. Each takes the server's
 * options and the two callbacks, and opens the widget, keyed as its adapter's
 * key(). The answer's shape is the adapter's (its claim() reads it).
 */
export const widgets = {
    // Plaid Link: `token` is the link token widgetSession() issued at the click.
    plaid: (options, { onSuccess, onExit }) => window.Plaid.create({
        token: options.token,
        onSuccess: (publicToken, metadata) => onSuccess({
            public_token: publicToken,
            institution: metadata?.institution?.name ?? null,
        }),
        onExit: () => onExit(),
    }).open(),
};

/**
 * The options a widget can only have as it opens (ConnectFlow::$session),
 * fetched at the click and merged over the button's own.
 */
export async function sessionOptions(button, options, fetcher = apiFetch) {
    if (!button.dataset.widgetSession) return options;
    const answer = await fetcher(button.dataset.widgetSession, {
        method: 'POST',
        body: {
            provider: button.dataset.widgetProvider,
            connection: button.dataset.widgetConnection ? Number(button.dataset.widgetConnection) : null,
        },
    });
    return { ...options, ...(answer.options ?? {}) };
}

const loading = new Map();

/** Load a provider script once per page; the CSP admits its origin, and the nonce is carried anyway. */
export function loadScript(src, doc = document) {
    if (!loading.has(src)) {
        loading.set(src, new Promise((resolve, reject) => {
            const script = doc.createElement('script');
            script.src = src;
            script.async = true;
            const nonce = doc.querySelector('script[nonce]')?.nonce;
            if (nonce) script.nonce = nonce;
            script.addEventListener('load', () => resolve());
            script.addEventListener('error', () => {
                loading.delete(src);
                reject(new Error(`Could not load ${src}`));
            });
            doc.head.append(script);
        }));
    }
    return loading.get(src);
}

/** Point the answer form at the button's endpoint and fill it; the caller submits. */
export function fillAnswer(form, button, answer) {
    form.action = button.dataset.action;
    form.querySelector('[name="_method"]').value = button.dataset.method || 'POST';
    form.querySelector('[name="provider"]').value = button.dataset.widgetProvider;
    form.querySelector('[name="widget"]').value = JSON.stringify(answer);
    return form;
}

function say(button, message) {
    let note = button.parentElement.querySelector('[data-bank-widget-note]');
    if (!note) {
        note = document.createElement('span');
        note.className = 'small text-danger align-self-center';
        note.dataset.bankWidgetNote = '';
        button.before(note);
    }
    note.textContent = message;
}

export async function openWidget(button, form, registry = widgets, fetcher = apiFetch) {
    const open = registry[button.dataset.widgetProvider];
    if (!open) return;
    button.disabled = true;
    try {
        const [options] = await Promise.all([
            sessionOptions(button, JSON.parse(button.dataset.widgetOptions || '{}'), fetcher),
            loadScript(button.dataset.widgetScript),
        ]);
        open(options, {
            onSuccess: (answer) => fillAnswer(form, button, answer).submit(),
            onExit: () => { button.disabled = false; },
        });
    } catch (error) {
        button.disabled = false;
        // A refusal the server words (the connection cap, the provider's own
        // message) is said as it is; anything else is the window not opening.
        say(button, error?.name === 'ApiError' && error.status < 500
            ? error.message
            : 'The bank connection window could not be opened. Check your connection and try again.');
    }
}

/**
 * Open the widget, asking for the agreement first when the button says this
 * connection needs it (ConnectionsPanel's consent), in the connect modal's
 * agreement step (bank-connect.js). The agreed version goes on the answer form
 * only once Agree and continue is pressed; the server refuses a post without
 * it (the consent rule in docs/bank-sync-rules.md).
 */
export function connectWithConsent(button, form, { ask = askConsent, open = openWidget } = {}) {
    const consent = form.querySelector('[name="consent"]');
    if (button.dataset.consent !== '1') {
        if (consent) consent.value = '';
        return open(button, form);
    }
    const shown = ask(button, () => {
        consent.value = button.dataset.consentVersion;
        open(button, form);
    });
    if (!shown) say(button, 'The bank connection could not be started. Reload the page and try again.');
    return undefined;
}

export function initBankWidget(root = document) {
    const form = root.querySelector('#bankWidgetForm');
    if (!form) return;
    root.querySelectorAll('[data-bank-widget]').forEach((button) => {
        button.addEventListener('click', () => connectWithConsent(button, form));
    });
}
