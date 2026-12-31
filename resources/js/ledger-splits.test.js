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
                <select id="txnDirection" name="direction"><option value="outflow">Out</option><option value="inflow">In</option></select>
                <input type="checkbox" id="txnIsTransfer" name="is_transfer" value="1">
                <input type="hidden" name="split_mode" id="txnSplitMode" value="0">
                <div id="txnCategoryField">
                    <select id="txnCategory" name="category_id">
                        <option value="">— Uncategorized —</option>
                        <option value="4">Groceries</option>
                        <option value="7">Household</option>
                        <option value="20">Salary</option>
                        <option value="21">Tax</option>
                        <option value="22">401(k)</option>
                    </select>
                    <button type="button" id="txnSplitBtn">Split</button>
                </div>
                <div id="txnSplitField" class="d-none" data-payroll-categories="[21,22]">
                    <div id="txnSplitTakenRow" class="d-none"><span id="txnSplitTaken"></span></div>
                    <button type="button" id="txnRemoveSplitBtn">Remove split</button>
                    <span id="txnSplitTarget"></span>
                    <span id="txnSplitAllocated"></span>
                    <span id="txnSplitUnallocatedLabel"></span>
                    <span id="txnSplitUnallocated"></span>
                    <div id="txnSplitList"></div>
                    <button type="button" id="txnAddSplitBtn">+ Add split</button>
                    <button type="button" id="txnAddDeductionBtn" class="d-none">+ Add deduction</button>
                    <button type="button" id="txnPaycheckBtn" class="d-none">Break down paycheck</button>
                    <button type="button" id="useBtn" data-use-paycheck="6" class="d-none"
                        data-lines='[{"category_id":20,"amount":"5000.00"},{"category_id":21,"amount":"-1000.00"},{"category_id":22,"amount":"-500.00"}]'>Use my paycheck</button>
                    <div id="txnPaycheckHint" class="d-none"></div>
                    <fieldset id="txnPaycheckSave" class="d-none" disabled>
                        <input type="hidden" name="paycheck_id" id="txnPaycheckId">
                        <input type="checkbox" id="txnSavePaycheck" name="save_paycheck" value="1">
                        <label id="txnSavePaycheckLabel" data-new="Save as my paycheck" data-update="Save these amounts to my paycheck"></label>
                        <div id="txnPaycheckSchedule" class="d-none">
                            <select id="txnPaycheckFrequency" name="paycheck_frequency"><option value="biweekly"></option><option value="semimonthly"></option></select>
                            <div id="txnPaycheckSecondDayField" class="d-none"><select id="txnPaycheckSecondDay" name="paycheck_second_day"><option value=""></option></select></div>
                        </div>
                    </fieldset>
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

describe('breaking down a paycheck', () => {
    const amount = (row) => row.querySelector('.split-amount');
    const hidden = (sel) => $(sel).classList.contains('d-none');

    /** Bootstrap's order: this module's show handler, the page's fields, then shown. */
    function openDeposit(splits = [], direction = 'inflow') {
        Object.assign($('#editBtn').dataset, { amount: '3500.00', category: '20', splits: JSON.stringify(splits) });
        $('#txnDirection').value = direction;
        open($('#editBtn'), { split: true });
    }

    beforeEach(mount);

    test('is offered on a deposit and not on a payment', () => {
        openDeposit([], 'outflow');
        expect(hidden('#txnPaycheckBtn')).toBe(true);

        $('#txnDirection').value = 'inflow';
        $('#txnDirection').dispatchEvent(new Event('change'));
        expect(hidden('#txnPaycheckBtn')).toBe(false);
    });

    test('works gross pay out from the deposit and what was taken out', () => {
        openDeposit();
        $('#txnPaycheckBtn').click();

        // Gross on the row's own category, then the marked lines, blank.
        expect(rows().map((r) => r.querySelector('.split-category').value)).toEqual(['20', '21', '22']);
        type(amount(rows()[1]), '1000');
        type(amount(rows()[2]), '500');

        expect(amount(rows()[0]).value).toBe('5000.00');
        expect(amount(rows()[0]).readOnly).toBe(true);
        expect($('#txnSplitTaken').textContent).toBe('$1,500.00');
        expect($('#txnSplitAllocated').textContent).toBe('$3,500.00');
        expect($('#txnSplitUnallocated').textContent).toBe('$0.00');

        const data = posted();
        const deductions = Object.entries(data).filter(([key]) => key.endsWith('[deduction]'));
        expect(deductions.map(([, value]) => value)).toEqual(['1', '1']);
        expect(data[`splits[${rows()[1].dataset.index}][amount]`]).toBe('1000');
        expect(data).not.toHaveProperty(`splits[${rows()[0].dataset.index}][deduction]`);
    });

    test('a marked line left blank is not posted', () => {
        openDeposit();
        $('#txnPaycheckBtn').click();
        type(amount(rows()[1]), '1000');

        expect(Object.keys(posted()).filter((key) => key.endsWith('[amount]'))).toHaveLength(2);
    });

    test('a second kind of pay comes out of gross', () => {
        openDeposit();
        $('#txnPaycheckBtn').click();
        type(amount(rows()[1]), '1000');
        $('#txnAddSplitBtn').click();
        type(amount(rows().at(-1)), '700');

        expect(amount(rows()[0]).value).toBe('3800.00');
        type(amount(rows().at(-1)), '9000');
        expect(amount(rows()[0]).value).toBe('');
        expect($('#txnSplitUnallocatedLabel').textContent).toBe('Over by');
    });

    test('a saved paycheck reopens as one, and changing the deposit moves gross', () => {
        openDeposit([
            { id: 1, category_id: 20, amount: '5000.00' },
            { id: 2, category_id: 21, amount: '-1000.00' },
            { id: 3, category_id: 22, amount: '-500.00' },
        ]);

        expect(rows()).toHaveLength(3);
        expect(hidden('#txnPaycheckBtn')).toBe(true);
        expect(hidden('#txnAddDeductionBtn')).toBe(false);
        expect(rows().map((r) => amount(r).value)).toEqual(['5000.00', '1000.00', '500.00']);
        expect(posted()).toMatchObject({ 'splits[1][id]': '2', 'splits[1][deduction]': '1' });

        type($('#txnAmount'), '3600');
        expect(amount(rows()[0]).value).toBe('5100.00');
    });
});

describe('keeping a paycheck', () => {
    const amounts = () => rows().map((r) => r.querySelector('.split-amount').value);
    const hidden = (sel) => $(sel).classList.contains('d-none');
    function openDeposit(data = {}) {
        Object.assign($('#editBtn').dataset, { amount: '3600.00', category: '20', splits: '[]', paycheck: '', ...data });
        $('#txnDirection').value = 'inflow';
        open($('#editBtn'), { split: true });
    }

    beforeEach(mount);

    test('a plain split posts nothing about a paycheck', () => {
        openDeposit();
        expect(Object.keys(posted()).some((key) => key.includes('paycheck'))).toBe(false);
        expect(hidden('#txnPaycheckSave')).toBe(true);
    });

    test('a saved paycheck fills the lines and puts the difference on gross', () => {
        openDeposit();
        expect(hidden('#useBtn')).toBe(false);
        $('#useBtn').click();

        expect(amounts()).toEqual(['5100.00', '1000.00', '500.00']);
        expect(posted().paycheck_id).toBe('6');
        expect(posted()).not.toHaveProperty('save_paycheck');
        expect($('#txnSavePaycheckLabel').textContent).toBe('Save these amounts to my paycheck');
        expect(hidden('#useBtn')).toBe(true);
    });

    test('Break it down opens a matched deposit with its paycheck\'s lines, once', () => {
        $('#transactionModal').dataset.usePaycheck = '1';
        openDeposit({ paycheck: '6' });
        expect(amounts()).toEqual(['5100.00', '1000.00', '500.00']);
        expect(posted().paycheck_id).toBe('6');

        openDeposit({ paycheck: '6' });
        expect(posted()).not.toHaveProperty('paycheck_id');
    });

    test('Break it down leaves a deposit already split alone', () => {
        $('#transactionModal').dataset.usePaycheck = '1';
        openDeposit({ paycheck: '6', splits: JSON.stringify([{ id: 1, category_id: 20, amount: '4600.00' }, { id: 2, category_id: 21, amount: '-1000.00' }]) });
        expect(amounts()).toEqual(['4600.00', '1000.00']);
    });

    test('a new paycheck asks how often, and for the second day only twice a month', () => {
        openDeposit();
        $('#txnPaycheckBtn').click();
        expect(hidden('#txnPaycheckSchedule')).toBe(true);

        $('#txnSavePaycheck').checked = true;
        $('#txnSavePaycheck').dispatchEvent(new Event('change'));
        expect(hidden('#txnPaycheckSchedule')).toBe(false);
        expect(hidden('#txnPaycheckSecondDayField')).toBe(true);

        $('#txnPaycheckFrequency').value = 'semimonthly';
        $('#txnPaycheckFrequency').dispatchEvent(new Event('change'));
        expect(hidden('#txnPaycheckSecondDayField')).toBe(false);
    });

    test('a deposit that answered a payday updates that paycheck, and the next one opened does not', () => {
        const splits = JSON.stringify([{ id: 1, category_id: 20, amount: '4600.00' }, { id: 2, category_id: 21, amount: '-1000.00' }]);
        openDeposit({ paycheck: '6', splits });
        expect(posted().paycheck_id).toBe('6');

        openDeposit({ splits });
        expect(posted().paycheck_id).toBe('');
    });
});

test('does nothing on a page without the transaction modal', () => {
    document.body.innerHTML = '<div></div>';
    expect(initLedgerSplits(document)).toBeNull();
});
