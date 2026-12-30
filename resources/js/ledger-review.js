// The ledger's category review (#suggestionsModal): one line per merchant,
// answered Use / Not now / Never, with a "Change category…" picker beside Use.
//
// A module rather than more of ledger/index.blade.php's inline block, for the
// reason ledger-bulk.js gives: vitest can drive a module and never an inline
// script. Server half, and why each answer writes what it writes, is the
// suggestion-review rule in docs/bank-sync-rules.md.
//
// Three things it is responsible for.
//
// Each line's footnotes follow its answer. "Always" and the picker only mean
// anything beside Use, and a disabled field is not posted, so the server never
// has to be told which answer a stray tick or a stray choice belonged to.
//
// The picker is cloned from #txnCategory, never rendered — a further
// category-options render on this page breaks CategoryOptionsTest's exact count
// (ledger-bulk.js's seedCategoryPicker and the split editor clone for the same
// reason). Without a source picker the Change link is hidden rather than
// offering an empty list. The clone drops the "— Uncategorized —" placeholder:
// leaving a line uncategorized is what Not now and Never are for.
//
// Choosing another category re-labels the "always" tick, and unticks it the
// first time the choice leaves the suggested category — one correction is not
// yet evidence that the payee always belongs there (the same reason the tick
// starts off for anything but the reader's own history). The reader may tick
// it again.

/** The ledger query flag that runs the review (LedgerSuggestionController::RUN). */
const RUN = 'categorize';

/**
 * @param {Document|HTMLElement} root
 * @param {(modal: HTMLElement) => void} open
 * @param {{ location: Location, history: History }} win
 */
export function initLedgerReview(
    root = document,
    open = (modal) => window.bootstrap.Modal.getOrCreateInstance(modal).show(),
    win = window,
) {
    // A "Filed automatically" line has no answers to pick between — it stays
    // as filed unless changed — so its picker behaves as if Use were chosen.
    const groups = [...root.querySelectorAll('[data-suggestion-group], [data-filed-group], [data-remember-group], [data-payment-group]')];
    const source = root.querySelector('#txnCategory');

    groups.forEach((group) => wireGroup(group, source));

    // The manual run is a reload carrying ?categorize, and the review is what
    // the reader asked to see, so it opens by itself. The flag then leaves the
    // address bar: a later refresh is a look at the ledger, not a request to
    // run the classifier again. The save's own redirect drops it server-side.
    const modal = root.querySelector('#suggestionsModal[data-auto-open]');
    if (modal) {
        open(modal);
        const url = new URL(win.location.href);
        if (url.searchParams.has(RUN)) {
            url.searchParams.delete(RUN);
            win.history.replaceState(win.history.state, '', url.toString());
        }
    }

    return groups.length;
}

function wireGroup(group, source) {
    const always = group.querySelector('[data-suggestion-always]');
    const alwaysBox = always?.querySelector('input[type="checkbox"]');
    const alwaysName = always?.querySelector('[data-suggestion-always-category]');
    const never = group.querySelector('[data-suggestion-never]');
    const change = group.querySelector('[data-suggestion-change]');
    const openBtn = change?.querySelector('[data-suggestion-change-open]');
    const field = change?.querySelector('[data-suggestion-change-field]');
    const picker = change?.querySelector('[data-suggestion-category]');

    const suggestedName = alwaysName?.textContent ?? '';
    let opened = false;
    let untickedOnce = false;

    if (change && !source) {
        change.classList.add('d-none');
    }

    const hasAnswers = group.querySelector('input[type="radio"]') !== null;
    const answer = () => group.querySelector('input[type="radio"]:checked')?.value;

    const sync = () => {
        const using = !hasAnswers || answer() === 'use';
        if (always) {
            always.classList.toggle('d-none', !using);
            if (alwaysBox) alwaysBox.disabled = !using;
        }
        if (change && source) {
            change.classList.toggle('d-none', !using);
            if (picker) picker.disabled = !using || !opened;
        }
        never?.classList.toggle('d-none', answer() !== 'dismiss');
    };

    openBtn?.addEventListener('click', () => {
        if (!picker || !source) return;
        seed(picker, source);
        opened = true;
        openBtn.classList.add('d-none');
        field?.classList.remove('d-none');
        sync();
        picker.focus();
    });

    picker?.addEventListener('change', () => {
        const chosen = picker.value !== picker.dataset.suggested;
        if (alwaysName) {
            alwaysName.textContent = chosen
                ? (picker.selectedOptions[0]?.textContent ?? suggestedName)
                : suggestedName;
        }
        if (chosen && alwaysBox && !untickedOnce) {
            alwaysBox.checked = false;
            untickedOnce = true;
        }
    });

    group.querySelectorAll('input[type="radio"]').forEach((radio) => radio.addEventListener('change', sync));
    sync();
}

function seed(picker, source) {
    if (picker.options.length > 0) return;
    picker.innerHTML = source.innerHTML;
    [...picker.querySelectorAll('option')]
        .filter((option) => option.value === '')
        .forEach((option) => option.remove());
    picker.value = picker.dataset.suggested ?? '';
}
