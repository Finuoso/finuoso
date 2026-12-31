// The transfer half of the ledger's transaction dialog (#transactionModal).
//
// Adding a transfer names an account and nothing else, so Payee is hidden and
// the server names both sides. Editing one is an ordinary edit of this side:
// its own date, payee and memo, with a tick for the other side to follow. What
// a bank or a file stated is not ours to change, so the amount locks when
// either side came from one, and the other account locks when that side did.
// The server decides all of it again (TransferService); the rules are in
// docs/transfer-rules.md.
//
// A transfer needs no category, so the picker waits behind "Add category"
// until it is asked for or already holds one. Nothing here says which side a
// category lands on: the server works that out, and asking would be the
// question this layout exists to spare. A note says so when a pick is likely
// to be a mistake (categoryNote below), and never stops it.
//
// Like ledger-splits.js, the show.bs.modal handler reads the trigger's dataset
// and never a field: this module binds before the page's inline script, so the
// form still holds the previous row.

/**
 * The one line a transfer's category may need, or null. `warning` is the part
 * about this pick, drawn to stand out from ordinary help text; `text` follows it.
 *
 * Kinds are AccountType::transferKind(). An IRA paying into checking gets no
 * note: that is how retirement income is meant to be recorded. The verb follows
 * TransferService::placeCategory(), where income leaving an everyday account
 * for any other counts against income.
 *
 * @param {{ section: string, from: string, to: string }} transfer
 * @returns {?{ warning: string, text: string }}
 */
export function categoryNote({ section, from, to }) {
    if (section === 'expense' && to === 'card') return { warning: '', text: 'This card’s purchases already count as spending.' };
    if (section !== 'income') return null;
    if (from === 'savings') return { warning: 'This adds to your income.', text: 'Money you had already saved usually needs no category.' };
    if (from !== 'everyday') return null;
    return {
        warning: to === 'everyday' ? 'This adds to your income.' : 'This takes away from your income.',
        text: 'Moving money you already have usually needs no category.',
    };
}

/**
 * @param {Document|HTMLElement} root
 * @param {(modal: HTMLElement, trigger: HTMLElement) => void} openModal
 */
export function initLedgerTransfers(
    root = document,
    openModal = (modal, trigger) => window.bootstrap.Modal.getOrCreateInstance(modal).show(trigger),
) {
    const modal = root.querySelector('#transactionModal');
    const box = modal?.querySelector('#txnIsTransfer');
    if (!modal || !box) return null;

    const el = (id) => modal.querySelector(`#${id}`);
    const payeeField = el('txnPayeeField');
    const payee = el('txnPayee');
    const accountField = el('txnTransferAccountField');
    const account = el('txnTransferAccount');
    const amount = el('txnAmount');
    const direction = el('txnDirection');
    const peerField = el('txnChangePeerField');
    const peerBox = el('txnChangePeer');
    const unlinkForm = root.querySelector('#txnUnlinkForm');
    const picker = el('txnCategory');
    const none = picker?.querySelector('option[value=""]');
    const noneLabel = none?.textContent;
    const addCategory = el('txnAddCategory');
    const categoryBody = el('txnCategoryBody');
    const note = el('txnCategoryNote');
    const ids = (json) => new Set(JSON.parse(json || '[]').map(String));
    const expenses = ids(note?.dataset.expenseCategories);
    const incomes = ids(note?.dataset.incomeCategories);

    const show = (node, on) => node?.classList.toggle('d-none', !on);

    function sync({ editing = false, amountLocked = false, accountLocked = false } = {}) {
        const transfer = box.checked;
        const named = !transfer || editing;

        show(payeeField, named);
        payee.required = named;
        show(accountField, transfer);
        account.required = transfer && !accountLocked;
        // Disabled, not hidden: which account it is stays worth reading, and a
        // disabled picker is not posted, which the server reads as "leave it".
        account.disabled = accountLocked;
        show(el('txnTransferAccountHint'), transfer && !editing);
        show(el('txnTransferAccountLocked'), accountLocked);

        // Read-only rather than disabled: the amount still has to post.
        amount.readOnly = amountLocked;
        show(el('txnAmountLocked'), amountLocked);

        show(peerField, transfer && editing && !amountLocked);
        show(el('txnUnlinkBtn'), transfer && editing);
    }

    /** Behind the link while a transfer has no category; always drawn otherwise. */
    function syncCategory(value, asked = false) {
        const drawn = !box.checked || asked || value !== '';
        show(categoryBody, drawn);
        show(addCategory, !drawn);
        if (none) none.textContent = box.checked ? '— No category —' : noneLabel;
        syncNote(value);
    }

    function syncNote(value = picker?.value ?? '') {
        if (!note) return;
        const here = note.dataset.thisKind ?? '';
        const there = account.selectedOptions[0]?.dataset.kind ?? '';
        const [from, to] = direction.value === 'outflow' ? [here, there] : [there, here];
        const section = expenses.has(String(value)) ? 'expense' : incomes.has(String(value)) ? 'income' : '';
        const says = box.checked ? categoryNote({ section, from, to }) : null;
        note.replaceChildren();
        if (says?.warning) {
            const strong = document.createElement('strong');
            strong.className = 'text-warning-emphasis';
            strong.textContent = says.warning;
            note.append(strong, ' ');
        }
        if (says) note.append(says.text);
        show(note, says !== null);
    }

    let focusCategory = false;

    modal.addEventListener('show.bs.modal', (e) => {
        const data = e.relatedTarget?.dataset ?? {};
        const editing = data.mode === 'edit';
        const transfer = editing && data.transfer === '1';

        box.checked = transfer;
        // A row changes kind by Unlink, never by this tick.
        box.disabled = editing;
        show(el('txnIsTransferField'), !editing);
        // Which side is which is fixed once the two rows exist.
        direction.disabled = transfer;
        direction.value = editing ? data.direction : 'outflow';
        if (transfer && data.transferAccount) selectAccount(data.transferAccount, data.transferName, data.transferKind);
        if (peerBox) peerBox.checked = true;
        if (unlinkForm && transfer) unlinkForm.action = `/transactions/${data.id}/unlink`;

        sync({
            editing,
            amountLocked: transfer && data.transferLocked === '1',
            accountLocked: transfer && data.transferAccountLocked === '1',
        });

        focusCategory = modal.dataset.openCategory === '1';
        delete modal.dataset.openCategory;
        // The row's own value, never the picker's: ledger-splits.js sets that.
        syncCategory(editing ? (data.category ?? '') : '', focusCategory);
    });

    // Bootstrap focuses the dialog itself on `shown`, so a field waits for it.
    modal.addEventListener('shown.bs.modal', () => {
        if (focusCategory) picker?.focus();
    });

    addCategory?.addEventListener('click', () => {
        syncCategory('', true);
        picker?.focus();
    });

    picker?.addEventListener('change', () => syncNote());
    account.addEventListener('change', () => syncNote());
    direction.addEventListener('change', () => syncNote());

    // The ledger row's own way in: the category, or "Add category", opens that
    // row's Edit on the picker, the way a split row's summary opens its split.
    root.addEventListener('click', (e) => {
        const link = e.target.closest?.('[data-transfer-category]');
        if (!link || link.closest('.bulk-mode')) return;
        const edit = root.querySelector(`#txn-${link.dataset.transferCategory} button[data-mode="edit"]`);
        if (!edit) return;
        modal.dataset.openCategory = '1';
        openModal(modal, edit);
    });

    /** The picker lists active accounts only, and the other side may be a closed one. */
    function selectAccount(id, name, kind) {
        account.querySelector('[data-closed]')?.remove();
        account.value = id;
        if (account.value === id) return;
        const option = new Option(name || 'Closed account', id);
        option.dataset.closed = '';
        option.dataset.kind = kind ?? '';
        account.add(option);
        account.value = id;
    }

    box.addEventListener('change', () => {
        sync();
        syncCategory(picker?.value ?? '');
    });

    return { sync };
}
