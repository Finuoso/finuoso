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

// **A paycheck** is the one split whose rows add up to more than the amount and
// then come back down to it: gross pay, less what was taken out before the
// deposit landed. A deduction row is typed positive, posted positive beside a
// `deduction` flag, and stored negative by the server, so a stored negative is
// what reopens a row as one. The gross row is worked out and never typed. See
// the paycheck rule in docs/budget-planner-rules.md.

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
    // Both absent on an account that takes no pay, such as a credit card.
    const paycheckBtn = form.querySelector('#txnPaycheckBtn');
    const addDeductionBtn = form.querySelector('#txnAddDeductionBtn');
    const directionInput = form.querySelector('#txnDirection');
    const useBtns = [...form.querySelectorAll('[data-use-paycheck]')];
    const saveBox = form.querySelector('#txnPaycheckSave');
    const el = (id) => form.querySelector(`#${id}`);

    // Row indexes only ever grow within one sitting, so a deleted row leaves a
    // gap rather than renumbering its neighbours — an error keyed `splits.3.amount`
    // then still lands on the row it was about (modal-form.js's findField()).
    let nextIndex = 0;

    const inSplitMode = () => modeInput.value === '1';
    const grossRow = () => list.querySelector('.split-row[data-gross]');
    const isDeduction = (row) => row.dataset.deduction === '1';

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

    const cents = (value) => Math.round(value * 100) / 100;
    const signed = (row) => (rowAmount(row) ?? 0) * (isDeduction(row) ? -1 : 1);

    // Gross is whatever makes the rows come to the deposit. Blank when the other
    // rows already pass it, which leaves recompute() to say by how much.
    function fillGross() {
        const gross = grossRow();
        if (!gross) return;
        const others = [...list.querySelectorAll('.split-row')].filter((row) => row !== gross);
        const amount = cents(others.reduce((left, row) => left - signed(row), target()));
        gross.querySelector('.split-amount').value = amount > 0 ? amount.toFixed(2) : '';
    }

    function recompute() {
        fillGross();
        let allocated = 0;
        let taken = 0;
        for (const row of list.querySelectorAll('.split-row')) {
            syncNames(row);
            allocated += signed(row);
            if (isDeduction(row)) taken += rowAmount(row) ?? 0;
        }
        allocated = cents(allocated);
        el('txnSplitTakenRow')?.classList.toggle('d-none', !grossRow());
        if (el('txnSplitTaken')) el('txnSplitTaken').textContent = currency.format(cents(taken));
        const total = cents(target());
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

    /** @param {{id?: number|null, category_id?: number|string|null, amount?: string|number|null, deduction?: boolean, gross?: boolean}|null} split */
    function buildRow(split) {
        const deduction = Boolean(split?.deduction) || Number(split?.amount) < 0;
        const row = document.createElement('div');
        row.className = 'input-group input-group-sm mt-1 split-row';
        row.dataset.index = String(nextIndex++);
        row.innerHTML = `
            <select class="form-select split-category" data-category-picker data-split-field="category_id" aria-label="Split category">${picker.innerHTML}</select>
            <span class="input-group-text">${deduction ? '&minus;$' : '$'}</span>
            <input type="text" class="form-control split-amount text-end font-monospace" data-split-field="amount" inputmode="decimal" placeholder="0.00" aria-label="${deduction ? 'Amount taken out' : 'Split amount'}">
            <button type="button" class="btn btn-outline-danger split-delete" aria-label="Remove this split row">&times;</button>`;

        if (split?.id) {
            const id = document.createElement('input');
            id.type = 'hidden';
            id.dataset.splitField = 'id';
            id.value = String(split.id);
            row.prepend(id);
        }
        if (deduction) {
            row.dataset.deduction = '1';
            const flag = document.createElement('input');
            flag.type = 'hidden';
            flag.dataset.splitField = 'deduction';
            flag.value = '1';
            row.prepend(flag);
        }

        const category = row.querySelector('.split-category');
        const amount = row.querySelector('.split-amount');
        category.value = split?.category_id != null ? String(split.category_id) : '';
        amount.value = split?.amount != null && split.amount !== '' ? Math.abs(Number(split.amount)).toFixed(2) : '';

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
        if (split?.gross) markGross(row);

        return row;
    }

    /** The row every other one is taken from: read-only, and not removable on its own. */
    function markGross(row) {
        row.dataset.gross = '1';
        const amount = row.querySelector('.split-amount');
        amount.readOnly = true;
        amount.setAttribute('aria-label', 'Gross pay');
        row.querySelector('.input-group-text').textContent = 'Gross $';
        row.querySelector('.split-delete').remove();
    }

    const isDeposit = () => directionInput?.value === 'inflow';

    function syncPaycheck() {
        const paycheck = Boolean(grossRow());
        for (const btn of [paycheckBtn, ...useBtns]) btn?.classList.toggle('d-none', paycheck || !isDeposit());
        if (saveBox) {
            // Disabled as well as hidden, so a plain split posts none of it.
            saveBox.disabled = !paycheck;
            saveBox.classList.toggle('d-none', !paycheck);
            syncSave();
        }
        addDeductionBtn?.classList.toggle('d-none', !paycheck);
        el('txnPaycheckHint')?.classList.toggle('d-none', !paycheck);
    }

    /** Keeping these rows: as a new paycheck, which needs a schedule, or onto the one they came from. */
    function syncSave() {
        const known = el('txnPaycheckId').value !== '';
        const label = el('txnSavePaycheckLabel');
        label.textContent = known ? label.dataset.update : label.dataset.new;
        const asks = el('txnSavePaycheck').checked && !known;
        el('txnPaycheckSchedule').classList.toggle('d-none', !asks);
        el('txnPaycheckSecondDayField').classList.toggle('d-none', el('txnPaycheckFrequency').value !== 'semimonthly');
    }

    function resetSave(paycheckId = '') {
        if (!saveBox) return;
        el('txnPaycheckId').value = paycheckId;
        el('txnSavePaycheck').checked = false;
    }

    /** A saved paycheck's lines over this deposit. Gross takes whatever differs. */
    function usePaycheck(btn) {
        resetSave(btn.dataset.usePaycheck);
        enter(parseSplits(btn.dataset.lines), true);
        list.querySelector('.split-row[data-deduction] .split-amount')?.focus();
    }

    /**
     * Turning the rows on screen into a paycheck. The first becomes gross pay,
     * any other that holds a figure stays, and the lines the reader marked as
     * taken out of a paycheck are offered blank: an empty one is never posted.
     */
    function breakDown() {
        const [first, ...rest] = list.querySelectorAll('.split-row');
        for (const row of rest) if (rowAmount(row) === null) row.remove();
        if (first) markGross(first);
        else list.appendChild(buildRow({ category_id: picker.value, gross: true }));

        const used = new Set([...list.querySelectorAll('.split-category')].map((select) => select.value));
        const marked = parseSplits(splitField.dataset.payrollCategories).filter((id) => !used.has(String(id)));
        for (const id of marked.length ? marked : [null]) {
            list.appendChild(buildRow({ category_id: id, deduction: true }));
        }
        recompute();
        syncPaycheck();
        list.querySelector('.split-row[data-deduction] .split-amount')?.focus();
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

    function enter(splits, asPaycheck = false) {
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
        // Stored deductions mean a paycheck, whose gross is the first row that
        // is not one.
        const paycheck = asPaycheck || splits.some((split) => Number(split?.amount) < 0);
        const gross = paycheck ? splits.findIndex((split) => Number(split?.amount) > 0) : -1;
        if (paycheck && gross < 0) list.appendChild(buildRow({ gross: true }));
        splits.forEach((split, i) => list.appendChild(buildRow(i === gross ? { ...split, gross: true } : split)));
        recompute();
        syncPaycheck();
    }

    function leave() {
        modeInput.value = '0';
        picker.disabled = false;
        pickerField.classList.remove('d-none');
        splitField.classList.add('d-none');
        list.innerHTML = '';
        if (saveBox) saveBox.disabled = true;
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
        const wantPaycheck = modal.dataset.usePaycheck === '1';
        delete modal.dataset.usePaycheck;

        // Set before enter() so a seeded first row takes the row's own category.
        // On a split row this is the dormant category_id — what the picker offers
        // again if the reader removes the split.
        // An Add button carries a category only from Record payment.
        picker.value = data.category ?? '';
        syncSplitButton(isTransfer);
        // A deposit that already answered a payday updates that paycheck.
        resetSave(isEdit ? (data.paycheck ?? '') : '');
        if (splits.length) enter(splits);
        else if (wantSplit && !isTransfer) enter(seed(target(isEdit ? data.amount : '')));
        else leave();

        // The bills page's Break it down. A deposit already split keeps its lines.
        const known = wantPaycheck && !splits.length && !isTransfer
            ? useBtns.find((btn) => btn.dataset.usePaycheck === data.paycheck) : undefined;
        if (known) usePaycheck(known);
    });

    // Focus waits for the dialog to finish showing; Bootstrap moves focus to the
    // dialog itself on `shown`, which would take it straight back off a row.
    modal.addEventListener('shown.bs.modal', () => {
        if (!inSplitMode()) return;
        recompute();
        // The direction is the page's own field, filled after enter() ran.
        syncPaycheck();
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
        const row = last && rowAmount(last) === null && !isDeduction(last) ? last : appendDraft();
        row.querySelector('.split-category').focus();
    });

    paycheckBtn?.addEventListener('click', breakDown);
    for (const btn of useBtns) btn.addEventListener('click', () => usePaycheck(btn));
    if (saveBox) {
        el('txnSavePaycheck').addEventListener('change', syncSave);
        el('txnPaycheckFrequency').addEventListener('change', syncSave);
    }

    addDeductionBtn?.addEventListener('click', () => {
        const last = list.lastElementChild;
        const blank = last && isDeduction(last) && rowAmount(last) === null;
        const row = blank ? last : buildRow({ deduction: true });
        if (!blank) list.appendChild(row);
        recompute();
        row.querySelector('.split-category').focus();
    });

    directionInput?.addEventListener('change', () => {
        if (inSplitMode()) syncPaycheck();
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

/** The stored rows, or the marked category ids: a JSON list off a dataset, empty when it is not one. */
function parseSplits(raw) {
    if (!raw) return [];
    try {
        const splits = JSON.parse(raw);
        return Array.isArray(splits) ? splits : [];
    } catch {
        return [];
    }
}
