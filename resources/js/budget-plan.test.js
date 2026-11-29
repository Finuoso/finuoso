import { afterEach, beforeAll, describe, expect, test } from 'vitest';
import { initBudgetPlan, showShortcuts } from './budget-plan';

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

describe('section shortcuts', () => {
    function section() {
        document.body.innerHTML = `
            <form>
                <div data-plan-all-group hidden>
                    <button type="button" data-plan-all="suggested">Use every suggestion</button>
                    <button type="button" data-plan-all="budget">Keep every budget</button>
                </div>
                <div data-plan-line>
                    <input type="radio" name="rows[1][choice]" value="budget" id="a" checked>
                    <input type="radio" name="rows[1][choice]" value="suggested" id="b">
                </div>
                <div data-plan-line>
                    <input type="radio" name="rows[2][choice]" value="budget" id="c">
                    <input type="radio" name="rows[2][choice]" value="own" id="d" checked>
                </div>
                <div data-plan-line>
                    <input type="hidden" name="rows[3][choice]" value="items">
                </div>
            </form>
        `;
        showShortcuts();
    }

    test('the shortcuts are shown once the script runs', () => {
        section();

        expect(document.querySelector('[data-plan-all-group]').hidden).toBe(false);
    });

    test('use every suggestion ticks it where a line has one, and leaves the rest', () => {
        section();
        document.querySelector('[data-plan-all="suggested"]').click();

        expect(document.getElementById('b').checked).toBe(true);
        expect(document.getElementById('d').checked).toBe(true);
    });

    test('keep every budget ticks the budget on every line with radios', () => {
        section();
        document.querySelector('[data-plan-all="suggested"]').click();
        document.querySelector('[data-plan-all="budget"]').click();

        expect(document.getElementById('a').checked).toBe(true);
        expect(document.getElementById('c').checked).toBe(true);
        expect(document.querySelector('input[value="items"]').value).toBe('items');
    });
});
