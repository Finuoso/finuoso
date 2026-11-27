// The split editor inside the ledger's transaction modal.
//
// The server judges every rule again (TransactionController::validatedSplits());
// what is tested here is the half only this module decides — which rows are
// posted and under which names, what the form claims its mode is, and the live
// readout a reader rebalances against before anything is sent.

import { beforeEach, describe, expect, test } from 'vitest';
import { initLedgerSplits } from './ledger-splits';

function mount() {
    document.body.innerHTML = `
        <div class="modal" id="transactionModal">
            <form id="transactionForm">
                <input id="txnAmount" name="amount" value="">
                <input type="checkbox" id="txnIsTransfer" name="is_transfer" value="1">
                <input type="hidden" name="split_mode" id="txnSplitMode" value="0">
                <div id="txnCategoryField">
                    <select id="txnCategory" name="category_id">
                        <option value="">— Uncategorized —</option>
                        <option value="4">Groceries</option>
                        <option value="7">Household</option>
                    </select>
                    <button type="button" id="txnSplitBtn">Split</button>
                </div>
                <div id="txnSplitField" class="d-none">
                    <button type="button" id="txnRemoveSplitBtn">Remove split</button>
                    <span id="txnSplitTarget"></span>
                    <span id="txnSplitAllocated"></span>
                    <span id="txnSplitUnallocatedLabel"></span>
                    <span id="txnSplitUnallocated"></span>
                    <div id="txnSplitList"></div>
                    <button type="button" id="txnAddSplitBtn">+ Add split</button>
                </div>
            </form>
        </div>
        <button id="editBtn" data-mode="edit" data-id="9" data-amount="200.00" data-category="4" data-transfer="" data-splits="[]"></button>
        <button id="addBtn" data-mode="new"></button>`;

    return initLedgerSplits(document);
}

const $ = (sel) => document.querySelector(sel);
const rows = () => [...document.querySelectorAll('#txnSplitList .split-row')];

/** Bootstrap's show event, carrying the trigger the way data-bs-toggle does. */
function open(trigger, { amount = trigger.dataset.amount ?? '', split = false } = {}) {
    if (split) $('#transactionModal').dataset.openSplit = '1';
    const e = new Event('show.bs.modal');
    e.relatedTarget = trigger;
    $('#transactionModal').dispatchEvent(e);
    // The page's own show handler fills the amount; in the browser it may run
    // after this module's, which is exactly why 'shown' recomputes.
    $('#txnAmount').value = amount;
    $('#transactionModal').dispatchEvent(new Event('shown.bs.modal'));
}

function type(input, value) {
    input.value = value;
    input.dispatchEvent(new Event('input'));
}

/** What FormData would send, which is what the server actually reads. */
function posted() {
    return Object.fromEntries(new FormData($('#transactionForm')).entries());
}

describe('opening the modal', () => {
    beforeEach(mount);

    test('an unsplit row opens as the plain picker, set to its own category', () => {
        open($('#editBtn'));

        expect($('#txnCategory').value).toBe('4');
        expect($('#txnCategory').disabled).toBe(false);
        expect($('#txnSplitField').classList.contains('d-none')).toBe(true);
        expect(posted()).toMatchObject({ split_mode: '0', category_id: '4' });
    });

    test('a split row opens straight into the editor with its stored rows', () => {
        $('#editBtn').dataset.splits = JSON.stringify([
            { id: 11, category_id: 4, amount: '120.00' },
            { id: 12, category_id: null, amount: '80.00' },
        ]);
        open($('#editBtn'));

        expect($('#txnCategoryField').classList.contains('d-none')).toBe(true);
        expect($('#txnCategory').disabled).toBe(true);
        expect(rows()).toHaveLength(2);
        const data = posted();
        expect(data).toMatchObject({
            split_mode: '1',
            'splits[0][id]': '11', 'splits[0][category_id]': '4', 'splits[0][amount]': '120.00',
            'splits[1][id]': '12', 'splits[1][category_id]': '', 'splits[1][amount]': '80.00',
        });
        // The dormant category is disabled, so it is not sent.
        expect(data).not.toHaveProperty('category_id');
    });

    test('"— Split —" from a row seeds its category at the full amount plus a blank row', () => {
        open($('#editBtn'), { split: true });

        expect(rows()).toHaveLength(2);
        expect(rows()[0].querySelector('.split-category').value).toBe('4');
        expect(rows()[0].querySelector('.split-amount').value).toBe('200.00');
        expect(rows()[1].querySelector('.split-amount').value).toBe('');
        expect($('#transactionModal').dataset.openSplit).toBeUndefined();
    });

    test('a transfer never opens split, and hides the offer', () => {
        $('#editBtn').dataset.transfer = '1';
        open($('#editBtn'), { split: true });

        expect(posted().split_mode).toBe('0');
        expect($('#txnSplitBtn').classList.contains('d-none')).toBe(true);
    });

    test('reopening for a new transaction resets a split left from the last one', () => {
        open($('#editBtn'), { split: true });
        open($('#addBtn'), { amount: '' });

        expect(posted().split_mode).toBe('0');
        expect(rows()).toHaveLength(0);
        expect($('#txnCategory').value).toBe('');
        expect($('#txnSplitBtn').classList.contains('d-none')).toBe(false);
    });
});

describe('editing a split', () => {
    beforeEach(() => {
        mount();
        open($('#addBtn'), { amount: '100' });
        $('#txnCategory').value = '7';
        $('#txnSplitBtn').click();
    });

    test('the Split button seeds from the picker and the typed amount', () => {
        expect(rows()[0].querySelector('.split-category').value).toBe('7');
        expect(rows()[0].querySelector('.split-amount').value).toBe('100.00');
        expect($('#txnSplitUnallocated').textContent).toBe('$0.00');
    });

    test('a row with no amount is not posted at all', () => {
        const data = posted();
        expect(data['splits[0][amount]']).toBe('100.00');
        expect(Object.keys(data).some((k) => k.startsWith('splits[1]'))).toBe(false);

        type(rows()[1].querySelector('.split-amount'), '25');
        expect(posted()['splits[1][amount]']).toBe('25');
    });

    test('over-allocating reads "Over by" and withholds another row', () => {
        type(rows()[1].querySelector('.split-amount'), '30');

        expect($('#txnSplitAllocated').textContent).toBe('$130.00');
        expect($('#txnSplitUnallocatedLabel').textContent).toBe('Over by');
        expect($('#txnSplitUnallocated').textContent).toBe('$30.00');
        expect($('#txnSplitUnallocated').classList.contains('text-danger')).toBe(true);
        expect($('#txnSplitUnallocated').classList.contains('text-muted')).toBe(false);
        expect($('#txnAddSplitBtn').disabled).toBe(true);
    });

    test('changing the transaction amount moves the target live', () => {
        type(rows()[1].querySelector('.split-amount'), '30');
        type($('#txnAmount'), '130');

        expect($('#txnSplitTarget').textContent).toBe('$130.00');
        expect($('#txnSplitUnallocatedLabel').textContent).toBe('Unallocated');
        expect($('#txnAddSplitBtn').disabled).toBe(false);
    });

    test('a deleted row leaves a gap in the indexes rather than renumbering', () => {
        type(rows()[1].querySelector('.split-amount'), '0');
        rows()[0].querySelector('.split-delete').click();

        expect(rows()).toHaveLength(1);
        expect(posted()).toHaveProperty('splits[1][amount]', '0');
    });

    test('+ Add split reuses a blank last row and otherwise offers the remainder', () => {
        $('#txnAddSplitBtn').click();
        expect(rows()).toHaveLength(2);

        type(rows()[0].querySelector('.split-amount'), '60');
        type(rows()[1].querySelector('.split-amount'), '15');
        $('#txnAddSplitBtn').click();
        expect(rows()).toHaveLength(3);
        expect(rows()[2].querySelector('.split-amount').value).toBe('25.00');
    });

    test('Remove split returns to the picker and posts split_mode=0', () => {
        $('#txnRemoveSplitBtn').click();

        expect(rows()).toHaveLength(0);
        expect($('#txnCategory').disabled).toBe(false);
        expect(posted()).toMatchObject({ split_mode: '0', category_id: '7' });
    });

    test('ticking Transfer leaves split mode', () => {
        $('#txnIsTransfer').checked = true;
        $('#txnIsTransfer').dispatchEvent(new Event('change'));

        expect(posted().split_mode).toBe('0');
        expect($('#txnSplitBtn').classList.contains('d-none')).toBe(true);
    });
});

test('does nothing on a page without the transaction modal', () => {
    document.body.innerHTML = '<div></div>';
    expect(initLedgerSplits(document)).toBeNull();
});
