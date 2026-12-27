// The browser half of the plan-payment-inheritance rule.
//
// seedPlannedPayment() used to write `value`, which stored a figure
// MinimumRule::resolve() would otherwise have computed live from the ticked
// balances — freezing a default into what reads on re-open as a deliberate
// choice, and making the field's own "leave it blank" help text describe a
// state the form could not reach. It writes `placeholder` now, and the two
// halves worth pinning are that blank survives and that a stored value is
// never disturbed.
//
// jsdom implements no layout, but nothing here reads any: no offsetParent or
// getBoundingClientRect stubbing is needed, unlike money-cell.test.js.

import { beforeEach, describe, expect, test } from 'vitest';
import {
    fillActionFields,
    initDebtAdvisor,
    seedPlannedPayment,
    setTransferPromo,
    syncAssetPicker,
} from './debt-advisor';

function mount(minimums) {
    document.body.innerHTML = `
        <form id="actionForm">
            <fieldset data-action-fields="balance_transfer">
                ${minimums
                    .map(
                        (min, i) => `<div data-multi-row>
                            <input type="checkbox" data-multi-check id="btSrc${i}" data-committed="${min}">
                        </div>`,
                    )
                    .join('')}
                <input type="text" id="btMinimum" name="params[minimum_payment]">
            </fieldset>
        </form>`;

    return {
        form: document.getElementById('actionForm'),
        field: document.getElementById('btMinimum'),
        tick: (i) => {
            document.getElementById(`btSrc${i}`).checked = true;
        },
    };
}

describe('seedPlannedPayment', () => {
    let ctx;

    beforeEach(() => {
        ctx = mount([150, 60]);
    });

    test('the ticked balances land in the placeholder, never the value', () => {
        ctx.tick(0);
        ctx.tick(1);
        seedPlannedPayment(ctx.form);

        expect(ctx.field.placeholder).toBe('210.00');
        // The whole point: blank survives the save, so MinimumRule's fallback
        // stays live rather than being frozen at today's figure.
        expect(ctx.field.value).toBe('');
    });

    test('only the ticked rows are counted', () => {
        ctx.tick(1);
        seedPlannedPayment(ctx.form);

        expect(ctx.field.placeholder).toBe('60.00');
    });

    test('ticking nothing offers nothing', () => {
        seedPlannedPayment(ctx.form);

        expect(ctx.field.placeholder).toBe('');
        expect(ctx.field.value).toBe('');
    });

    test('a partial move counts only the share that moves', () => {
        const box = document.getElementById('btSrc0');
        box.dataset.balance = '6000';
        box.insertAdjacentHTML('afterend', '<input data-multi-amount value="4,000">');
        ctx.tick(0);
        ctx.tick(1);
        seedPlannedPayment(ctx.form);

        expect(ctx.field.placeholder).toBe('160.00');
    });

    // A stored figure is a real choice. Editing an action sets it as a value,
    // and re-seeding the placeholder around it must leave it alone — this is
    // what the old dataset.touched guard was protecting, now structural.
    test('a stored value is not disturbed by the seed', () => {
        ctx.field.value = '500.00';
        ctx.tick(0);
        seedPlannedPayment(ctx.form);

        expect(ctx.field.value).toBe('500.00');
        expect(ctx.field.placeholder).toBe('150.00');
    });

    test('a form without the field is a no-op rather than a throw', () => {
        document.body.innerHTML = '<form id="actionForm"></form>';

        expect(() => seedPlannedPayment(document.getElementById('actionForm'))).not.toThrow();
    });
});

// "Still pay on Card B", and the total that says what the choice comes to. One
// rule on both sides of the form (BalanceTransfer::split()): a blank payment is
// that card's share of today's, and typing one never moves the other.
describe('a partial transfer', () => {
    const $ = (id) => document.getElementById(id);
    const type = (id, value) => {
        $(id).value = value;
        $(id).dispatchEvent(new Event('input', { bubbles: true }));
    };

    beforeEach(() => {
        document.body.innerHTML = `
            <div id="actionModal"><form id="actionForm">
                <select id="actionType"><option value="balance_transfer">T</option></select>
                <fieldset data-action-fields="balance_transfer">
                    <div data-multi-row>
                        <input type="checkbox" data-multi-check id="btSrc1" value="1"
                               data-committed="255" data-balance="3601.33" data-target="0">
                        <input data-multi-amount id="amount1" disabled>
                        <div data-stay-row class="d-none">
                            <input data-stay-payment id="stay1" disabled>
                            <button type="button" data-stay-keep id="keep1">Keep $255.00</button>
                        </div>
                    </div>
                    <input id="btFeePct" value="3"><input id="btFeeMin"><input id="btFeeMax">
                    <input id="btMinimum"><input type="checkbox" id="btDeferred">
                    <div data-transfer-total></div>
                    <div class="collapse">
                        <select id="btMinRule" data-minimum-rule>
                            <option value="none"></option><option value="fixed"></option><option value="percent"></option>
                        </select>
                        <div data-minimum-rule-fields="fixed" hidden><input id="btMinFixed" disabled></div>
                        <div data-minimum-rule-fields="percent" hidden><input id="btMinPct" disabled><input id="btMinFloor" disabled></div>
                    </div>
                </fieldset>
            </form></div>`;
        initDebtAdvisor();
        $('btSrc1').checked = true;
        $('btSrc1').dispatchEvent(new Event('change', { bubbles: true }));
    });

    const total = () => document.querySelector('[data-transfer-total]').textContent;
    const row = () => document.querySelector('[data-stay-row]');

    test('asks about the old card only while part of it stays', () => {
        expect(row().classList.contains('d-none')).toBe(true);
        expect(total()).toBe('');

        type('amount1', '1,800');
        expect(row().classList.contains('d-none')).toBe(false);
        expect($('stay1').disabled).toBe(false);
        expect($('stay1').placeholder).toBe('127.55');
        expect($('stay1').value).toBe('');
        expect($('btMinimum').placeholder).toBe('127.45');
        expect(total()).toBe('Together $255.00 a month, the same as today.');

        type('amount1', '3,601.33');
        expect(row().classList.contains('d-none')).toBe(true);
        expect($('stay1').disabled).toBe(true);
        expect(total()).toBe('');
    });

    test('typing the grayed figure changes nothing, and a different one only its own card', () => {
        type('amount1', '1800');
        type('btMinimum', '127.45');
        expect(total()).toBe('Together $255.00 a month, the same as today.');

        type('btMinimum', '200');
        expect($('stay1').placeholder).toBe('127.55');
        expect(total()).toBe('Together $327.55 a month, $72.55 more than today.');

        type('btMinimum', '100');
        expect(total()).toBe('Together $227.55 a month, $27.45 less than today.');
    });

    test('Keep puts the old payment back in its field', () => {
        type('amount1', '1800');
        $('keep1').click();

        expect($('stay1').value).toBe('255.00');
        expect(total()).toBe('Together $382.45 a month, $127.45 more than today.');
    });

    test('a minimum the card requires counts only where it is the larger', () => {
        type('amount1', '1800');
        $('btMinRule').value = 'fixed';
        $('btMinRule').dispatchEvent(new Event('change', { bubbles: true }));
        type('btMinFixed', '25');
        expect(total()).toBe('Together $255.00 a month, the same as today.');

        type('btMinFixed', '200');
        expect(total()).toBe('Together $327.55 a month, $72.55 more than today.');
    });

    test('a saved payment comes back on edit, and unticking clears it', () => {
        const box = $('btSrc1');
        fillActionFields($('actionForm'), 'balance_transfer', {
            sources: { 1: { debt_id: 1, amount: 1800, stay_payment: 200 } }, goto_apr_pct: 20,
        });
        seedPlannedPayment($('actionForm'));
        expect($('stay1').value).toBe('200');
        expect(total()).toBe('Together $327.45 a month, $72.45 more than today.');

        box.checked = false;
        box.dispatchEvent(new Event('change', { bubbles: true }));
        expect($('stay1').value).toBe('');
        expect(row().classList.contains('d-none')).toBe(true);
        expect(total()).toBe('');
    });
});

// json_encode() only emits a JSON array when a PHP array's keys are a
// contiguous list from 0 — and DebtPlanActionController deliberately keeps
// each sources/targets row under its markup checkbox index rather than
// reindexing (the multi-debt action rule in docs/debt-rules.md), so any
// action whose ticked debts skip the first row, or aren't contiguous, comes
// back from the server as an object rather than an array. Editing such an
// action used to tick nothing at all.
describe('fillActionFields', () => {
    function mountLumpSum(ids) {
        document.body.innerHTML = `
            <form id="actionForm">
                <fieldset data-action-fields="lump_sum">
                    ${ids
                        .map(
                            (id) => `<div data-multi-row>
                                <input type="checkbox" data-multi-check id="lsTgt${id}" value="${id}">
                                <input type="text" data-multi-amount>
                            </div>`,
                        )
                        .join('')}
                </fieldset>
            </form>`;

        return document.getElementById('actionForm');
    }

    test('an object-shaped targets list (a sparse markup index) still ticks its rows', () => {
        const form = mountLumpSum([11, 22, 33]);

        // Mirrors what json_encode() produces for a PHP array keyed [1 => ...,
        // 2 => ...] — no key 0, so it is not a JSON "list" and decodes here as
        // a plain object rather than an array.
        const params = { targets: { 1: { debt_id: 22, amount: 50 }, 2: { debt_id: 33, amount: null } } };

        fillActionFields(form, 'lump_sum', params);

        expect(document.getElementById('lsTgt11').checked).toBe(false);
        expect(document.getElementById('lsTgt22').checked).toBe(true);
        expect(document.getElementById('lsTgt33').checked).toBe(true);

        const row22 = document.getElementById('lsTgt22').closest('[data-multi-row]');
        expect(row22.querySelector('[data-multi-amount]').disabled).toBe(false);
        expect(row22.querySelector('[data-multi-amount]').value).toBe('50');
    });

    test('a genuine array-shaped targets list still works', () => {
        const form = mountLumpSum([11, 22]);

        fillActionFields(form, 'lump_sum', { targets: [{ debt_id: 11, amount: 10 }] });

        expect(document.getElementById('lsTgt11').checked).toBe(true);
        expect(document.getElementById('lsTgt22').checked).toBe(false);
    });
});

// A transfer's promo is opt-in, the Edit Debt modal's shape. Closed, its
// fieldset is disabled — hidden alone, its required inputs would still post
// and could block the save with nothing on screen to explain why.
describe('the transfer promo opt-in', () => {
    function mountTransfer() {
        document.body.innerHTML = `
            <form id="actionForm">
                <fieldset data-action-fields="balance_transfer">
                    <label id="btGotoLabel">APR</label>
                    <button type="button" id="btGotoInfo" hidden></button>
                    <input type="number" id="btGotoApr">
                    <fieldset id="btPromoFields" class="d-none" disabled>
                        <input type="number" id="btPromoApr" required>
                        <input type="number" id="btPromoMonths" required>
                        <input type="checkbox" id="btDeferred">
                    </fieldset>
                    <button type="button" id="btPromoAdd"></button>
                    <input type="text" id="btMinimum">
                </fieldset>
            </form>`;

        return {
            form: document.getElementById('actionForm'),
            promo: document.getElementById('btPromoFields'),
            label: document.getElementById('btGotoLabel'),
            info: document.getElementById('btGotoInfo'),
            add: document.getElementById('btPromoAdd'),
        };
    }

    test('a new transfer opens without a promo, its fields pre-filled for Add', () => {
        const ctx = mountTransfer();

        fillActionFields(ctx.form, 'balance_transfer', {});

        expect(ctx.promo.disabled).toBe(true);
        expect(ctx.promo.classList.contains('d-none')).toBe(true);
        expect(ctx.add.classList.contains('d-none')).toBe(false);
        expect(ctx.label.textContent).toBe('APR');
        expect(ctx.info.hidden).toBe(true);
        expect(document.getElementById('btPromoMonths').value).toBe('12');
        expect(document.getElementById('btPromoApr').value).toBe('0');
    });

    test('a stored promo reopens with the block shown and the rate read as the one after it', () => {
        const ctx = mountTransfer();

        fillActionFields(ctx.form, 'balance_transfer', {
            promo_months: 18, promo_apr_pct: 1.99, goto_apr_pct: 24, deferred_interest: true,
        });

        expect(ctx.promo.disabled).toBe(false);
        expect(ctx.promo.classList.contains('d-none')).toBe(false);
        expect(ctx.add.classList.contains('d-none')).toBe(true);
        expect(ctx.label.textContent).toBe('Rate after promo');
        expect(ctx.info.hidden).toBe(false);
        expect(document.getElementById('btPromoMonths').value).toBe('18');
        expect(document.getElementById('btDeferred').checked).toBe(true);
    });

    test('closing it again restores the plain APR', () => {
        const ctx = mountTransfer();

        setTransferPromo(ctx.form, true);
        setTransferPromo(ctx.form, false);

        expect(ctx.promo.disabled).toBe(true);
        expect(ctx.label.textContent).toBe('APR');
        expect(ctx.info.hidden).toBe(true);
    });
});

// The debt modal's "what this loan pays for" block. The new-asset fields carry
// `required`, so they must be *disabled*, not merely hidden, unless "a new
// one" is chosen, or a debt naming nothing could never be saved.
describe('syncAssetPicker', () => {
    function mountPicker(value) {
        document.body.innerHTML = `
            <form id="debtForm">
              <select id="debtAsset">
                <option value="">none</option><option value="3">Home</option><option value="new">new</option>
              </select>
              <fieldset id="assetNewFields" class="d-none" disabled>
                <input name="asset_name" required>
              </fieldset>
            </form>`;
        const form = document.getElementById('debtForm');
        form.querySelector('#debtAsset').value = value;
        syncAssetPicker(form);
        return form.querySelector('#assetNewFields');
    }

    test('opens and enables the fields for a new asset', () => {
        const fields = mountPicker('new');
        expect(fields.disabled).toBe(false);
        expect(fields.classList.contains('d-none')).toBe(false);
    });

    test.each(['', '3'])('keeps them closed and disabled for %j', (value) => {
        const fields = mountPicker(value);
        expect(fields.disabled).toBe(true);
        expect(fields.classList.contains('d-none')).toBe(true);
    });
});

// The offer analyzer's walk-through screens carry the single form's id, for
// the ticked-minimums line and the savings buttons, but no kind select: the
// kind is chosen on the intro. A throw there would abandon every initialiser
// after it (the page-module rule).
describe('a walk-through screen of the offer analyzer', () => {
    beforeEach(() => {
        document.body.innerHTML = `
            <form id="offerForm">
                <div data-multi-row>
                    <input type="checkbox" data-multi-check id="anSrc1" value="1" data-committed="150">
                    <input type="text" data-multi-amount disabled>
                </div>
                <div data-source-minimums></div>
            </form>`;
    });

    test('starts without a kind select and still says what the ticked balance costs', () => {
        expect(() => initDebtAdvisor()).not.toThrow();

        const box = document.getElementById('anSrc1');
        box.checked = true;
        box.dispatchEvent(new Event('change', { bubbles: true }));

        expect(document.querySelector('[data-source-minimums]').textContent).toContain('$150');
        expect(document.querySelector('[data-multi-amount]').disabled).toBe(false);

        box.dataset.balance = '6000';
        const amount = document.querySelector('[data-multi-amount]');
        amount.value = '4000';
        amount.dispatchEvent(new Event('input', { bubbles: true }));
        expect(document.querySelector('[data-source-minimums]').textContent).toContain('take $100');
        expect(document.querySelector('[data-source-minimums]').textContent).not.toContain('saved as a plan');

        // Only a transfer's plan has a payment to change; a loan's is its contract.
        document.getElementById('offerForm').insertAdjacentHTML('beforeend', '<input type="hidden" name="offer_kind" value="balance_transfer">');
        amount.dispatchEvent(new Event('input', { bubbles: true }));
        expect(document.querySelector('[data-source-minimums]').textContent).toContain('once this is saved as a plan');
    });
});
