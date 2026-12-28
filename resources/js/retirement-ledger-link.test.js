// The retirement account modal's ledger picker: what it fills in, what it locks,
// and what it never overwrites.

import { beforeEach, expect, test } from 'vitest';
import { initRetirementLedgerLink } from './retirement-ledger-link';

beforeEach(() => {
    document.body.innerHTML = `
        <form id="accountForm">
            <select data-ledger-link>
                <option value="">— none —</option>
                <option value="7" data-name="Vanguard Retirement" data-balance="691782.77">Vanguard Retirement</option>
                <option value="8" data-name="Schwab Brokerage" data-balance="299678.00">Schwab Brokerage</option>
                <option value="9" data-name="Fidelity IRA" data-balance="50.00" data-linked-account="3">Fidelity IRA</option>
            </select>
            <input id="accountName">
            <input id="accountBalance">
            <div id="accountBalanceHint" class="d-none"></div>
        </form>`;
    initRetirementLedgerLink();
});

const el = (id) => document.getElementById(id);
const select = () => document.querySelector('[data-ledger-link]');
const taken = () => select().querySelector('[value="9"]');

function open(detail) {
    el('accountForm').dispatchEvent(new CustomEvent('ledger:open', { detail }));
}

function choose(value) {
    select().value = value;
    select().dispatchEvent(new Event('change', { bubbles: true }));
}

test('adding an offered ledger opens with its name and its balance, locked', () => {
    open({ ledger: '7', accountId: '', isNew: true });

    expect(select().value).toBe('7');
    expect(el('accountName').value).toBe('Vanguard Retirement');
    expect(el('accountBalance').value).toBe('691782.77');
    expect(el('accountBalance').readOnly).toBe(true);
    expect(el('accountBalanceHint').classList.contains('d-none')).toBe(false);
});

test('a plain add leaves both fields to the reader', () => {
    open({ ledger: '', accountId: '', isNew: true });

    expect(el('accountName').value).toBe('');
    expect(el('accountBalance').readOnly).toBe(false);
    expect(el('accountBalanceHint').classList.contains('d-none')).toBe(true);
});

test('choosing another ledger replaces the name it filled in, never one that was typed', () => {
    open({ ledger: '', accountId: '', isNew: true });
    choose('7');
    choose('8');
    expect(el('accountName').value).toBe('Schwab Brokerage');
    expect(el('accountBalance').value).toBe('299678.00');

    el('accountName').value = 'My rollover';
    choose('7');
    expect(el('accountName').value).toBe('My rollover');

    choose('');
    expect(el('accountBalance').readOnly).toBe(false);
});

test('editing shows the ledger’s balance now and keeps the account’s own name', () => {
    el('accountName').value = 'My IRA';
    el('accountBalance').value = '10.00';
    open({ ledger: '9', accountId: '3', isNew: false });

    expect(el('accountName').value).toBe('My IRA');
    expect(el('accountBalance').value).toBe('50.00');
    expect(taken().disabled).toBe(false);
});

test('a ledger linked elsewhere is on offer only to its own account', () => {
    open({ ledger: '', accountId: '', isNew: true });
    expect([taken().hidden, taken().disabled]).toEqual([true, true]);

    open({ ledger: '', accountId: '4', isNew: false });
    expect(taken().hidden).toBe(true);
});

test('a page without the picker is left alone', () => {
    document.body.innerHTML = '<form id="accountForm"></form>';
    expect(() => initRetirementLedgerLink()).not.toThrow();
});
