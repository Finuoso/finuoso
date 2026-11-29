import { afterEach, beforeAll, describe, expect, test } from 'vitest';
import { initBudgetPlan } from './budget-plan';

beforeAll(() => {
    initBudgetPlan();
});

afterEach(() => {
    document.body.innerHTML = '';
});

function line() {
    document.body.innerHTML = `
        <input type="radio" name="rows[7][choice]" value="budget" id="plan7budget" checked>
        <input type="radio" name="rows[7][choice]" value="own" id="plan7own">
        <input type="text" name="rows[7][amount]" data-plan-own="plan7own">
    `;
    return document.querySelector('[data-plan-own]');
}

function type(box, value) {
    box.value = value;
    box.dispatchEvent(new Event('input', { bubbles: true }));
}

describe('own-figure box', () => {
    test('typing a figure picks the own-figure radio', () => {
        type(line(), '4200');

        expect(document.getElementById('plan7own').checked).toBe(true);
        expect(document.getElementById('plan7budget').checked).toBe(false);
    });

    test('clearing the box leaves the choice alone', () => {
        type(line(), '');

        expect(document.getElementById('plan7budget').checked).toBe(true);
    });
});
