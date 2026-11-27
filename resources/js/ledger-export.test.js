// The ledger Export modal's two disable rules and the URL it builds.
//
// The PHP suite renders the Blade that loads this module and never runs a line
// of it, so this file is the only cover these branches have. Both rules are
// enforced again server-side (LedgerExportOptions), which is what makes them
// rules rather than UI politeness — this half only keeps the reader from being
// offered a dead control.

import { beforeEach, describe, expect, test, vi } from 'vitest';
import { initLedgerExport } from './ledger-export';

function mount({ filtered = true } = {}) {
    document.body.innerHTML = `
        <div id="ledgerExportModal"
             data-export-url="/accounts/7/export"
             data-filter-params='{"from":"2026-01-01","search":"cafe"}'>
            ${filtered ? `<input type="radio" name="ledgerExportRange" id="ledgerExportRangeFilter" value="filter" checked>` : ''}
            <input type="radio" name="ledgerExportRange" id="ledgerExportRangeDates" value="dates">
            <input type="date" id="ledgerExportFrom">
            <input type="date" id="ledgerExportTo">
            <input type="radio" name="ledgerExportRange" id="ledgerExportRangeAll" value="all" ${filtered ? '' : 'checked'}>
            <input type="radio" name="ledgerExportFormat" id="ledgerExportFormatCsv" value="csv" checked>
            <input type="radio" name="ledgerExportFormat" id="ledgerExportFormatQif" value="qif">
            <input type="checkbox" id="ledgerExportSplits" checked>
            <input type="checkbox" id="ledgerExportDebitCredit">
            <input type="checkbox" id="ledgerExportBalance">
            <div id="ledgerExportBalanceHint"></div>
            <p id="ledgerExportQifNote" class="d-none"></p>
            <button id="ledgerExportBtn"></button>
        </div>`;

    return document.getElementById('ledgerExportModal');
}

const pick = (id) => {
    document.getElementById(id).checked = true;
    document.getElementById('ledgerExportModal').dispatchEvent(new Event('change', { bubbles: true }));
};

describe('initLedgerExport', () => {
    beforeEach(() => {
        delete window.bootstrap;
    });

    test('returns null on a page without the modal', () => {
        document.body.innerHTML = '<div></div>';

        expect(initLedgerExport()).toBeNull();
    });

    test('current filter forwards the ledgers own query parameters', () => {
        mount();
        const { url } = initLedgerExport();

        expect(url()).toBe('/accounts/7/export?from=2026-01-01&search=cafe');
    });

    test('everything sends no filter parameters at all', () => {
        mount();
        const api = initLedgerExport();
        pick('ledgerExportRangeAll');

        expect(api.url()).toBe('/accounts/7/export');
    });

    test('a date range sends only the dates that were filled in', () => {
        mount();
        const api = initLedgerExport();
        document.getElementById('ledgerExportFrom').value = '2026-03-01';
        pick('ledgerExportRangeDates');

        expect(api.url()).toBe('/accounts/7/export?from=2026-03-01');
    });

    test('typing a date selects the range option rather than being ignored', () => {
        mount();
        const api = initLedgerExport();
        const from = document.getElementById('ledgerExportFrom');
        from.value = '2026-03-01';
        from.dispatchEvent(new Event('change', { bubbles: true }));

        expect(document.getElementById('ledgerExportRangeDates').checked).toBe(true);
        expect(api.url()).toBe('/accounts/7/export?from=2026-03-01');
    });

    test('only departures from the defaults reach the url', () => {
        mount();
        const api = initLedgerExport();
        pick('ledgerExportRangeAll');

        document.getElementById('ledgerExportSplits').checked = false;
        document.getElementById('ledgerExportDebitCredit').checked = true;
        pick('ledgerExportRangeAll');

        expect(api.url()).toBe('/accounts/7/export?splits=0&debit_credit=1');
    });

    test('qif disables the csv shape toggles, which have no meaning in that format', () => {
        mount();
        const api = initLedgerExport();
        pick('ledgerExportFormatQif');

        expect(document.getElementById('ledgerExportSplits').disabled).toBe(true);
        expect(document.getElementById('ledgerExportDebitCredit').disabled).toBe(true);
        expect(document.getElementById('ledgerExportQifNote').classList.contains('d-none')).toBe(false);
        expect(api.url()).toBe('/accounts/7/export?from=2026-01-01&search=cafe&format=qif');
    });

    test('the running balance is only offered when exporting everything', () => {
        mount();
        const api = initLedgerExport();
        const balance = document.getElementById('ledgerExportBalance');

        // A filtered set has holes, so a running total over it adds up to nothing.
        expect(balance.disabled).toBe(true);

        pick('ledgerExportRangeAll');
        expect(balance.disabled).toBe(false);

        balance.checked = true;
        pick('ledgerExportRangeAll');
        expect(api.url()).toBe('/accounts/7/export?balance=1');

        // Going back to a narrowed set clears it rather than leaving a ticked
        // box that the server would refuse.
        pick('ledgerExportRangeFilter');
        expect(balance.checked).toBe(false);
        expect(api.url()).toBe('/accounts/7/export?from=2026-01-01&search=cafe');
    });

    test('an unfiltered ledger defaults to everything', () => {
        mount({ filtered: false });
        const api = initLedgerExport();

        expect(api.url()).toBe('/accounts/7/export');
        expect(document.getElementById('ledgerExportBalance').disabled).toBe(false);
    });

    test('export navigates once the modal has closed, releasing the scroll lock', () => {
        const modal = mount();
        const navigate = vi.fn();
        const release = vi.fn();
        window.releaseModalScrollLock = release;

        const hide = vi.fn(() => modal.dispatchEvent(new Event('hidden.bs.modal')));
        window.bootstrap = { Modal: { getInstance: () => ({ hide }) } };

        initLedgerExport(document, navigate);
        document.getElementById('ledgerExportBtn').click();

        expect(hide).toHaveBeenCalled();
        expect(release).toHaveBeenCalled();
        expect(navigate).toHaveBeenCalledWith('/accounts/7/export?from=2026-01-01&search=cafe');
    });

    test('export still navigates when bootstrap is not holding an instance', () => {
        mount();
        const navigate = vi.fn();

        initLedgerExport(document, navigate);
        document.getElementById('ledgerExportBtn').click();

        expect(navigate).toHaveBeenCalledWith('/accounts/7/export?from=2026-01-01&search=cafe');
    });
});
