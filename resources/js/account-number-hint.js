// Account-number guardrail — a warning under a free-text field whose contents
// look like an account number.
//
// Finuoso offers no field for an account number anywhere, and is meant to keep
// it that way: a future bank sync will broker the connection through a third
// party and still store none. Nothing stopped a user typing one into a name, an
// institution, a payee, a memo or a note, which is how a database of budget
// figures quietly becomes a database of account numbers.
//
// This is a guardrail, not a gate. It never blocks a save, never rewrites a
// value and never sends anything anywhere — the same footing
// App\Services\HistoryPlausibilityService already stands on ("nothing blocks,
// nothing is corrected"). A false positive has to cost a glance, not a save,
// which is what licenses the loose heuristic below.
//
// Fields opt *out*, not in. The guard covers every text input and textarea by
// default, so a modal added next year inherits it instead of quietly missing
// it, and the exclusion is markup that already exists rather than a roster to
// maintain: a field declaring `inputmode` is stating that digits are its
// content. Every money field in the app carries inputmode="decimal" — both the
// .money-input modal fields and the bare grid cells money-cell.js owns, which
// share no class — and the only inputmode="numeric" fields are the 2FA codes.
// type="search" (the ledger filter) and type="number" (growth %, APR, sort
// order) fall outside the selector on their own. That leaves two fields needing
// the explicit `data-allow-digits` hatch: the 2FA recovery code, and the bank
// sync setup token (a base64 string that is digits and letters by design).

const HINT_MARK = 'data-account-hint';
const HINT_TEXT = 'This looks like an account number. Finuoso never needs one — the last 4 digits are plenty.';

/**
 * Does the guard serve this element? The one definition of the rule, read by
 * both the live listener and the modal sweep.
 *
 * A predicate rather than the CSS selector it started as, because the `input`
 * listener is delegated from `document` and therefore runs on **every**
 * keystroke in the app — including all 288 money cells on a full-year tracking
 * worksheet, which the guard then declines. Two attribute lookups is measurably
 * cheaper than matching a selector carrying two `:not()` chains, and this way
 * the hot path is the *declining*.
 */
function isServed(el) {
    if (el instanceof HTMLInputElement) {
        if (el.type !== 'text') return false;
    } else if (! (el instanceof HTMLTextAreaElement)) {
        return false;
    }

    return !el.hasAttribute('inputmode') && !el.hasAttribute('data-allow-digits');
}

// An unbroken run of seven or more digits. Seven rather than six because a
// six-digit account number exists and a five-digit ZIP does not — but far more
// importantly, the masked forms users legitimately write to tell accounts apart
// ("Chase …4821", "****4821", "x4821") are four digits and must never warn.
// Punishing the safe habit is the one failure this must not have.
const PLAIN_RUN = /\d{7,}/g;

// The same thing written in groups, as a card or an IBAN is: "4111 1111 1111
// 1111", "1234-5678-9012". Validated at twelve digits rather than eight so a
// spaced pair of years ("2026 2027") stays quiet; the cost is that a spaced
// eight-digit account number is missed, which is the right way round for a
// guard that is one nudge rather than a detector.
const GROUPED_RUN = /\d{3,4}(?:[ -]\d{3,4})+/g;
const GROUPED_MIN_DIGITS = 12;

/**
 * Wired once from app.js. Every listener is delegated from `document` — the
 * convention modal-form.js, modal-scroll-lock.js and view-prefs.js follow, and
 * for the same reason: these fields live in modals that get repainted, so there
 * is nothing to re-wire and no DOM-ready wait.
 */
export function initAccountNumberHints() {
    // Live, as the value is typed or pasted.
    document.addEventListener('input', (e) => {
        if (isServed(e.target)) evaluate(e.target);
    });

    // `shown`, not `show`: the page scripts populate their modals on `show` or
    // just before calling .show(), and app.js registers before any inline
    // <script type="module"> block, so a `show` listener here would read the
    // *previous* row's value. This sweep is what surfaces an account number
    // already stored, which is most of the point — a field nobody retypes
    // would otherwise never be looked at.
    document.addEventListener('shown.bs.modal', (e) => {
        e.target.querySelectorAll('input, textarea').forEach((field) => {
            if (isServed(field)) evaluate(field);
        });
    });

    // A reused modal must not carry the last row's warning into the next open.
    document.addEventListener('hidden.bs.modal', (e) => {
        e.target.querySelectorAll('[data-account-hint-id]').forEach(clearHint);
    });
}

/**
 * Does this text contain something shaped like an account number?
 *
 * Exported for the sake of being readable and reasoned about in one place; the
 * cases it is tuned against, none of which may warn:
 *
 *   "Chase …4821" / "****4821"   masked last-4, the habit to encourage
 *   "$1234567"                    a money amount
 *   "1,250,000"                   a money amount, grouped
 *   "1234567.89"                  a money amount with cents
 *   "2026 2027"                   a list of years
 *
 * and the ones that must:
 *
 *   "483920115577"                a plain account number
 *   "4111 1111 1111 1111"         a card, spaced
 *   "1234-5678-9012"              a card, dashed
 *
 * @param {string} text
 * @returns {boolean}
 */
export function looksLikeAccountNumber(text) {
    if (!text) return false;

    for (const match of text.matchAll(PLAIN_RUN)) {
        if (isolated(text, match)) return true;
    }

    for (const match of text.matchAll(GROUPED_RUN)) {
        if (countDigits(match[0]) >= GROUPED_MIN_DIGITS && isolated(text, match)) return true;
    }

    return false;
}

/**
 * Is this run of digits standing on its own, rather than part of a number?
 *
 * This is the whole of the money exclusion, and it is done by looking at the
 * neighboring characters rather than with lookbehind, which buys nothing here
 * and carries a browser floor. A `$` or a digit in front, or a `,` or `.` on
 * either side, means the run is part of an amount — an account number is never
 * written with a thousands separator or a decimal point.
 */
function isolated(text, match) {
    const before = text[match.index - 1] ?? '';
    const after = text[match.index + match[0].length] ?? '';

    return !/[$,.\d]/.test(before) && !/[,.\d]/.test(after);
}

function countDigits(run) {
    let count = 0;
    for (let i = 0; i < run.length; i++) {
        if (run[i] >= '0' && run[i] <= '9') count++;
    }

    return count;
}

function evaluate(field) {
    if (looksLikeAccountNumber(field.value)) showHint(field);
    else clearHint(field);
}

let hintSeq = 0;

function showHint(field) {
    if (field.dataset.accountHintId) return; // already warned; nothing to redraw

    const id = `account-hint-${++hintSeq}`;
    const el = document.createElement('div');
    // .form-text, never .invalid-feedback: this is a caution and must not read
    // as a rejection — nothing was refused. -emphasis for the reason the Budget
    // Remaining rule gives, that plain .text-warning is #ffc107 and unreadable
    // as type on a light surface. Its own mark attribute keeps it clear of
    // modal-form.js's clearFormErrors(), which removes only its own; the two
    // can sit under one field at once.
    el.className = 'form-text text-warning-emphasis';
    el.id = id;
    el.setAttribute(HINT_MARK, '');
    // Dynamic role="status" announcement is uneven across screen readers, so
    // aria-describedby below is the half that is actually relied on — it is
    // read when the field takes focus, which it has, since the user is typing
    // in it. This is the belt to that's braces.
    el.setAttribute('role', 'status');
    el.textContent = HINT_TEXT;

    // Past the $ prefix rather than between it and the box — modal-form.js's
    // addFeedback() places its messages by the same rule.
    (field.closest('.input-group, .form-check') ?? field).after(el);

    field.dataset.accountHintId = id;
    const described = field.getAttribute('aria-describedby');
    field.setAttribute('aria-describedby', described ? `${described} ${id}` : id);
}

function clearHint(field) {
    const id = field.dataset.accountHintId;
    if (!id) return;

    document.getElementById(id)?.remove();
    delete field.dataset.accountHintId;

    // Only our own token comes out; a field may well have had a .form-text of
    // its own described to it before we arrived.
    const described = (field.getAttribute('aria-describedby') ?? '')
        .split(/\s+/)
        .filter((token) => token && token !== id);

    if (described.length) field.setAttribute('aria-describedby', described.join(' '));
    else field.removeAttribute('aria-describedby');
}
