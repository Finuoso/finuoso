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
// Like ledger-splits.js, the show.bs.modal handler reads the trigger's dataset
// and never a field: this module binds before the page's inline script, so the
// form still holds the previous row.

/** @param {Document|HTMLElement} root */
export function initLedgerTransfers(root = document) {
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
        if (transfer && data.transferAccount) selectAccount(data.transferAccount, data.transferName);
        if (peerBox) peerBox.checked = true;
        if (unlinkForm && transfer) unlinkForm.action = `/transactions/${data.id}/unlink`;

        sync({
            editing,
            amountLocked: transfer && data.transferLocked === '1',
            accountLocked: transfer && data.transferAccountLocked === '1',
        });
    });

    /** The picker lists active accounts only, and the other side may be a closed one. */
    function selectAccount(id, name) {
        account.querySelector('[data-closed]')?.remove();
        account.value = id;
        if (account.value === id) return;
        const option = new Option(name || 'Closed account', id);
        option.dataset.closed = '';
        account.add(option);
        account.value = id;
    }

    box.addEventListener('change', () => sync());

    return { sync };
}
