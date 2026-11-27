// The inline half of the unreachable-return check.
//
// The PHP suite renders the modal this module loads and never runs a line of
// it, so this file is the only cover the sentence has — and the sentence is
// what distinguishes this feature from the guidance rule that was rejected for
// having no moment where the reader is looking at the number.

import { beforeEach, describe, expect, test } from 'vitest';
import { initReturnCheck } from './return-check';

// Matches AssetClass::expectedReturn() for stocks, and
// RiskProfile::Aggressive->expectedReturn(). If those move, these move.
const CEILING = 9;
const AGGRESSIVE = 8.5;

beforeEach(() => {
    document.body.innerHTML = `
        <form id="accountForm">
            <div id="accountAllocation">
                <input data-allocation-share value="">
                <input data-allocation-share value="">
                <input data-allocation-share value="">
            </div>
            <div class="form-text"><span data-allocation-total class="d-none"></span></div>
            <input data-return-check data-ceiling="${CEILING}" data-aggressive="${AGGRESSIVE}" value="">
            <div data-return-note>Leave it blank and the mix above answers.</div>
        </form>`;
});

const field = () => document.querySelector('[data-return-check]');
const note = () => document.querySelector('[data-return-note]');
const total = () => document.querySelector('[data-allocation-total]');
const shares = () => Array.from(document.querySelectorAll('[data-allocation-share]'));

function type(value) {
    field().value = value;
    field().dispatchEvent(new Event('input'));
}

function allocate(...values) {
    shares().forEach((input, i) => {
        input.value = values[i] ?? '';
    });
    shares()[0].dispatchEvent(new Event('input'));
}

describe('the return field', () => {
    test('a blank field says the mix answers', () => {
        initReturnCheck();

        expect(note().textContent).toContain('Leave it blank');
        expect(note().classList.contains('text-danger')).toBe(false);
    });

    test('an ordinary rate is not flagged', () => {
        initReturnCheck();
        type('6.5');

        expect(note().textContent).toContain('Leave it blank');
        expect(note().classList.contains('text-danger')).toBe(false);
    });

    // The ceiling argument: this is the claim the whole feature rests on.
    test('a rate above the all-stock ceiling is refused as unreachable', () => {
        initReturnCheck();
        type('15');

        expect(note().textContent).toContain('no mix reaches 15%');
        expect(note().classList.contains('text-danger')).toBe(true);
    });

    // Above the most aggressive preset but still reachable — a real position,
    // so it is said out loud rather than warned about.
    test('a rate between the aggressive preset and the ceiling is possible, not impossible', () => {
        initReturnCheck();
        type('8.8');

        expect(note().textContent).toContain('Possible, rather than impossible');
        expect(note().classList.contains('text-danger')).toBe(false);
        expect(note().classList.contains('text-warning-emphasis')).toBe(true);
    });

    test('the ceiling itself is not flagged', () => {
        initReturnCheck();
        type(String(CEILING));

        expect(note().classList.contains('text-danger')).toBe(false);
    });

    test('a zero says the projection stops adding', () => {
        initReturnCheck();
        type('0');

        expect(note().textContent).toContain('add up your contributions');
        expect(note().classList.contains('text-danger')).toBe(true);
    });

    // Clearing the field has to clear the warning with it, or the modal keeps
    // arguing with a number that is no longer there.
    test('clearing the field restores the original note', () => {
        initReturnCheck();
        type('15');
        type('');

        expect(note().textContent).toContain('Leave it blank');
        expect(note().classList.contains('text-danger')).toBe(false);
    });
});

describe('the allocation', () => {
    // Three blanks are "not answered", which is not the same as a portfolio
    // holding nothing — so the running total stays hidden rather than saying 0.
    test('an untouched mix shows no total', () => {
        initReturnCheck();

        expect(total().classList.contains('d-none')).toBe(true);
    });

    test('a mix that adds up says so', () => {
        initReturnCheck();
        allocate('50', '50', '0');

        expect(total().classList.contains('d-none')).toBe(false);
        expect(total().textContent).toContain('Adds up to 100');
        expect(total().classList.contains('text-danger')).toBe(false);
    });

    test('a mix that does not add up names the figure', () => {
        initReturnCheck();
        allocate('60', '30', '20');

        expect(total().textContent).toContain('110%');
        expect(total().classList.contains('text-danger')).toBe(true);
    });

    test('a partial mix still counts as answered', () => {
        initReturnCheck();
        allocate('100', '', '');

        expect(total().classList.contains('d-none')).toBe(false);
        expect(total().textContent).toContain('Adds up to 100');
    });
});

// The modal repopulates its fields on show, after this module has wired up.
test('the refresh event re-reads fields the modal just populated', () => {
    initReturnCheck();

    field().value = '15';
    document.getElementById('accountForm').dispatchEvent(new CustomEvent('allocation:refresh'));

    expect(note().classList.contains('text-danger')).toBe(true);
});
