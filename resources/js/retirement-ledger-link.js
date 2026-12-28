/**
 * The retirement account modal's "Account you already track" picker
 * (retirement/partials/_account-modal.blade.php).
 *
 * While a ledger is chosen its balance is the account's balance, so the field
 * locks to it. `readOnly`, not `disabled`, which is the debt modal's reasoning:
 * a disabled field posts nothing and this one is `required`. The server reads the
 * ledger for itself whatever is posted; this is display. See the ledger link rule
 * in docs/retirement-rules.md.
 */
export function initRetirementLedgerLink(root = document) {
    const form = root.querySelector('#accountForm');
    const select = form?.querySelector('[data-ledger-link]');
    if (!select) return;

    const name = form.querySelector('#accountName');
    const balance = form.querySelector('#accountBalance');
    const hint = form.querySelector('#accountBalanceHint');
    // The name this picker filled in last, so choosing another ledger replaces
    // it and never a name the reader typed.
    let filled = '';

    const syncBalance = () => {
        const linked = select.value !== '';
        balance.readOnly = linked;
        balance.classList.toggle('derived', linked);
        hint?.classList.toggle('d-none', !linked);
        if (linked) balance.value = select.selectedOptions[0].dataset.balance;
    };

    const fillName = () => {
        if (select.value === '' || (name.value.trim() !== '' && name.value !== filled)) return;
        filled = select.selectedOptions[0].dataset.name;
        name.value = filled;
    };

    select.addEventListener('change', () => {
        syncBalance();
        fillName();
    });

    // Sent by the page's own show.bs.modal handler, once it has set the fields.
    form.addEventListener('ledger:open', (e) => {
        const { ledger, accountId, isNew } = e.detail;

        // A ledger linked to another retirement account is not on offer. Disabled
        // as well as hidden, because Safari draws a hidden option.
        select.querySelectorAll('option[data-linked-account]').forEach((option) => {
            option.hidden = option.dataset.linkedAccount !== accountId;
            option.disabled = option.hidden;
        });

        filled = '';
        select.value = ledger;
        syncBalance();
        if (isNew) fillName();
    });
}
