// The ledger's bulk edit mode.
//
// A module rather than more of ledger/index.blade.php's 1,100-line inline block,
// because selection has real edge cases — a tri-state header checkbox, an
// escalation from "this page" to "everything matching the filter", and a
// rejected batch that must not cost the reader the selection they built — and an
// inline block is a thing Vite never sees and vitest can therefore never drive.
//
// It follows initLedgerExport's shape: a root plus injected collaborators, and
// nothing that reads layout. jsdom implements none — no offsetParent, no
// getBoundingClientRect, no ResizeObserver — so a module that measured anything
// could not be tested at all.
//
// Two things it deliberately does not do. It never reaches a toolbar action by
// id: <x-toolbar-actions> renders every action *twice* (inline and in the ⋯
// menu), so `[data-toolbar-action="Select"]` is the handle and both copies get
// the listener. And it repaints by reloading rather than patching rows — the
// running balances, the pagination totals, the filter summary and the row set
// itself all move after a bulk write, and the page's own .cleared-toggle and
// .category-select handlers are bound per element at load, so a patch would have
// to rewire them. Reload is the honest answer and the one modal-form.js prefers.

import { releaseModalScrollLock } from './modal-scroll-lock';
import { initBulkRuleOffer } from './ledger-rules';

/**
 * @param {Document|HTMLElement} root
 * @param {(url: string, opts?: object) => Promise<any>} request
 * @param {() => void} reload
 */
export function initLedgerBulk(
    root = document,
    request = (...args) => window.apiFetch(...args),
    reload = () => window.location.reload(),
) {
    const card = root.querySelector('#ledgerCard');
    const bar = card?.querySelector('.ledger-bulk-bar');
    if (!card || !bar) return null;

    const table = card.querySelector('.ledger-table');
    const countEl = bar.querySelector('[data-bulk-count]');
    const selectAllBtn = bar.querySelector('[data-bulk-select-all]');
    const clearBtn = bar.querySelector('[data-bulk-clear]');
    const headerBox = card.querySelector('[data-bulk-all]');

    const total = Number(bar.dataset.bulkTotal ?? 0);
    const filter = parseFilter(bar.dataset.filterParams);

    /** Ticked row ids. Always the page's own ids — `allMatching` is the escalation. */
    const selected = new Set();
    /** True once the reader has taken the "select all N matching" offer. */
    let allMatching = false;
    /**
     * The one row a phone's category subline opened the dialog for, or null. It
     * stands in for the selection while that dialog is up and is never mixed with
     * it: the subline is hidden in the mode, and the dialog's close clears it.
     */
    let single = null;
    let inFlight = false;

    const boxes = () => [...card.querySelectorAll('[data-bulk-check]')];

    seedCategoryPicker(root);

    // Categorize's "From now on" tick (ledger-rules.js): handed the selection
    // as the dialog opens, asked for its rule as the batch is sent.
    const ruleOffer = initBulkRuleOffer(root, request);

    // A write reloads the page, and coming back *out* of the mode it was done in
    // is its own small lie: the bar disappears, so the restored scroll position is
    // off by the bar's height and the rows that just changed sit a little above
    // the fold. Carrying the mode over also matches what a reader is doing — one
    // batch is rarely the only batch — so the selection is cleared but the mode is
    // not. One-shot, and in sessionStorage rather than on the user: it survives
    // exactly the reload this module caused and nothing else, which is what keeps
    // it a mode rather than the preference the view-preference rule refuses.
    if (takeFlag(MODE_KEY)) setMode(true);

    // ------------------------------------------------------------------ mode

    for (const trigger of root.querySelectorAll('[data-toolbar-action="Select"]')) {
        trigger.addEventListener('click', () => setMode(!card.classList.contains('bulk-mode')));
    }
    bar.querySelector('[data-bulk-done]')?.addEventListener('click', () => setMode(false));

    function setMode(on) {
        card.classList.toggle('bulk-mode', on);
        if (!on) clearSelection();
    }

    // ------------------------------------------------------------- selection

    // Delegated from the card, so nothing here cares that the rows were rendered
    // by Blade rather than built in JS.
    card.addEventListener('change', (e) => {
        const box = e.target.closest('[data-bulk-check]');
        if (box) {
            toggle(Number(box.value), box.checked);
            return;
        }
        if (e.target === headerBox) {
            const on = headerBox.checked;
            for (const each of boxes()) {
                each.checked = on;
                toggle(Number(each.value), on);
            }
        }
    });

    function toggle(id, on) {
        if (on) selected.add(id);
        else {
            selected.delete(id);
            // Any untick contradicts "all of them", so the escalation drops the
            // moment the claim stops being true rather than at submit time.
            allMatching = false;
        }
        render();
    }

    selectAllBtn?.addEventListener('click', () => {
        allMatching = true;
        render();
    });

    clearBtn?.addEventListener('click', clearSelection);

    function clearSelection() {
        selected.clear();
        allMatching = false;
        for (const box of boxes()) box.checked = false;
        render();
    }

    // ---------------------------------------------------------------- render

    function render() {
        const onPage = boxes().length;
        const pageFull = onPage > 0 && selected.size === onPage;
        const count = allMatching ? total : selected.size;

        if (headerBox) {
            headerBox.checked = pageFull;
            // The tri-state a reader expects: a partial page is neither on nor off.
            headerBox.indeterminate = selected.size > 0 && !pageFull;
        }

        countEl.textContent = count === 0
            ? 'Nothing selected'
            : allMatching
                ? `All ${count} matching this filter selected`
                : `${count} selected`;

        // The offer only appears when it is a real one: the page is fully ticked
        // and there is more behind it. Shown beside three ticked rows it would be
        // an invitation to do something the reader did not ask about.
        const offer = pageFull && !allMatching && total > onPage;
        selectAllBtn.classList.toggle('d-none', !offer);
        if (offer) selectAllBtn.textContent = `Select all ${total} matching this filter`;

        clearBtn.classList.toggle('d-none', count === 0);

        for (const btn of bar.querySelectorAll('[data-bulk-open], [data-bulk-needs-selection]')) {
            btn.disabled = count === 0 || inFlight;
        }
    }

    // --------------------------------------------------------------- actions

    for (const opener of bar.querySelectorAll('[data-bulk-open]')) {
        opener.addEventListener('click', () => openModal(opener.dataset.bulkOpen));
    }

    function openModal(selector) {
        const modal = root.querySelector(selector);
        if (!modal) return;

        clearError(modal);
        const summary = modal.querySelector('[data-bulk-summary]');
        if (summary) summary.textContent = describeSelection();
        if (selector === '#bulkCategoryModal') ruleOffer?.open(selectionBody());

        window.bootstrap?.Modal.getOrCreateInstance(modal).show();
    }

    // ------------------------------------------------------ one-row entry
    //
    // Below md the Category column is gone and its fact comes back as a subline
    // under the payee (the ledger columns rule). Tapping it opens this module's
    // own category dialog for that row alone, so a phone recategorizes through
    // the same endpoint, eligibility and reload as a batch, with no second
    // picker rendered on the page.
    card.addEventListener('click', (e) => {
        const trigger = e.target.closest('[data-subline-category]');
        if (!trigger || card.classList.contains('bulk-mode')) return;

        const modal = root.querySelector('#bulkCategoryModal');
        if (!modal) return;

        single = { id: Number(trigger.dataset.sublineCategory), payee: trigger.dataset.payee ?? '' };
        const picker = modal.querySelector('#bulkCategory');
        if (picker) picker.value = trigger.dataset.category ?? '';
        openModal('#bulkCategoryModal');
    });

    root.querySelector('#bulkCategoryModal')?.addEventListener('hidden.bs.modal', (e) => {
        if (e.target.id !== 'bulkCategoryModal' || single === null) return;
        single = null;
        // A batch opens on "no choice made yet", whatever the last row held.
        const picker = e.target.querySelector('#bulkCategory');
        if (picker) picker.value = '';
    });

    function describeSelection() {
        if (single) return single.payee ? `Category for ${single.payee}.` : 'Category for this transaction.';
        const count = allMatching ? total : selected.size;
        return `${count} ${count === 1 ? 'transaction' : 'transactions'} selected.`;
    }

    for (const submit of root.querySelectorAll('[data-bulk-submit]')) {
        submit.addEventListener('click', () => {
            const action = submit.dataset.bulkSubmit;
            const modal = submit.closest('.modal');
            send(action, payloadFor(action, modal), modal);
        });
    }

    for (const item of bar.querySelectorAll('[data-bulk-cleared]')) {
        item.addEventListener('click', () => send('cleared', { cleared: item.dataset.bulkCleared === '1' }, null));
    }

    function payloadFor(action, modal) {
        if (action === 'category') {
            const value = modal.querySelector('#bulkCategory')?.value ?? '';
            // An empty option is "— Uncategorized —", a real answer rather than a
            // missing one, so it goes as an explicit null (the rule is `present`).
            const payload = { category_id: value === '' ? null : Number(value) };
            const rule = ruleOffer?.payload();
            if (rule) payload.rule = rule;

            return payload;
        }
        if (action === 'payee') {
            return { payee: modal.querySelector('#bulkPayee')?.value ?? '' };
        }
        return {};
    }

    async function send(action, payload, modal) {
        if (inFlight) return;
        inFlight = true;
        render();

        const body = { action, ...payload, ...selectionBody() };

        try {
            const result = await request(bulkUrl(), { method: 'POST', body });
            // The toast is spent by the reload, so it is stored for the page that
            // comes back rather than shown to a document about to be replaced. The
            // mode rides along beside it for the same one reload — see setMode's
            // note above.
            stashMessage(result?.message);
            // A one-row edit from the subline was never in the mode, so it does
            // not come back in it.
            if (!single) setFlag(MODE_KEY);
            // Before the reload, never after: the modal that is still open has the
            // page pinned with <body> out of flow, so window.scrollY reads 0 and
            // that zero is the position the browser files away to restore. Without
            // this the ledger comes back at the *top* — and since a bulk edit is
            // something you scroll down to do, the reader lands on fifty rows they
            // did not touch and reads a write that worked as a write that did
            // nothing. See modal-scroll-lock.js and modal-form.js's navigate().
            releaseModalScrollLock();
            reload();
        } catch (err) {
            inFlight = false;
            render();
            // The selection and the mode both survive: a rejected batch must not
            // cost the reader the fifty ticks they just made.
            if (modal) showError(modal, err?.message);
            else window.showToast?.(err?.message || 'Could not apply that change.', { variant: 'danger' });
        }
    }

    function selectionBody() {
        if (single) return { ids: [single.id] };
        return allMatching
            ? { all: true, filter }
            : { ids: [...selected] };
    }

    function bulkUrl() {
        // Derived from the page's own URL rather than injected, so it cannot
        // disagree with the account whose rows are on screen.
        const match = window.location.pathname.match(/^\/accounts\/(\d+)\/ledger/);
        return `/accounts/${match?.[1] ?? ''}/transactions/bulk`;
    }

    render();

    return { setMode, selected, render, single: () => single };
}

function parseFilter(raw) {
    try {
        return JSON.parse(raw || '{}');
    } catch {
        return {};
    }
}

/**
 * Fill the bulk category picker from the transaction modal's own, rather than
 * rendering a fourth <x-category-options> on this page — CategoryOptionsTest
 * counts grouped option labels exactly, and ledger-splits.js's rows clone for the same
 * reason. If the source picker is missing the action disables itself rather than
 * offering an empty list.
 */
function seedCategoryPicker(root) {
    const target = root.querySelector('#bulkCategory');
    const source = root.querySelector('#txnCategory');
    if (!target) return;

    if (!source) {
        target.disabled = true;
        return;
    }

    target.innerHTML = source.innerHTML;
    // The transaction modal's picker may carry a selection; this one always opens
    // on "no choice made yet".
    target.value = '';
}

function showError(modal, message) {
    const box = modal.querySelector('[data-bulk-error]');
    if (!box) return;
    box.textContent = message || 'Could not apply that change.';
    box.classList.remove('d-none');
}

function clearError(modal) {
    const box = modal.querySelector('[data-bulk-error]');
    box?.classList.add('d-none');
}

const MODE_KEY = 'finuoso-bulk-mode';

function stashMessage(message) {
    if (!message) return;
    try {
        window.sessionStorage?.setItem('finuoso-bulk-message', message);
    } catch {
        // Private mode, blocked site data — the write landed either way, and a
        // missing confirmation is not worth failing the reload over.
    }
}

/** Leave a one-shot note for the page this reload is about to produce. */
function setFlag(key) {
    try {
        window.sessionStorage?.setItem(key, '1');
    } catch {
        // Same tolerance as stashMessage: losing the note costs a nicety, and
        // throwing here would cost the reload.
    }
}

/** Read a one-shot note and spend it, so only the very next load sees it. */
function takeFlag(key) {
    try {
        const found = window.sessionStorage?.getItem(key) === '1';
        if (found) window.sessionStorage.removeItem(key);

        return found;
    } catch {
        return false;
    }
}

/**
 * Show the message the write before this reload left behind. Separate from
 * initLedgerBulk so a page with no bulk bar (an empty ledger you just emptied)
 * still reports what happened.
 */
export function flushBulkMessage(showToast = window.showToast) {
    let message = null;
    try {
        message = window.sessionStorage?.getItem('finuoso-bulk-message');
        if (message) window.sessionStorage.removeItem('finuoso-bulk-message');
    } catch {
        return;
    }
    if (message) showToast?.(message);
}
