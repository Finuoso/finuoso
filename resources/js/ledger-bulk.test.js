// The ledger's bulk edit selection model.
//
// The PHP suite renders the Blade this module drives and never runs a line of
// it, so this file is the only cover these branches have. The server enforces
// every *rule* again (TransactionBulkController, TransactionBulkEditor); what is
// tested here is the half that decides what the reader is offered and what the
// request says — a claim to have selected 213 rows is one this module makes
// alone, and getting it wrong would delete the wrong things.

import { beforeEach, describe, expect, test, vi } from 'vitest';
import { initLedgerBulk } from './ledger-bulk';
import { releaseModalScrollLock } from './modal-scroll-lock';

vi.mock('./modal-scroll-lock', () => ({ releaseModalScrollLock: vi.fn() }));

function mount({ rows = 3, total = 3 } = {}) {
    document.body.innerHTML = `
        <button data-toolbar-action="Select">Select</button>
        <button data-toolbar-action="Select">Select</button>
        <div id="ledgerCard" class="ledger-card">
            <div class="ledger-bulk-bar"
                 data-filter-params='{"search":"dining"}'
                 data-bulk-total="${total}">
                <span data-bulk-count></span>
                <button data-bulk-select-all class="d-none"></button>
                <button data-bulk-clear class="d-none">Clear selection</button>
                <button data-bulk-open="#bulkDeleteModal" disabled>Delete</button>
                <button data-bulk-needs-selection disabled>Mark</button>
                <button data-bulk-cleared="1">Cleared</button>
                <button data-bulk-done>Done</button>
            </div>
            <table class="ledger-table">
                <thead><tr><th class="bulk-col">
                    <input type="checkbox" data-bulk-all>
                </th></tr></thead>
                <tbody>
                    ${Array.from({ length: rows }, (_, i) => `
                        <tr><td class="bulk-col">
                            <input type="checkbox" data-bulk-check value="${i + 1}">
                        </td><td><button type="button" data-subline-category="${i + 1}"
                                    data-category="4" data-payee="Payee ${i + 1}">Food</button></td></tr>`).join('')}
                </tbody>
            </table>
        </div>
        <div class="modal" id="bulkDeleteModal">
            <p data-bulk-summary></p>
            <div data-bulk-error class="d-none"></div>
            <button data-bulk-submit="delete">Delete</button>
        </div>
        <select id="txnCategory"><option value="">— Uncategorized —</option><option value="4">Food</option><option value="9">Fuel</option></select>
        <div class="modal" id="bulkCategoryModal">
            <p data-bulk-summary></p>
            <div data-bulk-error class="d-none"></div>
            <select id="bulkCategory"></select>
            <button data-bulk-submit="category">Set category</button>
        </div>`;

    return document.getElementById('ledgerCard');
}

const tick = (value) => {
    const box = document.querySelector(`[data-bulk-check][value="${value}"]`);
    box.checked = !box.checked;
    box.dispatchEvent(new Event('change', { bubbles: true }));
};

const header = () => document.querySelector('[data-bulk-all]');
const count = () => document.querySelector('[data-bulk-count]').textContent;
const offer = () => document.querySelector('[data-bulk-select-all]');

beforeEach(() => {
    // jsdom has no Bootstrap; the module only ever asks it to show a dialog.
    window.bootstrap = { Modal: { getOrCreateInstance: () => ({ show: vi.fn() }) } };
    window.showToast = vi.fn();
    releaseModalScrollLock.mockReset();
    window.sessionStorage.clear();
});

describe('initLedgerBulk', () => {
    test('returns null on a page with no bulk bar', () => {
        document.body.innerHTML = '<div></div>';
        expect(initLedgerBulk()).toBeNull();
    });

    test('every copy of the toolbar action toggles the mode', () => {
        const card = mount();
        initLedgerBulk(document, vi.fn(), vi.fn());

        // <x-toolbar-actions> renders each action twice; reaching one by id would
        // leave the ⋯ menu's copy dead below md.
        const [inline, menu] = document.querySelectorAll('[data-toolbar-action="Select"]');

        inline.click();
        expect(card.classList.contains('bulk-mode')).toBe(true);
        menu.click();
        expect(card.classList.contains('bulk-mode')).toBe(false);
    });

    test('leaving the mode clears the selection', () => {
        const card = mount();
        initLedgerBulk(document, vi.fn(), vi.fn());

        document.querySelector('[data-toolbar-action="Select"]').click();
        tick(1);
        expect(count()).toBe('1 selected');

        document.querySelector('[data-bulk-done]').click();
        expect(card.classList.contains('bulk-mode')).toBe(false);
        expect(count()).toBe('Nothing selected');
        expect(document.querySelector('[data-bulk-check][value="1"]').checked).toBe(false);
    });

    test('the header checkbox is tri-state', () => {
        mount({ rows: 3 });
        initLedgerBulk(document, vi.fn(), vi.fn());

        tick(1);
        expect(header().indeterminate).toBe(true);
        expect(header().checked).toBe(false);

        tick(2);
        tick(3);
        expect(header().indeterminate).toBe(false);
        expect(header().checked).toBe(true);
    });

    test('the header checkbox ticks and unticks the whole page', () => {
        mount({ rows: 3 });
        initLedgerBulk(document, vi.fn(), vi.fn());

        header().checked = true;
        header().dispatchEvent(new Event('change', { bubbles: true }));
        expect(count()).toBe('3 selected');

        header().checked = false;
        header().dispatchEvent(new Event('change', { bubbles: true }));
        expect(count()).toBe('Nothing selected');
    });

    test('the escalation offer appears only when the page is full and more remains', () => {
        mount({ rows: 3, total: 213 });
        initLedgerBulk(document, vi.fn(), vi.fn());

        tick(1);
        expect(offer().classList.contains('d-none')).toBe(true);

        tick(2);
        tick(3);
        expect(offer().classList.contains('d-none')).toBe(false);
        expect(offer().textContent).toBe('Select all 213 matching this filter');
    });

    test('no offer when the page already holds everything', () => {
        mount({ rows: 3, total: 3 });
        initLedgerBulk(document, vi.fn(), vi.fn());

        tick(1);
        tick(2);
        tick(3);
        expect(offer().classList.contains('d-none')).toBe(true);
    });

    test('taking the offer reports the filtered total, and any untick withdraws it', () => {
        mount({ rows: 3, total: 213 });
        initLedgerBulk(document, vi.fn(), vi.fn());

        tick(1); tick(2); tick(3);
        offer().click();
        expect(count()).toBe('All 213 matching this filter selected');

        // Unticking contradicts the claim, so it drops immediately rather than at
        // submit time — otherwise the next action would hit 213 rows on the
        // strength of a statement no longer on screen.
        tick(2);
        expect(count()).toBe('2 selected');
    });

    test('the request carries the ticked ids in page mode', async () => {
        mount({ rows: 3, total: 213 });
        const request = vi.fn().mockResolvedValue({ message: 'Deleted 2 transactions' });
        initLedgerBulk(document, request, vi.fn());

        tick(1);
        tick(2);
        document.querySelector('[data-bulk-submit="delete"]').click();
        await vi.waitFor(() => expect(request).toHaveBeenCalled());

        expect(request.mock.calls[0][1].body).toEqual({ action: 'delete', ids: [1, 2] });
    });

    /**
     * Its own instance rather than a second submit on the one above: a successful
     * write deliberately leaves the module in flight, because the page is
     * reloading and a second batch fired into a document about to be replaced is
     * a write nobody can see the result of.
     */
    test('the request carries the forwarded filter in all mode, not a list of ids', async () => {
        mount({ rows: 3, total: 213 });
        const request = vi.fn().mockResolvedValue({ message: 'Deleted 213 transactions' });
        initLedgerBulk(document, request, vi.fn());

        tick(1);
        tick(2);
        tick(3);
        offer().click();
        document.querySelector('[data-bulk-submit="delete"]').click();
        await vi.waitFor(() => expect(request).toHaveBeenCalled());

        expect(request.mock.calls[0][1].body).toEqual({
            action: 'delete',
            all: true,
            filter: { search: 'dining' },
        });
    });

    test('a second submit is refused while the first is still in flight', async () => {
        mount();
        const request = vi.fn().mockResolvedValue({ message: 'Deleted 1 transaction' });
        initLedgerBulk(document, request, vi.fn());

        tick(1);
        const submit = document.querySelector('[data-bulk-submit="delete"]');
        submit.click();
        submit.click();
        await vi.waitFor(() => expect(request).toHaveBeenCalled());

        expect(request).toHaveBeenCalledTimes(1);
    });

    test('a successful write reloads', async () => {
        mount();
        const reload = vi.fn();
        initLedgerBulk(document, vi.fn().mockResolvedValue({ message: 'Deleted 1 transaction' }), reload);

        tick(1);
        document.querySelector('[data-bulk-submit="delete"]').click();
        await vi.waitFor(() => expect(reload).toHaveBeenCalled());
    });

    /**
     * The scroll lock has to come off *before* the reload, and the ordering is the
     * whole assertion. An open modal pins <body> out of flow, so window.scrollY
     * reads 0 and that zero is what the browser restores to — meaning a ledger you
     * scrolled down to edit comes back at the top, showing fifty rows you did not
     * touch. It shipped that way once and read as "the bulk edit did nothing",
     * because the only visible evidence of a write that had in fact landed was off
     * screen. Nothing else catches this: every assertion about the data still
     * passes.
     */
    test('the scroll lock is released before the reload, not after', async () => {
        mount();
        const order = [];
        releaseModalScrollLock.mockImplementation(() => order.push('release'));
        const reload = vi.fn(() => order.push('reload'));
        initLedgerBulk(document, vi.fn().mockResolvedValue({ message: 'Deleted 1 transaction' }), reload);

        tick(1);
        document.querySelector('[data-bulk-submit="delete"]').click();
        await vi.waitFor(() => expect(reload).toHaveBeenCalled());

        expect(order).toEqual(['release', 'reload']);
    });

    /**
     * The mode has to survive the reload it caused, and only that one. Coming back
     * out of it removes the bar, which shifts the restored scroll position by the
     * bar's height and tucks the rows that just changed above the fold — the same
     * "did that do anything?" the scroll lock caused, in miniature.
     */
    test('the mode is restored on the page the write reloads into', async () => {
        mount();
        initLedgerBulk(document, vi.fn().mockResolvedValue({ message: 'ok' }), vi.fn());

        document.querySelector('[data-toolbar-action="Select"]').click();
        tick(1);
        document.querySelector('[data-bulk-submit="delete"]').click();
        await vi.waitFor(() => expect(window.sessionStorage.getItem('finuoso-bulk-mode')).toBe('1'));

        // The reload: a fresh document, and the module wired over it again.
        const card = mount();
        expect(card.classList.contains('bulk-mode')).toBe(false);
        initLedgerBulk(document, vi.fn(), vi.fn());
        expect(card.classList.contains('bulk-mode')).toBe(true);
    });

    test('the restored mode is spent, so the load after it is ordinary', () => {
        window.sessionStorage.setItem('finuoso-bulk-mode', '1');

        const first = mount();
        initLedgerBulk(document, vi.fn(), vi.fn());
        expect(first.classList.contains('bulk-mode')).toBe(true);

        const second = mount();
        initLedgerBulk(document, vi.fn(), vi.fn());
        expect(second.classList.contains('bulk-mode')).toBe(false);
    });

    test('a rejected write leaves the mode unstashed', async () => {
        mount();
        initLedgerBulk(document, vi.fn().mockRejectedValue(new Error('nope')), vi.fn());

        tick(1);
        document.querySelector('[data-bulk-submit="delete"]').click();
        await vi.waitFor(() => {
            expect(document.querySelector('[data-bulk-error]').classList.contains('d-none')).toBe(false);
        });

        // Nothing reloaded, so there is no next page to leave a note for.
        expect(window.sessionStorage.getItem('finuoso-bulk-mode')).toBeNull();
    });

    test('a rejected write leaves the page where it is', async () => {
        mount();
        initLedgerBulk(document, vi.fn().mockRejectedValue(new Error('nope')), vi.fn());

        tick(1);
        document.querySelector('[data-bulk-submit="delete"]').click();
        await vi.waitFor(() => {
            expect(document.querySelector('[data-bulk-error]').classList.contains('d-none')).toBe(false);
        });

        // The modal stays open so the reader can retry, so the lock must stay on —
        // releasing it here would drop the page back behind an open dialog.
        expect(releaseModalScrollLock).not.toHaveBeenCalled();
    });

    test('a rejected write keeps the selection and does not reload', async () => {
        mount();
        const reload = vi.fn();
        const request = vi.fn().mockRejectedValue(Object.assign(new Error('That category no longer exists.')));
        initLedgerBulk(document, request, reload);

        tick(1);
        tick(2);
        document.querySelector('[data-bulk-submit="delete"]').click();

        await vi.waitFor(() => {
            expect(document.querySelector('[data-bulk-error]').classList.contains('d-none')).toBe(false);
        });

        expect(reload).not.toHaveBeenCalled();
        // Fifty ticks are not something a failed request gets to spend.
        expect(count()).toBe('2 selected');
        expect(document.querySelector('[data-bulk-error]').textContent).toBe('That category no longer exists.');
    });

    test('marking cleared acts straight from the menu with no modal', async () => {
        mount();
        const request = vi.fn().mockResolvedValue({ message: 'Marked 1 transaction' });
        const reload = vi.fn();
        initLedgerBulk(document, request, reload);

        tick(1);
        document.querySelector('[data-bulk-cleared="1"]').click();
        await vi.waitFor(() => expect(request).toHaveBeenCalled());

        expect(request.mock.calls[0][1].body).toEqual({ action: 'cleared', cleared: true, ids: [1] });
        // The reload is what brings the header's Cleared figure up to date.
        await vi.waitFor(() => expect(reload).toHaveBeenCalled());
    });

    test('the action buttons are dead until something is selected', () => {
        mount();
        initLedgerBulk(document, vi.fn(), vi.fn());

        const del = document.querySelector('[data-bulk-open]');
        expect(del.disabled).toBe(true);

        tick(1);
        expect(del.disabled).toBe(false);

        tick(1);
        expect(del.disabled).toBe(true);
    });

    /**
     * A fourth <x-category-options> render on the ledger would break
     * CategoryOptionsTest, which counts grouped labels exactly — so the picker is
     * cloned from the transaction modal's own, the same move ledger-splits.js's rows make.
     */
    test('the category picker is cloned from the transaction modal', () => {
        mount();
        initLedgerBulk(document, vi.fn(), vi.fn());

        const picker = document.getElementById('bulkCategory');
        expect(picker.querySelectorAll('option')).toHaveLength(3);
        expect(picker.value).toBe('');
        expect(picker.disabled).toBe(false);
    });

    /**
     * Below md a row's category is a subline that opens this module's own dialog
     * for that one row — the same endpoint and reload as a batch, never mixed with
     * a ticked selection, and never leaving the page in bulk mode afterwards.
     */
    describe('the one-row subline entry', () => {
        const subline = (id) => document.querySelector(`[data-subline-category="${id}"]`);
        const submitCategory = () => document.querySelector('[data-bulk-submit="category"]').click();

        test('opens the category dialog for that row, on its current category', () => {
            mount();
            initLedgerBulk(document, vi.fn(), vi.fn());

            subline(2).click();

            expect(document.getElementById('bulkCategory').value).toBe('4');
            expect(document.querySelector('#bulkCategoryModal [data-bulk-summary]').textContent)
                .toBe('Category for Payee 2.');
        });

        test('posts that one id, whatever else is ticked, and does not carry the mode', async () => {
            mount();
            const request = vi.fn().mockResolvedValue({ message: 'Categorized 1' });
            const reload = vi.fn();
            initLedgerBulk(document, request, reload);

            subline(3).click();
            document.getElementById('bulkCategory').value = '9';
            submitCategory();
            await vi.waitFor(() => expect(reload).toHaveBeenCalled());

            expect(request.mock.calls[0][1].body).toEqual({ action: 'category', category_id: 9, ids: [3] });
            expect(window.sessionStorage.getItem('finuoso-bulk-mode')).toBeNull();
        });

        /**
         * Categorize's "From now on" tick (ledger-rules.js) is handed the
         * selection as the dialog opens and rides on the batch it is sent with.
         */
        test('a ticked rule offer travels with the batch', async () => {
            mount();
            document.querySelector('#bulkCategoryModal').insertAdjacentHTML('beforeend', `
                <div class="d-none" data-bulk-rule data-derive-url="/accounts/7/rules/derive">
                    <input type="checkbox" data-bulk-rule-on>
                    <div class="d-none" data-bulk-rule-body><div data-rule-fields data-reach-url="/r">
                        <input data-rule-pattern><select data-rule-match-field><option value="payee">payee</option></select>
                        <div data-rule-reach></div>
                        <div class="d-none" data-rule-waiting><input type="checkbox" checked data-rule-file-waiting><label data-rule-waiting-label></label></div>
                    </div></div>
                </div>`);
            const request = vi.fn(async (url) => (url.includes('derive') ? { pattern: 'Payee', payees: 1 } : { message: 'Categorized 1' }));
            const reload = vi.fn();
            initLedgerBulk(document, request, reload);

            subline(3).click();
            await vi.waitFor(() => expect(document.querySelector('[data-bulk-rule]').classList.contains('d-none')).toBe(false));
            expect(request.mock.calls[0]).toEqual(['/accounts/7/rules/derive', { method: 'POST', body: { ids: [3] } }]);

            document.querySelector('[data-bulk-rule-on]').checked = true;
            document.getElementById('bulkCategory').value = '9';
            submitCategory();
            await vi.waitFor(() => expect(reload).toHaveBeenCalled());

            expect(request.mock.calls.at(-1)[1].body).toEqual({
                action: 'category', category_id: 9, ids: [3],
                rule: { pattern: 'Payee', match_field: 'payee', file_waiting: false },
            });
        });

        test('closing the dialog hands it back to the selection', async () => {
            mount();
            const request = vi.fn().mockResolvedValue({ message: 'ok' });
            const bulk = initLedgerBulk(document, request, vi.fn());

            subline(1).click();
            expect(bulk.single()).toEqual({ id: 1, payee: 'Payee 1' });

            const modal = document.getElementById('bulkCategoryModal');
            modal.dispatchEvent(new Event('hidden.bs.modal', { bubbles: true }));
            expect(bulk.single()).toBeNull();
            expect(document.getElementById('bulkCategory').value).toBe('');

            bulk.setMode(true);
            tick(1);
            tick(2);
            submitCategory();
            await vi.waitFor(() => expect(request).toHaveBeenCalled());
            expect(request.mock.calls[0][1].body.ids).toEqual([1, 2]);
        });

        test('does nothing in bulk mode, where the row is a checkbox', () => {
            const card = mount();
            const bulk = initLedgerBulk(document, vi.fn(), vi.fn());

            bulk.setMode(true);
            subline(1).click();

            expect(card.classList.contains('bulk-mode')).toBe(true);
            expect(bulk.single()).toBeNull();
        });
    });

    test('the category action disables itself when there is no picker to clone', () => {
        mount();
        document.getElementById('txnCategory').remove();
        initLedgerBulk(document, vi.fn(), vi.fn());

        expect(document.getElementById('bulkCategory').disabled).toBe(true);
    });
});
