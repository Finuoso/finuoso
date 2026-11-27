/**
 * The connect modal's pasted token, tidied and looked at before it is sent.
 *
 * A SimpleFIN setup token works once and is a long base64 string copied out of
 * another site, so the ordinary ways to get it wrong are a line break or space
 * picked up with the copy, half of it, or the wrong thing altogether (the
 * Bridge's address, an access link). Whitespace is simply removed. The rest is
 * a **hint, never a refusal**: the server's own check is the authority (the
 * SSRF rule in docs/bank-sync-rules.md), and a guess made here must not stop a
 * token the server would have taken.
 *
 * The shape to expect is the provider's to state (`ConnectFlow::$tokenShape`),
 * carried onto the field as `data-token-shape` by the modal's own script, so
 * this module knows no provider by name.
 */

/** The value with every whitespace character removed. */
export function tidyToken(value) {
    return String(value ?? '').replace(/\s+/g, '');
}

/**
 * What looks wrong with a pasted token of the given shape, in the reader's
 * words, or '' when nothing does. Pure, so the copy is tested without a DOM.
 */
export function tokenProblem(value, shape) {
    const token = tidyToken(value);
    if (token === '' || shape !== 'base64-url') {
        return '';
    }
    if (/^https?:/i.test(token)) {
        return 'That looks like a web address, not a setup token. Copy the setup token itself, a long run of letters and numbers.';
    }
    let decoded = '';
    try {
        decoded = atob(token.replace(/-/g, '+').replace(/_/g, '/'));
    } catch {
        return 'That does not look like a whole setup token. Copy all of it and paste it again.';
    }

    return decoded.startsWith('https://')
        ? ''
        : 'That does not look like a setup token. Copy the one shown for a new app and paste it again.';
}

/** Wire the connect modal's field, if this page has one. Returns a disposer. */
export function initBankToken(root = document) {
    const field = root.getElementById('bankConnectToken');
    const note = root.getElementById('bankConnectCheck');
    if (!field || !note) {
        return () => {};
    }

    const check = () => {
        const tidy = tidyToken(field.value);
        if (tidy !== field.value) {
            field.value = tidy;
        }
        const problem = tokenProblem(tidy, field.dataset.tokenShape);
        note.textContent = problem;
        note.hidden = problem === '';
    };
    // `change` as well: the modal's own script empties the field when it opens
    // and says so with that event, which is what clears a stale hint.
    field.addEventListener('input', check);
    field.addEventListener('change', check);

    return () => {
        field.removeEventListener('input', check);
        field.removeEventListener('change', check);
    };
}
