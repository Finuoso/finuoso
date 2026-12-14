// The split editor inside the ledger's Add/Edit Transaction modal.
//
// Split rows are ordinary fields of #transactionForm — `split_mode` plus
// `splits[n][id|category_id|amount]` — posted with the transaction on its own
// Save and written in the same database transaction (TransactionController).
// That is the whole design. The editor used to be a second modal that committed
// its batch the moment *its* Save was pressed, which is why it could not be
// nested in a form that writes nothing until Save: a cancelled transaction edit
// would have left split rows written behind it. Posting with the form dissolves
// that reason instead of routing around it, so Cancel discards everything and
// there is no modal-from-a-modal with no way back. See the split editor rule in
// docs/frontend-rules.md.
//
// A module rather than more of ledger/index.blade.php's inline block so vitest
// can drive it; the injected-root shape is initLedgerBulk's. It reads no layout.
//
// Two things it relies on the page for. The row triggers ("— Split —" in a
// row's picker, the split-summary link) open the modal with the row's Edit
// button as relatedTarget and set `data-open-split` on the modal, which this
// module spends on the next show. And every row's category select is cloned
// from #txnCategory rather than rendered — a further category-options render on
// this page is another copy of every grouped label, which CategoryOptionsTest
// counts exactly.
//
// Its show.bs.modal handler reads the *trigger's* dataset, never a field the
// page's own handler fills: app.js is a head module and normally runs before
// the page's inline script, so this listener fires first and the form still
// holds the previous transaction. That is also why the Category slot — picker
// value included — is filled here and nowhere else.

import { cleanMoneyValue } from './money-input';

const currency = new Intl.NumberFormat('en-US', { style: 'currency', currency: 'USD' });

/** @param {Document|HTMLElement} root */
export function initLedgerSplits(root = document) {
    const modal = root.querySelector('#transactionModal');
    const form = root.querySelector('#transactionForm');
    const picker = form?.querySelector('#txnCategory');
    const list = form?.querySelector('#txnSplitList');
    if (!modal || !form || !picker || !list) return null;

    const pickerField = form.querySelector('#txnCategoryField');
    const splitField = form.querySelector('#txnSplitField');
    const modeInput = form.querySelector('#txnSplitMode');
    const amountInput = form.querySelector('#txnAmount');
    const transferBox = form.querySelector('#txnIsTransfer');
    const splitBtn = form.querySelector('#txnSplitBtn');
    const addBtn = form.querySelector('#txnAddSplitBtn');
    const removeBtn = form.querySelector('#txnRemoveSplitBtn');
    const el = (id) => form.querySelector(`#${id}`);

    // Row indexes only ever grow within one sitting, so a deleted row leaves a
    // gap rather than renumbering its neighbours — an error keyed `splits.3.amount`
    // then still lands on the row it was about (modal-form.js's findField()).
    let nextIndex = 0;

    const inSplitMode = () => modeInput.value === '1';

    /** The transaction's own amount, always positive — splits allocate into it. */
    function target(raw = amountInput?.value ?? '') {
        const value = parseFloat(cleanMoneyValue(String(raw)));
        return Number.isFinite(value) ? Math.abs(value) : 0;
    }

    function rowAmount(row) {
        const value = parseFloat(cleanMoneyValue(row.querySelector('.split-amount').value));
        return Number.isFinite(value) ? value : null;
    }

    // A row with no amount is not information worth storing, so it is not
    // posted at all: its fields lose their names rather than being disabled,
    // which would also stop the reader typing into them.
    function syncNames(row) {
        const posted = rowAmount(row) !== null;
        for (const field of row.querySelectorAll('[data-split-field]')) {
            if (posted) field.name = `splits[${row.dataset.index}][${field.dataset.splitField}]`;
            else field.removeAttribute('name');
        }
    }

    function recompute() {
        let allocated = 0;
        for (const row of list.querySelectorAll('.split-row')) {
            syncNames(row);
            allocated += rowAmount(row) ?? 0;
        }
        allocated = Math.round(allocated * 100) / 100;
        const total = Math.round(target() * 100) / 100;
        const unallocated = Math.round((total - allocated) * 100) / 100;
        const over = allocated > total;

        el('txnSplitTarget').textContent = currency.format(total);
        el('txnSplitAllocated').textContent = currency.format(allocated);
        const unallocatedEl = el('txnSplitUnallocated');
        unallocatedEl.textContent = currency.format(Math.abs(unallocated));
        unallocatedEl.dataset.raw = String(unallocated);
        // Both are !important utilities and text-muted is declared later, so it
        // has to come off for the red to show at all.
        unallocatedEl.classList.toggle('text-muted', !over);
        unallocatedEl.classList.toggle('text-danger', over);
        unallocatedEl.classList.toggle('fw-bold', over);
        el('txnSplitUnallocatedLabel').textContent = over ? 'Over by' : 'Unallocated';
        addBtn.disabled = over;

        return { allocated, unallocated, over };
    }

    /** @param {{id?: number|null, category_id?: number|string|null, amount?: string|number|null}|null} split */
    function buildRow(split) {
        const row = document.createElement('div');
        row.className = 'input-group input-group-sm mt-1 split-row';
        row.dataset.index = String(nextIndex++);
        row.innerHTML = `
            <select class="form-select split-category" data-category-picker data-split-field="category_id" aria-label="Split category">${picker.innerHTML}</select>
            <span class="input-group-text">$</span>
            <input type="text" class="form-control split-amount text-end font-monospace" data-split-field="amount" inputmode="decimal" placeholder="0.00" aria-label="Split amount">
            <button type="button" class="btn btn-outline-danger split-delete" aria-label="Remove this split row">&times;</button>`;

        if (split?.id) {
            const id = document.createElement('input');
            id.type = 'hidden';
            id.dataset.splitField = 'id';
            id.value = String(split.id);
            row.prepend(id);
        }

        const category = row.querySelector('.split-category');
        const amount = row.querySelector('.split-amount');
        category.value = split?.category_id != null ? String(split.category_id) : '';
        amount.value = split?.amount != null && split.amount !== '' ? Number(split.amount).toFixed(2) : '';

        amount.addEventListener('input', recompute);
        amount.addEventListener('blur', () => {
            const value = rowAmount(row);
            if (value !== null) amount.value = value.toFixed(2);
            recompute();
        });

        const del = row.querySelector('.split-delete');
        // Keeps a focused amount from blurring (and reformatting) under the click.
        del.addEventListener('mousedown', (e) => e.preventDefault());
        del.addEventListener('click', () => {
            row.remove();
            recompute();
        });

        return row;
    }

    /** A new row pre-filled with whatever is still unallocated. */
    function appendDraft() {
        const { unallocated } = recompute();
        const row = buildRow({ amount: unallocated > 0 ? unallocated : null });
        list.appendChild(row);
        recompute();

        return row;
    }

    /**
     * Turning a plain transaction into a split: the picker's category keeps the
     * whole amount as the first row, and a blank second row waits for the part
     * being split off.
     */
    function seed(amount = target()) {
        const total = amount;
        return [
            { category_id: picker.value || null, amount: total > 0 ? total : null },
            null,
        ];
    }

    function enter(splits) {
        modeInput.value = '1';
        // recompute() reads #txnAmount, which may not be filled yet when this
        // runs from show.bs.modal (see the header); `shown` recomputes again.
        // Disabled rather than hidden alone: a disabled select is not posted, and
        // the stored category_id is dormant while split rows exist.
        picker.disabled = true;
        pickerField.classList.add('d-none');
        splitField.classList.remove('d-none');
        list.innerHTML = '';
        nextIndex = 0;
        for (const split of splits) list.appendChild(buildRow(split));
        recompute();
    }

    function leave() {
        modeInput.value = '0';
        picker.disabled = false;
        pickerField.classList.remove('d-none');
        splitField.classList.add('d-none');
        list.innerHTML = '';
    }

    function syncSplitButton(isTransfer = Boolean(transferBox?.checked)) {
        // A transfer's amount is a whole-account movement; the server refuses to
        // split either leg, so the offer is withheld rather than refused.
        splitBtn.classList.toggle('d-none', isTransfer);
    }

    modal.addEventListener('show.bs.modal', (e) => {
        const data = e.relatedTarget?.dataset ?? {};
        const isEdit = data.mode === 'edit';
        const isTransfer = isEdit && data.transfer === '1';
        const splits = isEdit ? parseSplits(data.splits) : [];
        const wantSplit = modal.dataset.openSplit === '1';
        delete modal.dataset.openSplit;

        // Set before enter() so a seeded first row takes the row's own category.
        // On a split row this is the dormant category_id — what the picker offers
        // again if the reader removes the split.
        picker.value = isEdit ? (data.category ?? '') : '';
        syncSplitButton(isTransfer);
        if (splits.length) enter(splits);
        else if (wantSplit && !isTransfer) enter(seed(target(isEdit ? data.amount : '')));
        else leave();
    });

    // Focus waits for the dialog to finish showing; Bootstrap moves focus to the
    // dialog itself on `shown`, which would take it straight back off a row.
    modal.addEventListener('shown.bs.modal', () => {
        if (!inSplitMode()) return;
        recompute();
        const rows = list.querySelectorAll('.split-row');
        const last = rows[rows.length - 1];
        (rowAmount(last) === null ? last.querySelector('.split-category') : last.querySelector('.split-amount'))?.focus();
    });

    splitBtn.addEventListener('click', () => {
        enter(seed());
        list.querySelector('.split-row:last-child .split-category')?.focus();
    });

    addBtn.addEventListener('click', () => {
        const last = list.lastElementChild;
        // One blank row at a time, the same guard the old split modal had.
        const row = last && rowAmount(last) === null ? last : appendDraft();
        row.querySelector('.split-category').focus();
    });

    removeBtn.addEventListener('click', () => {
        leave();
        picker.focus();
    });

    transferBox?.addEventListener('change', () => {
        if (transferBox.checked && inSplitMode()) leave();
        syncSplitButton();
    });

    amountInput?.addEventListener('input', () => {
        if (inSplitMode()) recompute();
    });

    return { enter, leave, recompute, inSplitMode };
}

/** @returns {Array<{id: number, category_id: number|null, amount: string}>} */
function parseSplits(raw) {
    if (!raw) return [];
    try {
        const splits = JSON.parse(raw);
        return Array.isArray(splits) ? splits : [];
    } catch {
        return [];
    }
}
