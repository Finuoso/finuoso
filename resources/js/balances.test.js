// The balance review's two behaviours.
//
// The PHP suite renders the Blade that loads this module and never runs a line
// of it, so this file is the only cover for the one rule that matters: "Use this
// figure" **stages** a suggestion into the field and does not save it. That is
// the whole difference between an offer and a commitment — the app may say what
// its own model implies, but a figure becomes a stored fact only when the reader
// presses Confirm.

import { beforeEach, describe, expect, test, vi } from 'vitest';
import { initBalanceReview } from './balances';

function render({ suggested = '7412.50', balance = '9000.00' } = {}) {
    document.body.innerHTML = `
        <form id="balanceReviewForm" method="post" action="/balances">
            <table><tbody>
                <tr id="balanceRow-7">
                    <td>
                        <input data-balance-field name="debts[7][balance]" value="${balance}">
                        <button type="button" data-use-suggestion data-suggested="${suggested}">Use</button>
                    </td>
                    <td><input name="debts[7][minimum_payment]" value="250.00"></td>
                </tr>
                <tr id="balanceRow-9">
                    <td><input data-balance-field name="debts[9][balance]" value="1000.00"></td>
                </tr>
            </tbody></table>
        </form>`;

    initBalanceReview();

    return document.getElementById('balanceReviewForm');
}

const field = (id) => document.querySelector(`#balanceRow-${id} [data-balance-field]`);

beforeEach(() => {
    document.body.innerHTML = '';
});

describe('using a suggestion', () => {
    test('copies the figure into its own row and leaves the others alone', () => {
        render();

        document.querySelector('[data-use-suggestion]').click();

        expect(field(7).value).toBe('7412.50');
        expect(field(9).value).toBe('1000.00');
    });

    test('formats to two places, so a whole-dollar suggestion still reads as money', () => {
        render({ suggested: '8400' });

        document.querySelector('[data-use-suggestion]').click();

        expect(field(7).value).toBe('8400.00');
    });

    test('raises an input event, since assigning .value fires none of its own', () => {
        const form = render();
        const seen = vi.fn();
        form.addEventListener('input', seen);

        document.querySelector('[data-use-suggestion]').click();

        expect(seen).toHaveBeenCalled();
    });

    test('stages rather than saves — nothing is submitted', () => {
        const form = render();
        const submitted = vi.fn();
        form.addEventListener('submit', submitted);

        document.querySelector('[data-use-suggestion]').click();

        expect(submitted).not.toHaveBeenCalled();
    });
});

describe('the unsaved-work guard', () => {
    // A review half-done and navigated away from is a chore the reader has to
    // start over, which is the friction this page exists to remove.
    function leave() {
        const event = new Event('beforeunload', { cancelable: true });
        window.dispatchEvent(event);

        return event.defaultPrevented;
    }

    test('stays quiet until something is typed', () => {
        render();

        expect(leave()).toBe(false);
    });

    test('arms once a field changes', () => {
        render();

        field(7).dispatchEvent(new Event('input', { bubbles: true }));

        expect(leave()).toBe(true);
    });

    test('disarms on submit, or saving would prompt on the way out', () => {
        const form = render();
        field(7).dispatchEvent(new Event('input', { bubbles: true }));

        form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));

        expect(leave()).toBe(false);
    });
});

test('does nothing on a page without the form', () => {
    document.body.innerHTML = '<p>elsewhere</p>';

    expect(() => initBalanceReview()).not.toThrow();
});

describe('ticking the rows the reader vouches for', () => {
    // Only ticked rows are saved (BalanceReviewController::sanitized()), so the
    // boxes are the page's real answer. Two tables, as the page has: debts with
    // two fields per row, goals with one.
    function renderTicks() {
        document.body.innerHTML = `
            <form id="balanceReviewForm" method="post" action="/balances">
                <table data-confirm-table id="debtTable">
                    <thead><tr><th><input type="checkbox" data-confirm-all></th></tr></thead>
                    <tbody>
                        <tr id="balanceRow-7">
                            <td><input type="checkbox" data-confirm-row name="debts[7][confirm]" value="1"></td>
                            <td>
                                <input data-balance-field name="debts[7][balance]" value="9000.00">
                                <button type="button" data-use-suggestion data-suggested="8800">Use</button>
                            </td>
                            <td><input name="debts[7][minimum_payment]" value="250.00"></td>
                        </tr>
                        <tr id="balanceRow-9">
                            <td><input type="checkbox" data-confirm-row name="debts[9][confirm]" value="1"></td>
                            <td><input data-balance-field name="debts[9][balance]" value="1000.00"></td>
                        </tr>
                    </tbody>
                </table>
                <table data-confirm-table id="goalTable">
                    <thead><tr><th><input type="checkbox" data-confirm-all></th></tr></thead>
                    <tbody>
                        <tr id="goalRow-3">
                            <td><input type="checkbox" data-confirm-row name="goals[3][confirm]" value="1"></td>
                            <td><input name="goals[3][current_amount]" value="500.00"></td>
                        </tr>
                    </tbody>
                </table>
                <button type="submit" data-confirm-submit>Confirm ticked rows</button>
            </form>`;

        initBalanceReview();
    }

    const box = (id) => document.querySelector(`#balanceRow-${id} [data-confirm-row]`);
    const all = (table) => document.querySelector(`#${table} [data-confirm-all]`);
    const submit = () => document.querySelector('[data-confirm-submit]');

    function type(input, value) {
        input.value = value;
        input.dispatchEvent(new Event('input', { bubbles: true }));
    }

    // jsdom's click() on a checkbox toggles it and raises change, as a real one does.
    const click = (el) => el.click();

    test('every row starts unticked and the button starts disabled', () => {
        renderTicks();

        expect(box(7).checked).toBe(false);
        expect(box(9).checked).toBe(false);
        expect(submit().disabled).toBe(true);
    });

    test('editing a row ticks it, and only it', () => {
        renderTicks();

        type(field(7), '8500.00');

        expect(box(7).checked).toBe(true);
        expect(box(9).checked).toBe(false);
        expect(submit().disabled).toBe(false);
    });

    test('editing the second field of a row ticks it too', () => {
        renderTicks();

        type(document.querySelector('[name="debts[7][minimum_payment]"]'), '300');

        expect(box(7).checked).toBe(true);
    });

    test('typing the figure back unticks a row the reader never touched by hand', () => {
        renderTicks();

        type(field(7), '8500.00');
        type(field(7), '9000');

        expect(box(7).checked).toBe(false);
        expect(submit().disabled).toBe(true);
    });

    test('a reformatted but equal figure is not an edit', () => {
        renderTicks();

        type(field(7), '$9,000');

        expect(box(7).checked).toBe(false);
    });

    test('an untick by hand survives further typing', () => {
        renderTicks();

        type(field(7), '8500.00');
        click(box(7));
        type(field(7), '8400.00');

        expect(box(7).checked).toBe(false);
    });

    test('a tick by hand survives typing the figure back', () => {
        renderTicks();

        click(box(9));
        type(field(9), '1200.00');
        type(field(9), '1000.00');

        expect(box(9).checked).toBe(true);
    });

    test('using a suggestion ticks the row', () => {
        renderTicks();

        document.querySelector('[data-use-suggestion]').click();

        expect(box(7).checked).toBe(true);
    });

    test('select-all ticks every row in its own table only', () => {
        renderTicks();

        click(all('debtTable'));

        expect(box(7).checked).toBe(true);
        expect(box(9).checked).toBe(true);
        expect(document.querySelector('#goalRow-3 [data-confirm-row]').checked).toBe(false);
        expect(submit().disabled).toBe(false);
    });

    test('select-all reads as partly ticked when some rows are', () => {
        renderTicks();

        type(field(7), '8500.00');

        expect(all('debtTable').indeterminate).toBe(true);
        expect(all('debtTable').checked).toBe(false);

        click(box(9));

        expect(all('debtTable').indeterminate).toBe(false);
        expect(all('debtTable').checked).toBe(true);
    });

    test("clearing with select-all leaves the rows the reader's", () => {
        renderTicks();

        type(field(7), '8500.00');
        click(all('debtTable'));
        click(all('debtTable'));

        expect(box(7).checked).toBe(false);

        type(field(7), '8400.00');

        expect(box(7).checked).toBe(false);
    });

    test('a tick alone arms the unsaved-work guard', () => {
        renderTicks();

        click(box(9));

        const event = new Event('beforeunload', { cancelable: true });
        window.dispatchEvent(event);

        expect(event.defaultPrevented).toBe(true);
    });
});
