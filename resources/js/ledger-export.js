// The ledger's Export modal.
//
// A module rather than the inline block the budget report's Export modal uses,
// because this one has real conditional logic — two controls disable themselves
// depending on other answers — and that is worth a test. It is wired from app.js
// on every page and guards on its own prefixed id, per the page-module rule.
//
// The URL it builds carries the ledger's *own* query parameter names, so
// "current filter" is the filter forwarded rather than translated. The server
// reads it back through the same App\Support\LedgerFilter the page used.

/**
 * @param {Document|HTMLElement} root
 * @param {(url: string) => void} navigate
 */
export function initLedgerExport(root = document, navigate = (url) => { window.location.href = url; }) {
    const modal = root.querySelector('#ledgerExportModal');
    if (!modal) return null;

    const range = () => modal.querySelector('input[name="ledgerExportRange"]:checked')?.value ?? 'all';
    const format = () => modal.querySelector('input[name="ledgerExportFormat"]:checked')?.value ?? 'csv';

    const splits = modal.querySelector('#ledgerExportSplits');
    const debitCredit = modal.querySelector('#ledgerExportDebitCredit');
    const balance = modal.querySelector('#ledgerExportBalance');
    const balanceHint = modal.querySelector('#ledgerExportBalanceHint');
    const qifNote = modal.querySelector('#ledgerExportQifNote');
    const from = modal.querySelector('#ledgerExportFrom');
    const to = modal.querySelector('#ledgerExportTo');

    // QIF has one fixed shape — splits and categories are native to the format
    // and it carries no balance column — so the three CSV toggles are disabled
    // rather than silently ignored. The running balance is disabled off any
    // timeframe but "everything" for a different reason: a running total over
    // part of a ledger is arithmetic about nothing. The server resolves both
    // rules again (LedgerExportOptions), so a hand-built URL cannot get past
    // them; this half is only so the reader is not offered a dead control.
    function sync() {
        const qif = format() === 'qif';

        [splits, debitCredit].forEach((input) => { input.disabled = qif; });
        balance.disabled = qif || range() !== 'all';
        if (balance.disabled) balance.checked = false;

        balanceHint.classList.toggle('d-none', range() === 'all');
        qifNote.classList.toggle('d-none', !qif);
    }

    function url() {
        const params = new URLSearchParams();

        if (range() === 'filter') {
            const stored = JSON.parse(modal.dataset.filterParams || '{}');
            Object.entries(stored).forEach(([key, value]) => params.set(key, value));
        } else if (range() === 'dates') {
            if (from.value) params.set('from', from.value);
            if (to.value) params.set('to', to.value);
        }

        if (format() === 'qif') {
            params.set('format', 'qif');
        } else {
            // Only the departures from the defaults are sent, so the URL stays
            // readable and the server's own defaults stay the single source of
            // what an unqualified export means.
            if (!splits.checked) params.set('splits', '0');
            if (debitCredit.checked) params.set('debit_credit', '1');
            if (balance.checked && !balance.disabled) params.set('balance', '1');
        }

        const query = params.toString();

        return query ? `${modal.dataset.exportUrl}?${query}` : modal.dataset.exportUrl;
    }

    modal.addEventListener('change', (event) => {
        // Touching either date field is a choice of the range option, not a
        // stray edit under whichever radio happens to be selected.
        if (event.target === from || event.target === to) {
            modal.querySelector('#ledgerExportRangeDates').checked = true;
        }
        sync();
    });

    modal.querySelector('#ledgerExportBtn').addEventListener('click', () => {
        const target = url();

        // Close first, both because a download leaves the page in place and
        // would otherwise leave the dialog open over it, and because the scroll
        // lock has to be released before anything navigates — see the modal
        // scroll-lock rule.
        modal.addEventListener('hidden.bs.modal', () => {
            window.releaseModalScrollLock?.();
            navigate(target);
        }, { once: true });

        const instance = window.bootstrap?.Modal.getInstance(modal);
        if (instance) instance.hide();
        else navigate(target);
    });

    sync();

    return { url, sync };
}
