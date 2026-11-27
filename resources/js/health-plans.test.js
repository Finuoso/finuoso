// The Plans tab's modal: which inputs each benefit rule leaves on, and the
// HSA/FSA pairing the server refuses — offered only where it can be saved.

import { afterEach, describe, expect, test } from 'vitest';
import { syncAccounts, syncEmbedded, syncPremiumPeriod, syncRow } from './health-plans';

afterEach(() => {
    document.body.innerHTML = '';
});

function row(rule) {
    document.body.innerHTML = `<table><tr data-benefit="specialist">
        <td><select data-benefit-rule>
            <option value="copay">c</option><option value="deductible_then_coinsurance">d</option><option value="no_charge">n</option>
        </select></td>
        <td><input data-benefit-copay></td><td><input data-benefit-coinsurance></td></tr></table>`;
    const tr = document.querySelector('tr');
    tr.querySelector('select').value = rule;

    return tr;
}

describe('a benefit row', () => {
    test('a copay rule takes a copay and no coinsurance', () => {
        const tr = row('copay');
        syncRow(tr);

        expect(tr.querySelector('[data-benefit-copay]').disabled).toBe(false);
        expect(tr.querySelector('[data-benefit-copay]').required).toBe(true);
        expect(tr.querySelector('[data-benefit-coinsurance]').disabled).toBe(true);
    });

    test('a coinsurance rule takes a rate and no copay', () => {
        const tr = row('deductible_then_coinsurance');
        syncRow(tr);

        expect(tr.querySelector('[data-benefit-copay]').disabled).toBe(true);
        expect(tr.querySelector('[data-benefit-coinsurance]').disabled).toBe(false);
    });

    test('no charge takes neither', () => {
        const tr = row('no_charge');
        syncRow(tr);

        expect(tr.querySelector('[data-benefit-copay]').disabled).toBe(true);
        expect(tr.querySelector('[data-benefit-coinsurance]').disabled).toBe(true);
    });
});

function accounts({ eligible = false, employee = '', kind = 'none' } = {}) {
    document.body.innerHTML = `<form id="f">
        <input type="checkbox" id="healthPlanHsaEligible" ${eligible ? 'checked' : ''}>
        <div id="healthPlanHsaFields"><input id="healthPlanHsaEmployee" value="${employee}"><input id="healthPlanHsaEmployer" value=""></div>
        <select id="healthPlanFsaKind"><option value="none">n</option><option value="general">g</option><option value="limited">l</option></select>
        <div data-fsa-field><input id="healthPlanFsaElection"></div>
    </form>`;
    document.getElementById('healthPlanFsaKind').value = kind;
    const form = document.getElementById('f');
    syncAccounts(form);

    return form;
}

describe('the accounts beside a plan', () => {
    test('the HSA fields only appear on an HSA-eligible plan', () => {
        accounts({ eligible: false });
        expect(document.getElementById('healthPlanHsaFields').classList.contains('d-none')).toBe(true);
        expect(document.getElementById('healthPlanHsaEmployee').disabled).toBe(true);

        accounts({ eligible: true });
        expect(document.getElementById('healthPlanHsaFields').classList.contains('d-none')).toBe(false);
    });

    test('HSA money takes the healthcare FSA off the menu and moves a chosen one to limited', () => {
        accounts({ eligible: true, employee: '1000', kind: 'general' });
        const kind = document.getElementById('healthPlanFsaKind');

        expect(kind.querySelector('option[value="general"]').disabled).toBe(true);
        expect(kind.value).toBe('limited');
    });

    test('with no FSA its amounts are hidden and not posted', () => {
        accounts({ kind: 'none' });

        expect(document.querySelector('[data-fsa-field]').classList.contains('d-none')).toBe(true);
        expect(document.getElementById('healthPlanFsaElection').disabled).toBe(true);
    });
});

describe('the premium unit', () => {
    function form(period) {
        document.body.innerHTML = `<form id="f">
            <select name="premium_period"><option value="paycheck">p</option><option value="month">m</option></select>
            <div data-premium-period-tip="paycheck">paid every two weeks</div>
            <div data-premium-period-tip="month" hidden>12 times a year</div>
        </form>`;
        document.querySelector('select').value = period;

        return document.getElementById('f');
    }

    test('per paycheck shows the pay frequency it is multiplied by', () => {
        const f = form('paycheck');
        syncPremiumPeriod(f);

        expect(f.querySelector('[data-premium-period-tip="paycheck"]').hidden).toBe(false);
        expect(f.querySelector('[data-premium-period-tip="month"]').hidden).toBe(true);
    });

    test('per month hides it', () => {
        const f = form('month');
        syncPremiumPeriod(f);

        expect(f.querySelector('[data-premium-period-tip="paycheck"]').hidden).toBe(true);
        expect(f.querySelector('[data-premium-period-tip="month"]').hidden).toBe(false);
    });
});

describe('the per-person deductible under family coverage', () => {
    test('is only offered while the deductible is embedded', () => {
        document.body.innerHTML = `<form id="f">
            <input type="checkbox" id="healthPlanEmbedded" checked>
            <input id="healthPlanDedEmb">
        </form>`;
        const f = document.getElementById('f');
        const amount = document.getElementById('healthPlanDedEmb');

        syncEmbedded(f);
        expect(amount.disabled).toBe(false);

        document.getElementById('healthPlanEmbedded').checked = false;
        syncEmbedded(f);
        expect(amount.disabled).toBe(true);
    });
});
