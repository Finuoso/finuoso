// The transfer half of the ledger's transaction dialog. The server refuses all
// of this again (TransferService); what only this module decides is which fields
// a reader sees, which are locked, and that a locked amount still posts.

import { beforeEach, describe, expect, test } from 'vitest';
import { initLedgerTransfers } from './ledger-transfers';

const $ = (sel) => document.querySelector(sel);
const hidden = (id) => $(`#${id}`).classList.contains('d-none');

beforeEach(() => {
    document.body.innerHTML = `
        <div class="modal" id="transactionModal"><form id="transactionForm">
            <select id="txnDirection" name="direction"><option value="outflow">Out</option><option value="inflow">In</option></select>
            <input id="txnAmount" name="amount" value="50.00">
            <div id="txnAmountLocked" class="d-none"></div>
            <div id="txnIsTransferField"><input type="checkbox" id="txnIsTransfer" name="is_transfer" value="1"></div>
            <div id="txnPayeeField"><input id="txnPayee" name="payee" required></div>
            <div id="txnTransferAccountField" class="d-none">
                <select id="txnTransferAccount" name="transfer_account_id"><option value="2">Savings</option><option value="3">Card</option></select>
                <div id="txnTransferAccountLocked" class="d-none"></div><div id="txnTransferAccountHint"></div>
            </div>
            <div id="txnChangePeerField" class="d-none"><input type="hidden" name="change_peer" value="0">
                <input type="checkbox" id="txnChangePeer" name="change_peer" value="1" checked></div>
            <button type="submit" id="txnUnlinkBtn" class="d-none" form="txnUnlinkForm"></button>
        </form></div>
        <form id="txnUnlinkForm" action=""></form>`;
    initLedgerTransfers(document);
});

function open(data) {
    const trigger = document.createElement('button');
    Object.assign(trigger.dataset, data);
    const e = new Event('show.bs.modal');
    e.relatedTarget = trigger;
    $('#transactionModal').dispatchEvent(e);
}

const transfer = (more = {}) => ({ mode: 'edit', id: '9', transfer: '1', transferAccount: '3', transferName: 'Card', ...more });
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
