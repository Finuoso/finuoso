// The past-years estimate page's grain switch. The PHP suite renders the page
// and never runs this, and the failure it prevents is a year's income read as a
// typical month: $44,745.84 became $536,950.08 in the review.

import { describe, expect, test } from 'vitest';
import { initBackfillEstimate } from './backfill-estimate';

function mount({ seed = '44745.84', value = seed, mode = 'annual' } = {}) {
    document.body.innerHTML = `
        <table><tr ${seed === null ? '' : `data-estimate-seed="${seed}"`}>
            <td><select data-estimate-mode>
                <option value="annual">For the year</option>
                <option value="monthly">A typical month</option>
                <option value="skip">Skip</option>
            </select></td>
            <td><input type="number" step="0.01" data-estimate-amount></td>
        </tr></table>`;
    document.querySelector('select').value = mode;
    document.querySelector('input').value = value ?? '';
    initBackfillEstimate();
}

const box = () => document.querySelector('input');

function pick(mode) {
    const select = document.querySelector('select');
    select.value = mode;
    select.dispatchEvent(new Event('change', { bubbles: true }));
}

function type(value) {
    box().value = value;
    box().dispatchEvent(new Event('input', { bubbles: true }));
}

describe('a box still holding the prefilled figure', () => {
    test('is divided by twelve for a typical month, and comes back exactly', () => {
        mount();
        pick('monthly');
        expect(box().value).toBe('3728.82');
        pick('annual');
        expect(box().value).toBe('44745.84');
    });

    test('comes back to the seed even when a twelfth of it was rounded', () => {
        mount({ seed: '1000' });
        pick('monthly');
        expect(box().value).toBe('83.33');
        pick('annual');
        expect(box().value).toBe('1000');
    });

    test('waits unchanged on Skip and converts on the way out', () => {
        mount();
        pick('skip');
        expect(box().value).toBe('44745.84');
        pick('monthly');
        expect(box().value).toBe('3728.82');
        pick('skip');
        pick('annual');
        expect(box().value).toBe('44745.84');
    });

    test('converts a year that held a credit', () => {
        mount({ seed: '-120' });
        pick('monthly');
        expect(box().value).toBe('-10.00');
    });

    test('is recognised when the review sends the page back on a typical month', () => {
        mount({ value: '3728.82', mode: 'monthly' });
        pick('annual');
        expect(box().value).toBe('44745.84');
    });
});

describe('a figure of the reader’s own', () => {
    test('is never converted, in either direction', () => {
        mount();
        type('50000');
        pick('monthly');
        expect(box().value).toBe('50000');
        pick('annual');
        expect(box().value).toBe('50000');
    });

    test('typed after a conversion is left alone', () => {
        mount();
        pick('monthly');
        type('4000');
        pick('annual');
        expect(box().value).toBe('4000');
    });

    test('is still theirs when it equals the other form of the seed', () => {
        mount({ seed: '1200' });
        type('100');
        pick('monthly');
        pick('annual');
        expect(box().value).toBe('100');
    });

    test('typed back to the prefilled figure is the prefilled figure again', () => {
        mount();
        type('5');
        type('44745.84');
        pick('monthly');
        expect(box().value).toBe('3728.82');
    });

    test('is left alone when it came back from the review', () => {
        mount({ value: '4000', mode: 'monthly' });
        pick('annual');
        expect(box().value).toBe('4000');
    });
});

test('an emptied box, and a row with nothing prefilled, stay as they are', () => {
    mount();
    type('');
    pick('monthly');
    expect(box().value).toBe('');

    mount({ seed: null, value: '300' });
    pick('monthly');
    expect(box().value).toBe('300');
});
