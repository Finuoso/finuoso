// The bills page's two dialogs. The PHP suite renders the Blade and never runs
// this, so it is the only cover for the fields each answer needs: a hidden field
// left enabled would post, and a required one would block the save in silence.

import { beforeEach, expect, test } from 'vitest';
import { initBills } from './bills';

function open(modalId, trigger) {
    const event = new Event('show.bs.modal');
    event.relatedTarget = document.querySelector(trigger);
    document.getElementById(modalId).dispatchEvent(event);
}

const el = (id) => document.getElementById(id);

beforeEach(() => {
    document.body.innerHTML = `
        <button id="add" data-mode="new"></button>
        <button id="edit" data-mode="edit" data-id="7" data-name="Water" data-amount="65.00" data-varies="1"
                data-frequency="bimonthly" data-next-due="2027-01-20" data-ends="" data-category="3" data-account=""
                data-note="Meter 2"></button>
        <button id="editStopped" data-mode="edit" data-id="8" data-stopped="1" data-name="Gym"></button>
        <div id="billModal"><form id="billForm" action="http://localhost/bills">
            <h5 id="billModalTitle"></h5>
            <input id="billMethod"><input id="billName"><input id="billAmount">
            <select id="billFrequency"><option value="monthly"></option><option value="bimonthly"></option></select>
            <input type="checkbox" id="billVaries">
            <input type="date" id="billNextDue"><input type="date" id="billEnds">
            <select id="billCategory"><option value=""></option><option value="3"></option></select>
            <textarea id="billNote"></textarea>
            <div id="billStop" class="d-none"></div>
        </form></div>
        <form id="billStateForm"></form><form id="billDeleteForm"></form>

        <button id="late" data-action="http://localhost/bills/7/dates/2026-12-20" data-name="Water"
                data-due-label="December 22, 2026" data-due="2026-12-22" data-amount="65.00"></button>
        <button id="early" data-action="http://localhost/bills/7/dates/2027-02-20" data-name="Water"
                data-due-label="February 20, 2027" data-due="2027-02-20" data-amount="65.00"></button>
        <div id="billDateModal"><form id="billDateForm">
            <h5 id="billDateTitle"></h5><p id="billDateDue"></p>
            <input type="radio" name="status" value="paid" checked>
            <input type="radio" name="status" value="skipped">
            <input type="radio" name="status" value="changed">
            <div data-bill-answers="paid changed"><input id="billDateAmount" name="amount"></div>
            <div data-bill-answers="paid"><input type="date" id="billDatePaidOn" data-today="2026-12-30"></div>
            <div data-bill-answers="changed"><input type="date" id="billDateMovedTo"></div>
        </form></div>`;
    initBills();
});

function answer(value) {
    const radio = document.querySelector(`[name="status"][value="${value}"]`);
    radio.checked = true;
    radio.dispatchEvent(new Event('change'));
}

test('editing fills the dialog and aims all three forms at the bill', () => {
    open('billModal', '#edit');

    expect(el('billModalTitle').textContent).toBe('Edit Bill');
    expect(el('billMethod').value).toBe('PUT');
    expect(el('billForm').action).toBe('http://localhost/bills/7');
    expect(el('billStateForm').action).toBe('http://localhost/bills/7/state');
    expect(el('billDeleteForm').action).toBe('http://localhost/bills/7');
    expect(el('billName').value).toBe('Water');
    expect(el('billFrequency').value).toBe('bimonthly');
    expect(el('billNextDue').value).toBe('2027-01-20');
    expect(el('billCategory').value).toBe('3');
    expect(el('billVaries').checked).toBe(true);
    expect(el('billNote').value).toBe('Meter 2');
    expect(el('billStop').classList.contains('d-none')).toBe(false);
});

test('adding after an edit starts clean', () => {
    open('billModal', '#edit');
    open('billModal', '#add');

    expect(el('billModalTitle').textContent).toBe('Add Bill');
    expect(el('billMethod').value).toBe('POST');
    expect(el('billForm').action).toBe('http://localhost/bills');
    for (const id of ['billName', 'billAmount', 'billNextDue', 'billCategory', 'billNote']) expect(el(id).value).toBe('');
    expect(el('billFrequency').value).toBe('monthly');
    expect(el('billVaries').checked).toBe(false);
    expect(el('billStop').classList.contains('d-none')).toBe(true);
});

test('a bill already stopped is not offered Pause and End again', () => {
    open('billModal', '#editStopped');

    expect(el('billStop').classList.contains('d-none')).toBe(true);
});

test('only the fields the answer needs are shown and posted', () => {
    open('billDateModal', '#late');
    const state = () => ['billDateAmount', 'billDatePaidOn', 'billDateMovedTo'].map((id) => {
        const hidden = el(id).closest('[data-bill-answers]').classList.contains('d-none');
        expect(el(id).disabled).toBe(hidden);
        return !hidden;
    });

    expect(state()).toEqual([true, true, false]);
    answer('skipped');
    expect(state()).toEqual([false, false, false]);
    answer('changed');
    expect(state()).toEqual([true, false, true]);

    // The next one opened goes back to "paid".
    open('billDateModal', '#early');
    expect(state()).toEqual([true, true, false]);
});

test('paid on starts at the due date once it has passed, and at today before that', () => {
    open('billDateModal', '#late');
    expect(el('billDateForm').action).toBe('http://localhost/bills/7/dates/2026-12-20');
    expect(el('billDateDue').textContent).toBe('Due December 22, 2026');
    expect(el('billDatePaidOn').value).toBe('2026-12-22');
    expect(el('billDateMovedTo').value).toBe('2026-12-22');

    open('billDateModal', '#early');
    expect(el('billDatePaidOn').value).toBe('2026-12-30');
});
