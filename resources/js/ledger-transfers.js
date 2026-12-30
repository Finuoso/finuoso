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
// question this layout exists to spare. The one note is for a payment to a
// card whose purchases are already counted, under an expense category.
//
// Like ledger-splits.js, the show.bs.modal handler reads the trigger's dataset
// and never a field: this module binds before the page's inline script, so the
// form still holds the previous row.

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
    const cardNote = el('txnCardSpendNote');
    const expenses = new Set(JSON.parse(cardNote?.dataset.expenseCategories || '[]').map(String));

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
        const toCard = direction.value === 'outflow'
            ? account.selectedOptions[0]?.dataset.card === '1'
            : cardNote?.dataset.thisCard === '1';
        show(cardNote, box.checked && toCard && expenses.has(String(value)));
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
        if (transfer && data.transferAccount) selectAccount(data.transferAccount, data.transferName, data.transferCard);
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
    function selectAccount(id, name, card) {
        account.querySelector('[data-closed]')?.remove();
        account.value = id;
        if (account.value === id) return;
        const option = new Option(name || 'Closed account', id);
        option.dataset.closed = '';
        if (card === '1') option.dataset.card = '1';
        account.add(option);
        account.value = id;
    }

    box.addEventListener('change', () => {
        sync();
        syncCategory(picker?.value ?? '');
    });

    return { sync };
}
