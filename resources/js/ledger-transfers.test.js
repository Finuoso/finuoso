// The transfer half of the ledger's transaction dialog. The server refuses all
// of this again (TransferService); what only this module decides is which fields
// a reader sees, which are locked, and that a locked amount still posts.

import { beforeEach, describe, expect, test, vi } from 'vitest';
import { categoryNote, initLedgerTransfers } from './ledger-transfers';

const $ = (sel) => document.querySelector(sel);
const hidden = (id) => $(`#${id}`).classList.contains('d-none');

let openModal;

beforeEach(() => {
    document.body.innerHTML = `
        <div class="modal" id="transactionModal"><form id="transactionForm">
            <select id="txnDirection" name="direction"><option value="outflow">Out</option><option value="inflow">In</option></select>
            <input id="txnAmount" name="amount" value="50.00">
            <div id="txnAmountLocked" class="d-none"></div>
            <div id="txnIsTransferField"><input type="checkbox" id="txnIsTransfer" name="is_transfer" value="1"></div>
            <div id="txnPayeeField"><input id="txnPayee" name="payee" required></div>
            <div id="txnTransferAccountField" class="d-none">
                <select id="txnTransferAccount" name="transfer_account_id"><option value="2" data-kind="savings">Savings</option><option value="3" data-kind="card">Card</option></select>
                <div id="txnTransferAccountLocked" class="d-none"></div><div id="txnTransferAccountHint"></div>
            </div>
            <div id="txnCategoryField"><button type="button" id="txnAddCategory" class="d-none"></button>
                <div id="txnCategoryBody"><select id="txnCategory" name="category_id"><option value="">— Uncategorized —</option>
                    <option value="5">Card payment</option><option value="6">Pension</option></select>
                    <div id="txnCategoryNote" class="d-none" data-this-kind="everyday" data-expense-categories="[5]" data-income-categories="[6]"></div></div></div>
            <div id="txnChangePeerField" class="d-none"><input type="hidden" name="change_peer" value="0">
                <input type="checkbox" id="txnChangePeer" name="change_peer" value="1" checked></div>
            <button type="submit" id="txnUnlinkBtn" class="d-none" form="txnUnlinkForm"></button>
        </form></div>
        <form id="txnUnlinkForm" action=""></form>
        <table><tr id="txn-9"><td><button data-transfer-category="9"></button><button data-mode="edit" data-id="9"></button></td></tr></table>`;
    openModal = vi.fn();
    initLedgerTransfers(document, openModal);
});

function open(data) {
    const trigger = document.createElement('button');
    Object.assign(trigger.dataset, data);
    const e = new Event('show.bs.modal');
    e.relatedTarget = trigger;
    $('#transactionModal').dispatchEvent(e);
}

const transfer = (more = {}) => ({ mode: 'edit', id: '9', transfer: '1', transferAccount: '3', transferName: 'Card', direction: 'outflow', ...more });
const posted = () => new FormData($('#transactionForm'));

describe('adding', () => {
    test('a transfer names an account instead of a payee', () => {
        open({ mode: 'new' });
        expect(hidden('txnPayeeField')).toBe(false);

        $('#txnIsTransfer').checked = true;
        $('#txnIsTransfer').dispatchEvent(new Event('change'));

        expect(hidden('txnPayeeField')).toBe(true);
        expect($('#txnPayee').required).toBe(false);
        expect(hidden('txnTransferAccountField')).toBe(false);
        expect(hidden('txnChangePeerField')).toBe(true);
        expect(hidden('txnUnlinkBtn')).toBe(true);
    });
});

describe('editing', () => {
    test('two hand-entered sides: everything is open and the other side follows', () => {
        open(transfer());

        expect(hidden('txnPayeeField')).toBe(false);
        expect($('#txnTransferAccount').value).toBe('3');
        expect($('#txnAmount').readOnly).toBe(false);
        expect(hidden('txnChangePeerField')).toBe(false);
        expect(posted().getAll('change_peer')).toEqual(['0', '1']);
        expect(hidden('txnUnlinkBtn')).toBe(false);
        expect($('#txnUnlinkForm').getAttribute('action')).toBe('/transactions/9/unlink');
    });

    test('a bank record on this side locks the amount, which still posts', () => {
        open(transfer({ transferLocked: '1' }));

        expect($('#txnAmount').readOnly).toBe(true);
        expect(posted().get('amount')).toBe('50.00');
        expect(hidden('txnAmountLocked')).toBe(false);
        expect(hidden('txnChangePeerField')).toBe(true);
        expect($('#txnTransferAccount').disabled).toBe(false);
    });

    test('a bank record on the other side locks its account too', () => {
        open(transfer({ transferLocked: '1', transferAccountLocked: '1' }));

        expect($('#txnTransferAccount').disabled).toBe(true);
        expect(posted().has('transfer_account_id')).toBe(false);
    });

    test('a closed account on the other side is still named, once', () => {
        open(transfer({ transferAccount: '7', transferName: 'Old Bank' }));
        expect($('#txnTransferAccount').selectedOptions[0].textContent).toBe('Old Bank');

        open(transfer());
        expect($('#txnTransferAccount').value).toBe('3');
        expect($('#txnTransferAccount').options).toHaveLength(2);
    });

    test('nothing carries over to the next plain row', () => {
        open(transfer({ transferLocked: '1', transferAccountLocked: '1' }));
        open({ mode: 'edit', id: '4', transfer: '' });

        expect($('#txnAmount').readOnly).toBe(false);
        expect($('#txnPayee').required).toBe(true);
        expect($('#txnDirection').disabled).toBe(false);
        expect(hidden('txnTransferAccountField')).toBe(true);
        expect(hidden('txnUnlinkBtn')).toBe(true);
    });
});

describe('category', () => {
    const pick = (value) => {
        $('#txnCategory').value = value;
        $('#txnCategory').dispatchEvent(new Event('change'));
    };

    test('a transfer without one shows the link, and the link shows the picker', () => {
        open(transfer());
        expect(hidden('txnCategoryBody')).toBe(true);
        expect(hidden('txnAddCategory')).toBe(false);

        $('#txnAddCategory').click();
        expect(hidden('txnCategoryBody')).toBe(false);
        expect(hidden('txnAddCategory')).toBe(true);
        expect($('#txnCategory').options[0].textContent).toBe('— No category —');
    });

    test('a transfer that has one, and every ordinary row, shows the picker', () => {
        open(transfer({ category: '6' }));
        expect(hidden('txnCategoryBody')).toBe(false);

        open({ mode: 'edit', id: '4', transfer: '' });
        expect(hidden('txnCategoryBody')).toBe(false);
        expect(hidden('txnAddCategory')).toBe(true);
        expect($('#txnCategory').options[0].textContent).toBe('— Uncategorized —');
    });

    test('the note follows the category, the other account and which way the money went', () => {
        const note = () => (hidden('txnCategoryNote') ? '' : $('#txnCategoryNote').textContent);
        open(transfer({ category: '5' }));
        expect(note()).toContain('already count as spending');
        expect($('#txnCategoryNote strong')).toBeNull();

        $('#txnTransferAccount').value = '2';
        $('#txnTransferAccount').dispatchEvent(new Event('change'));
        expect(note()).toBe('');
        pick('6');
        expect(note()).toBe('This takes away from your income. Moving money you already have usually needs no category.');
        expect($('#txnCategoryNote strong').textContent).toBe('This takes away from your income.');
        pick('');
        expect(note()).toBe('');

        // The same move back, read from checking and then from savings' own ledger.
        open(transfer({ category: '6', direction: 'inflow', transferAccount: '2' }));
        expect(note()).toContain('already saved');
        $('#txnCategoryNote').dataset.thisKind = 'savings';
        open(transfer({ category: '6', direction: 'outflow', transferAccount: '7', transferKind: 'everyday' }));
        expect(note()).toContain('already saved');

        // Never on an ordinary row, which may hold any category.
        open({ mode: 'edit', id: '4', transfer: '', direction: 'outflow', category: '6' });
        expect(note()).toBe('');
    });

    test.each([
        ['a card payment', 'expense', 'everyday', 'card', 'already count as spending'],
        ['a card paid from savings', 'expense', 'savings', 'card', 'already count as spending'],
        ['a mortgage payment', 'expense', 'everyday', '', ''],
        ['an HSA paying back a bill', 'expense', '', 'everyday', ''],
        ['a bonus moved to savings', 'income', 'everyday', 'savings', 'takes away from your income. Moving'],
        ['an IRA withdrawal sent back', 'income', 'everyday', '', 'takes away from your income. Moving'],
        ['income from savings', 'income', 'savings', 'everyday', 'adds to your income. Money you had already saved'],
        ['income moved to cash', 'income', 'everyday', 'everyday', 'adds to your income. Moving'],
        ['an IRA withdrawal', 'income', '', 'everyday', ''],
        ['a transfer line', '', 'everyday', 'savings', ''],
    ])('%s', (_, section, from, to, says) => {
        const note = categoryNote({ section, from, to });
        says === '' ? expect(note).toBeNull() : expect(`${note.warning} ${note.text}`).toContain(says);
    });

    test("the row's link opens that row's Edit on the picker, once", () => {
        $('[data-transfer-category]').click();
        expect(openModal).toHaveBeenCalledWith($('#transactionModal'), $('#txn-9 button[data-mode="edit"]'));

        open(transfer());
        expect(hidden('txnCategoryBody')).toBe(false);
        open(transfer());
        expect(hidden('txnCategoryBody')).toBe(true);
    });
});
