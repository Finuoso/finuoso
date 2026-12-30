// The close-out dialogs' field logic and preview draw.
//
// The PHP suite renders the Blade that loads this module and never runs a line
// of it, so this file is the only cover the two rules that matter have: that the
// timing question appears only when there is a counterparty to settle with, and
// that hidden fields are *disabled* rather than merely hidden.

import { afterEach, beforeEach, describe, expect, test, vi } from 'vitest';
import { initCloseout } from './closeout';

const PREVIEW = {
    lines: [
        { label: 'New Car Fund', from: '8900.00', to: '500.00' },
        { label: 'Chase Sapphire', from: '8400.00', to: '0.00' },
    ],
    leftover: '500.00',
    leftover_to: null,
    links_released: ['Ally Savings'],
    freed_payment: '340.00',
    writes_follow_up: true,
    no_follow_up_reason: null,
};

let fetchMock;

beforeEach(() => {
    document.head.innerHTML = '<meta name="csrf-token" content="t">';

    fetchMock = vi.fn(async () => ({
        ok: true,
        status: 200,
        json: async () => PREVIEW,
    }));
    vi.stubGlobal('fetch', fetchMock);
    vi.useFakeTimers();

    document.body.innerHTML = `
        <button id="trigger" data-goal-id="7" data-goal-name="New Car Fund"
                data-goal-saved="8900.00" data-goal-linked="1"></button>
        <div class="modal" id="goalFinishModal">
          <form data-closeout="goal"
                data-preview-template="/savings-goals/__ID__/close/preview"
                data-action-template="/savings-goals/__ID__/close">
            <span data-closeout-subject>this goal</span>
            <input type="radio" name="outcome" value="debt" data-closeout-outcome>
            <input type="radio" name="outcome" value="spent" data-closeout-outcome checked>
            <input type="radio" name="outcome" value="none" data-closeout-outcome>
            <div data-closeout-debt-field class="d-none">
              <select data-closeout-debt><option value=""></option><option value="3">Chase</option></select>
            </div>
            <div data-closeout-amount-field>
              <input data-closeout-amount value="0">
            </div>
            <fieldset data-closeout-timing class="d-none">
              <input type="radio" name="already_paid" value="1" data-closeout-paid checked>
              <input type="radio" name="already_paid" value="0" data-closeout-paid>
            </fieldset>
            <div data-closeout-leftover-field class="d-none"><select></select></div>
            <div data-closeout-preview hidden>
              <ul data-closeout-lines></ul>
              <p data-closeout-notes></p>
            </div>
          </form>
        </div>`;

    initCloseout();
});

afterEach(() => {
    vi.useRealTimers();
    vi.unstubAllGlobals();
    document.body.innerHTML = '';
});

function open() {
    const modal = document.getElementById('goalFinishModal');
    const event = new Event('show.bs.modal');
    event.relatedTarget = document.getElementById('trigger');
    modal.dispatchEvent(event);
}

function form() {
    return document.querySelector('[data-closeout]');
}

function pick(outcome) {
    const input = [...document.querySelectorAll('[data-closeout-outcome]')]
        .find((el) => el.value === outcome);
    input.checked = true;
    form().dispatchEvent(new Event('change', { bubbles: true }));
}

describe('opening the dialog', () => {
    test('templates the record id into both URLs', () => {
        open();

        expect(form().action).toContain('/savings-goals/7/close');
        expect(form().dataset.previewUrl).toBe('/savings-goals/7/close/preview');
    });

    test('seeds the amount with what the record holds', () => {
        open();

        expect(document.querySelector('[data-closeout-amount]').value).toBe('8900.00');
        expect(document.querySelector('[data-closeout-subject]').textContent).toBe('New Car Fund');
    });
});

describe('the timing question', () => {
    // The rule this module exists to keep: a goal spent on its own purpose has
    // no counterparty, so there is nothing a follow-up could honestly say and
    // the question is not asked at all.
    test('is hidden when no debt is named', () => {
        open();
        pick('spent');

        expect(document.querySelector('[data-closeout-timing]').classList).toContain('d-none');
        document.querySelectorAll('[data-closeout-paid]').forEach((input) => {
            expect(input.disabled).toBe(true);
        });
    });

    test('appears once a debt is the outcome', () => {
        open();
        pick('debt');

        expect(document.querySelector('[data-closeout-timing]').classList).not.toContain('d-none');
        document.querySelectorAll('[data-closeout-paid]').forEach((input) => {
            expect(input.disabled).toBe(false);
        });
    });
});

// A required control that is invisible but still enabled makes the form
// permanently un-submittable and Save reads as dead — the ongoing-goal
// checkbox rule's exact failure. Disabling is also what keeps a deselected
// debt out of the payload.
test('a hidden field is disabled, not merely hidden', () => {
    open();
    pick('spent');

    const debt = document.querySelector('[data-closeout-debt]');

    expect(debt.disabled).toBe(true);
    expect(document.querySelector('[data-closeout-debt-field]').classList).toContain('d-none');
});

test('closing with nothing spent zeroes the amount', () => {
    open();
    pick('none');

    expect(document.querySelector('[data-closeout-amount]').value).toBe('0.00');
    expect(document.querySelector('[data-closeout-amount]').disabled).toBe(true);
});

// Found by clicking through: the zero "Nothing" writes used to survive the
// switch back, so the whole balance read as a leftover and the leftover picker
// appeared on a form that had not shown it before.
test('leaving "nothing" restores the amount and hides the leftover picker', () => {
    open();
    const amount = document.querySelector('[data-closeout-amount]');
    amount.value = '8400.00';
    amount.dispatchEvent(new Event('input', { bubbles: true }));

    pick('none');
    pick('spent');

    expect(amount.value).toBe('8400.00');
    expect(amount.disabled).toBe(false);

    amount.value = '8900.00';
    amount.dispatchEvent(new Event('input', { bubbles: true }));
    pick('none');
    pick('spent');

    expect(document.querySelector('[data-closeout-leftover-field]').classList).toContain('d-none');
});

describe('the preview', () => {
    test('draws each line and the notes it was given', async () => {
        open();
        await vi.runAllTimersAsync();

        const lines = [...document.querySelectorAll('[data-closeout-lines] li')]
            .map((li) => li.textContent);

        expect(lines).toHaveLength(2);
        expect(lines[0]).toContain('New Car Fund');
        expect(lines[0]).toContain('$8,900.00');
        expect(lines[0]).toContain('$500.00');

        const notes = document.querySelector('[data-closeout-notes]').textContent;

        expect(notes).toContain('Ally Savings');
        expect(notes).toContain('$340.00 a month');
        expect(notes).toContain('One follow-up');
        expect(document.querySelector('[data-closeout-preview]').hidden).toBe(false);
    });

    test('says why no follow-up is coming when there is none', async () => {
        fetchMock.mockResolvedValue({
            ok: true,
            status: 200,
            json: async () => ({
                ...PREVIEW,
                writes_follow_up: false,
                no_follow_up_reason: 'Nothing goes on a follow-up list: you have already made this payment.',
            }),
        });

        open();
        await vi.runAllTimersAsync();

        expect(document.querySelector('[data-closeout-notes]').textContent)
            .toContain('you have already made this payment');
    });

    // The server reads a missing answer as "not yet", so leaving it out promised
    // a follow-up whichever radio was picked.
    test('asks again with the timing answer when it changes', async () => {
        open();
        pick('debt');
        await vi.runAllTimersAsync();
        expect(fetchMock.mock.lastCall[0]).toContain('already_paid=1');

        document.querySelector('[data-closeout-paid][value="0"]').checked = true;
        form().dispatchEvent(new Event('change', { bubbles: true }));
        await vi.runAllTimersAsync();
        expect(fetchMock.mock.lastCall[0]).toContain('already_paid=0');

        // No debt named, so the question is not asked and no answer is sent.
        pick('spent');
        await vi.runAllTimersAsync();
        expect(fetchMock.mock.lastCall[0]).not.toContain('already_paid');
    });

    // A confirm quoting figures from a request that did not succeed is worse
    // than one quoting none.
    test('hides itself when the request fails', async () => {
        fetchMock.mockResolvedValue({
            ok: false,
            status: 500,
            json: async () => ({}),
            text: async () => '',
        });

        open();
        await vi.runAllTimersAsync();

        expect(document.querySelector('[data-closeout-preview]').hidden).toBe(true);
    });

    // Found by driving the page: the last change leaves a request scheduled, the
    // reader submits inside the debounce window, and the preview then fires
    // against a record the commit has just closed — a 404 and a red console
    // error on every successful close-out.
    test('is dropped when the form is submitted', async () => {
        open();
        await vi.runAllTimersAsync();
        expect(fetchMock).toHaveBeenCalledTimes(1);

        const amount = document.querySelector('[data-closeout-amount]');
        amount.value = '8400';
        amount.dispatchEvent(new Event('input', { bubbles: true }));

        form().dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
        await vi.runAllTimersAsync();

        expect(fetchMock).toHaveBeenCalledTimes(1);
    });

    test('is dropped when the dialog is dismissed', async () => {
        open();
        const amount = document.querySelector('[data-closeout-amount]');
        amount.value = '8400';
        amount.dispatchEvent(new Event('input', { bubbles: true }));

        document.getElementById('goalFinishModal').dispatchEvent(new Event('hide.bs.modal'));
        await vi.runAllTimersAsync();

        expect(fetchMock).not.toHaveBeenCalled();
    });

    test('is debounced rather than fired on every keystroke', async () => {
        open();
        await vi.runAllTimersAsync();
        expect(fetchMock).toHaveBeenCalledTimes(1);

        const amount = document.querySelector('[data-closeout-amount]');

        ['8', '84', '840', '8400'].forEach((value) => {
            amount.value = value;
            amount.dispatchEvent(new Event('input', { bubbles: true }));
        });

        await vi.runAllTimersAsync();

        // Four keystrokes, one request — and the last value is the one asked
        // about, which is what makes the figures the reader confirms the ones
        // they typed.
        expect(fetchMock).toHaveBeenCalledTimes(2);
        expect(fetchMock.mock.calls[1][0]).toContain('amount=8400');
    });
});

// The asset rule (docs/asset-rules.md): a loan that paid for a home or car says,
// at the moment it is closed, that the asset stays. The sentence is composed on
// the row; this module only shows it, and must not carry it to the next row.
describe('the debt dialog names what the loan paid for', () => {
    function mountDebt() {
        document.body.innerHTML = `
            <button id="secured" data-debt-id="4" data-debt-name="Mortgage" data-debt-owed="1000.00"
                    data-debt-asset-note="Home ($400,000) stays in your net worth."></button>
            <button id="plain" data-debt-id="5" data-debt-name="Visa" data-debt-owed="200.00"></button>
            <div class="modal" id="debtCloseoutModal">
              <form data-closeout="debt"
                    data-preview-template="/debts/__ID__/close/preview"
                    data-action-template="/debts/__ID__/close">
                <span data-closeout-subject>This debt</span>
                <div data-closeout-amount-field><input data-closeout-amount></div>
                <fieldset data-closeout-timing>
                  <input type="radio" name="already_paid" value="1" data-closeout-paid checked>
                </fieldset>
                <div data-closeout-preview hidden><ul data-closeout-lines></ul><p data-closeout-notes></p></div>
                <p data-closeout-asset hidden></p>
              </form>
            </div>`;
        initCloseout();
    }

    function openFrom(id) {
        const event = new Event('show.bs.modal');
        event.relatedTarget = document.getElementById(id);
        document.getElementById('debtCloseoutModal').dispatchEvent(event);
    }

    test('shows the sentence for a secured loan and clears it for the next', () => {
        mountDebt();
        const note = document.querySelector('[data-closeout-asset]');

        openFrom('secured');
        expect(note.hidden).toBe(false);
        expect(note.textContent).toBe('Home ($400,000) stays in your net worth.');

        openFrom('plain');
        expect(note.hidden).toBe(true);
        expect(note.textContent).toBe('');
    });
});
