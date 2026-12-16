// Payee rules written from the ledger: the copy the reach line speaks, and the
// two dialogs' halves of choosing what is posted.
//
// The PHP suite renders the markup and checks every write again
// (LedgerRuleTest); what only this file can see is which mode the edit dialog
// offers a row, what the bulk tick sends, and that a slow answer for a
// half-typed pattern never paints over the newest one.

import { beforeEach, describe, expect, test, vi } from 'vitest';
import {
    holderLine,
    initBulkRuleOffer,
    initTransactionRule,
    introLine,
    mountRuleFields,
    reachLine,
    waitingLabel,
} from './ledger-rules';

const FIELDS = (prefix) => `
    <div data-rule-fields data-reach-url="/accounts/7/rules/reach">
        <input id="${prefix}Pattern" data-rule-pattern>
        <select id="${prefix}MatchField" data-rule-match-field>
            <option value="payee">in payee</option><option value="memo">in memo</option><option value="either">in payee or memo</option>
        </select>
        <div data-rule-reach></div>
        <div class="d-none" data-rule-waiting>
            <input type="checkbox" checked data-rule-file-waiting><label data-rule-waiting-label></label>
        </div>
    </div>`;

const CATEGORIES = '<option value="">— Uncategorized —</option><option value="4">Groceries</option><option value="9">Fuel</option>';

const $ = (selector) => document.querySelector(selector);
const flush = () => new Promise((resolve) => setTimeout(resolve, 0));

const reach = (overrides = {}) => ({
    matches: 0, decides: 0, filed: 0, waiting: [], elsewhere: [], elsewhere_total: 0,
    outranked: 0, outranked_by: null, released: 0, matches_row: null, duplicate: null,
    ...overrides,
});

describe('reachLine', () => {
    test('breaks a match down by where each row sits now', () => {
        expect(reachLine(reach({
            matches: 14, filed: 9, waiting: [1, 2, 3],
            elsewhere: [{ category: 'Pharmacy', count: 2, example: 'WALGREENS #1234' }], elsewhere_total: 2,
        }), 'Fuel')).toBe(
            'Matches 14 transactions in this account: 9 already under Fuel, 3 uncategorized, '
            + '2 under Pharmacy (e.g. WALGREENS #1234). Rules never move a transaction you have already filed.',
        );
    });

    test('counts what it does not name, and what an earlier rule files first', () => {
        expect(reachLine(reach({
            matches: 9,
            elsewhere: [{ category: 'A', count: 3, example: 'X' }], elsewhere_total: 4,
            outranked: 5, outranked_by: { pattern: 'SHELL', category: 'Fuel' },
        }), 'Fuel')).toBe(
            'Matches 9 transactions in this account: 3 under A (e.g. X), 1 under other categories, '
            + '5 filed first by your rule “SHELL”. Rules never move a transaction you have already filed.',
        );
    });

    test('says when the pattern misses the row it was written from', () => {
        expect(reachLine(reach({ matches_row: false }), 'Fuel'))
            .toBe('It does not match this transaction. Nothing in this account matches it yet.');
        expect(reachLine(reach({ matches: 1, filed: 1, matches_row: true }), 'Fuel'))
            .toBe('Matches 1 transaction in this account: 1 already under Fuel.');
    });

    test('names a duplicate rather than counting', () => {
        expect(reachLine(reach({ matches: 3, duplicate: { pattern: 'Shell Oil', category: 'Fuel' } }), 'Fuel'))
            .toBe('You already have a rule for “Shell Oil” (into Fuel). Edit that one instead.');
    });

    test('says which rows an edit lets go', () => {
        expect(reachLine(reach({ matches: 1, filed: 1, released: 2 }), 'Fuel'))
            .toBe('Matches 1 transaction in this account: 1 already under Fuel. 2 it matched before no longer match, and keep their category.');
    });

    test('does not invent a category name when none is chosen', () => {
        expect(reachLine(reach({ matches: 2, filed: 2 }), '')).toBe('Matches 2 transactions in this account: 2 already filed.');
    });
});

describe('the small sentences', () => {
    test('waitingLabel', () => {
        expect(waitingLabel(1)).toBe('Also file the uncategorized transaction it matches here now');
        expect(waitingLabel(3)).toBe('Also file the 3 uncategorized transactions it matches here now');
    });

    test('introLine says where the rule files, and when an edit moves it', () => {
        expect(introLine({ editing: false, target: '' })).toBe('Choose a category above for the rule to file into.');
        expect(introLine({ editing: false, target: 'Fuel' })).toMatch(/^Files new transactions into Fuel/);
        expect(introLine({ editing: true, target: 'Fuel', was: 'Fuel' })).toMatch(/^Files into Fuel\./);
        expect(introLine({ editing: true, target: 'Groceries', was: 'Fuel' })).toMatch(/^Will file into Groceries instead of Fuel\./);
    });

    test('holderLine says files or would file, never filed', () => {
        expect(holderLine({ pattern: 'SHELL', category: 'Fuel', filesHere: true })).toBe('Your rule “SHELL” files this payee under Fuel.');
        expect(holderLine({ pattern: 'SHELL', category: 'Fuel', filesHere: false })).toBe('Your rule “SHELL” would file this payee under Fuel.');
    });
});

describe('mountRuleFields', () => {
    let picker;

    beforeEach(() => {
        document.body.innerHTML = `<select id="cat">${CATEGORIES}</select>${FIELDS('t')}`;
        picker = $('#cat');
    });

    test('asks with the pattern, the field and the rest of the query, skipping blanks', async () => {
        const request = vi.fn().mockResolvedValue(reach({ matches: 1, waiting: [5] }));
        picker.value = '9';
        const fields = mountRuleFields(document.body, {
            request, params: () => ({ category_id: picker.value, rule_id: '', exclude: [3, 4] }), categoryName: () => 'Fuel',
        });

        fields.set('SHELL OIL', 'memo');
        await fields.refresh();

        const url = new URL(request.mock.calls[0][0], 'https://x.invalid');
        expect(url.pathname).toBe('/accounts/7/rules/reach');
        expect(url.searchParams.get('pattern')).toBe('SHELL OIL');
        expect(url.searchParams.get('match_field')).toBe('memo');
        expect(url.searchParams.get('category_id')).toBe('9');
        expect(url.searchParams.has('rule_id')).toBe(false);
        expect(url.searchParams.getAll('exclude[]')).toEqual(['3', '4']);
        expect($('[data-rule-reach]').textContent).toBe('Matches 1 transaction in this account: 1 uncategorized.');
        expect($('[data-rule-waiting]').classList.contains('d-none')).toBe(false);
        expect(fields.values()).toEqual({ pattern: 'SHELL OIL', match_field: 'memo', file_waiting: true });
    });

    test('a slow answer for an older pattern never paints over the newest', async () => {
        let releaseOld;
        const request = vi.fn()
            .mockImplementationOnce(() => new Promise((resolve) => { releaseOld = resolve; }))
            .mockResolvedValueOnce(reach({ matches: 2, filed: 2 }));
        const fields = mountRuleFields(document.body, { request, params: () => ({}), categoryName: () => 'Fuel' });

        fields.set('SHE');
        const old = fields.refresh();
        fields.set('SHELL OIL');
        await fields.refresh();
        releaseOld(reach({ matches: 40 }));
        await old;

        expect($('[data-rule-reach]').textContent).toBe('Matches 2 transactions in this account: 2 already under Fuel.');
    });

    test('nothing to file hides the checkbox, and it is not sent as asked', async () => {
        const request = vi.fn().mockResolvedValue(reach({ matches: 1, filed: 1 }));
        const fields = mountRuleFields(document.body, { request, params: () => ({}), categoryName: () => 'Fuel' });
        fields.set('SHELL');
        await fields.refresh();

        expect($('[data-rule-waiting]').classList.contains('d-none')).toBe(true);
        expect(fields.values().file_waiting).toBe(false);
    });

    test('a refused ask says nothing rather than something stale', async () => {
        const request = vi.fn().mockResolvedValueOnce(reach({ matches: 1, filed: 1 })).mockRejectedValueOnce(new Error('422'));
        const fields = mountRuleFields(document.body, { request, params: () => ({}), categoryName: () => 'Fuel' });
        fields.set('SHELL');
        await fields.refresh();
        await fields.refresh();

        expect($('[data-rule-reach]').textContent).toBe('');
    });

    test('an empty pattern asks nothing', async () => {
        const request = vi.fn();
        const fields = mountRuleFields(document.body, { request, params: () => ({}), categoryName: () => '' });
        fields.set('   ');
        await fields.refresh();

        expect(request).not.toHaveBeenCalled();
    });

    test('typing waits for a pause before asking', async () => {
        vi.useFakeTimers();
        const request = vi.fn().mockResolvedValue(reach());
        mountRuleFields(document.body, { request, params: () => ({}), categoryName: () => '', wait: 300 });
        const input = $('[data-rule-pattern]');

        for (const text of ['S', 'SH', 'SHE']) {
            input.value = text;
            input.dispatchEvent(new Event('input'));
        }
        vi.advanceTimersByTime(299);
        expect(request).not.toHaveBeenCalled();
        vi.advanceTimersByTime(1);
        expect(request).toHaveBeenCalledTimes(1);
        vi.useRealTimers();
    });
});

describe('initTransactionRule', () => {
    function mount() {
        document.body.innerHTML = `
            <div id="transactionModal"><form>
                <div id="txnCategoryField"><select id="txnCategory">${CATEGORIES}</select></div>
                <div class="d-none" id="txnRuleField">
                    <div class="d-none" data-rule-holder><span data-rule-holder-text></span><button type="button" data-rule-edit>Edit rule</button></div>
                    <button type="button" data-rule-add>Always file payees like this…</button>
                    <div class="d-none" data-rule-editor>
                        <input type="hidden" name="rule[open]" value="0" data-rule-open>
                        <input type="hidden" name="rule[id]" value="" data-rule-id>
                        <span data-rule-editor-title></span><button type="button" data-rule-cancel>Leave out</button>
                        <p data-rule-intro></p>
                        ${FIELDS('txnRule')}
                    </div>
                </div>
            </form></div>`;
    }

    function trigger(data) {
        const button = document.createElement('button');
        Object.assign(button.dataset, { mode: 'edit', id: '12', payee: 'SHELL OIL 5721', category: '9', ...data });
        return button;
    }

    function show(button) {
        const e = new Event('show.bs.modal');
        e.relatedTarget = button;
        $('#transactionModal').dispatchEvent(e);
    }

    const visible = (selector) => !$(selector).classList.contains('d-none');

    beforeEach(mount);

    test('a row no rule matches is offered Add, prefilled with its proposal', async () => {
        const request = vi.fn().mockResolvedValue(reach({ matches: 1, filed: 1, matches_row: true }));
        initTransactionRule(document, request);
        $('#txnCategory').value = '9';
        show(trigger({ ruleProposal: 'SHELL OIL' }));

        expect(visible('#txnRuleField')).toBe(true);
        expect(visible('[data-rule-add]')).toBe(true);
        expect(visible('[data-rule-holder]')).toBe(false);

        $('[data-rule-add]').click();
        await flush();

        expect($('[data-rule-open]').value).toBe('1');
        expect($('[data-rule-id]').value).toBe('');
        expect($('[data-rule-pattern]').value).toBe('SHELL OIL');
        expect($('[data-rule-editor-title]').textContent).toBe('New payee rule');
        expect($('[data-rule-intro]').textContent).toMatch(/^Files new transactions into Fuel/);
        expect(visible('[data-rule-add]')).toBe(false);

        const url = new URL(request.mock.calls[0][0], 'https://x.invalid');
        expect(url.searchParams.get('row')).toBe('12');
        expect(url.searchParams.getAll('exclude[]')).toEqual(['12']);
    });

    test('a row a rule matches names it and offers only Edit rule', async () => {
        const request = vi.fn().mockResolvedValue(reach());
        initTransactionRule(document, request);
        $('#txnCategory').value = '4';
        show(trigger({ category: '4', ruleId: '3', rulePattern: 'SHELL', ruleField: 'either', ruleCategory: '9', ruleCategoryName: 'Fuel' }));

        expect(visible('[data-rule-add]')).toBe(false);
        expect($('[data-rule-holder-text]').textContent).toBe('Your rule “SHELL” would file this payee under Fuel.');

        $('[data-rule-edit]').click();
        await flush();

        expect($('[data-rule-id]').value).toBe('3');
        expect($('[data-rule-pattern]').value).toBe('SHELL');
        expect($('[data-rule-match-field]').value).toBe('either');
        expect($('[data-rule-editor-title]').textContent).toBe('Edit rule “SHELL”');
        // The picker holds Groceries, so saving moves the rule; it says so.
        expect($('[data-rule-intro]').textContent).toMatch(/^Will file into Groceries instead of Fuel\./);
        expect(new URL(request.mock.calls[0][0], 'https://x.invalid').searchParams.get('rule_id')).toBe('3');
    });

    test('Edit rule from an uncategorized row starts the picker on the rule\'s category', () => {
        initTransactionRule(document, vi.fn().mockResolvedValue(reach()));
        $('#txnCategory').value = '';
        show(trigger({ category: '', ruleId: '3', rulePattern: 'KROGER', ruleField: 'payee', ruleCategory: '4', ruleCategoryName: 'Groceries' }));

        $('[data-rule-edit]').click();

        expect($('#txnCategory').value).toBe('4');
        expect($('[data-rule-intro]').textContent).toMatch(/^Files into Groceries\./);
    });

    test('Add from an uncategorized row leaves the choice to the reader', () => {
        initTransactionRule(document, vi.fn().mockResolvedValue(reach()));
        $('#txnCategory').value = '';
        show(trigger({ category: '', ruleProposal: 'SHELL OIL' }));

        $('[data-rule-add]').click();

        expect($('#txnCategory').value).toBe('');
        expect($('[data-rule-intro]').textContent).toBe('Choose a category above for the rule to file into.');
    });

    test('Leave out closes the section so nothing is posted', () => {
        initTransactionRule(document, vi.fn().mockResolvedValue(reach()));
        show(trigger({ ruleProposal: 'SHELL OIL' }));
        $('[data-rule-add]').click();
        $('[data-rule-cancel]').click();

        expect($('[data-rule-open]').value).toBe('0');
        expect(visible('[data-rule-editor]')).toBe(false);
        expect(visible('[data-rule-add]')).toBe(true);
    });

    test('a new transaction and a transfer leg are offered nothing', () => {
        initTransactionRule(document, vi.fn());
        show(trigger({ mode: 'new' }));
        expect(visible('#txnRuleField')).toBe(false);

        show(trigger({ transfer: '1' }));
        expect(visible('#txnRuleField')).toBe(false);
    });

    test('reopening the dialog starts closed, whatever the last row left open', () => {
        initTransactionRule(document, vi.fn().mockResolvedValue(reach()));
        show(trigger({ ruleProposal: 'SHELL OIL' }));
        $('[data-rule-add]').click();
        show(trigger({ id: '13', ruleProposal: 'EXXON' }));

        expect($('[data-rule-open]').value).toBe('0');
        expect(visible('[data-rule-editor]')).toBe(false);
    });

    test('split mode hides the section and closes it', async () => {
        const controls = initTransactionRule(document, vi.fn().mockResolvedValue(reach()));
        show(trigger({ ruleProposal: 'SHELL OIL' }));
        $('[data-rule-add]').click();

        $('#txnCategoryField').classList.add('d-none');
        controls.render();

        expect(visible('#txnRuleField')).toBe(false);
        expect($('[data-rule-open]').value).toBe('0');
    });
});

describe('initBulkRuleOffer', () => {
    function mount() {
        document.body.innerHTML = `
            <div id="bulkCategoryModal">
                <select id="bulkCategory">${CATEGORIES}</select>
                <div class="d-none" data-bulk-rule data-derive-url="/accounts/7/rules/derive">
                    <input type="checkbox" data-bulk-rule-on>
                    <div class="d-none" data-bulk-rule-body>${FIELDS('bulkRule')}</div>
                </div>
                <p class="d-none" data-bulk-rule-none></p>
            </div>`;
    }

    beforeEach(mount);

    test('returns null where the dialog has no offer', () => {
        document.body.innerHTML = '<div id="bulkCategoryModal"></div>';
        expect(initBulkRuleOffer(document, vi.fn())).toBeNull();
    });

    test('a shared pattern is offered unticked, and sent only once ticked', async () => {
        const request = vi.fn(async (url) => (url.includes('derive') ? { pattern: 'SHELL OIL', payees: 2 } : reach({ matches: 2 })));
        const offer = initBulkRuleOffer(document, request);

        await offer.open({ ids: [1, 2] });

        expect(request).toHaveBeenCalledWith('/accounts/7/rules/derive', { method: 'POST', body: { ids: [1, 2] } });
        expect($('[data-bulk-rule]').classList.contains('d-none')).toBe(false);
        expect($('[data-bulk-rule-on]').checked).toBe(false);
        expect(offer.payload()).toBeNull();

        $('[data-bulk-rule-on]').checked = true;
        $('[data-bulk-rule-on]').dispatchEvent(new Event('change'));
        await flush();

        expect($('[data-bulk-rule-body]').classList.contains('d-none')).toBe(false);
        expect(offer.payload()).toEqual({ pattern: 'SHELL OIL', match_field: 'payee', file_waiting: false });
        // The selection is being filed anyway, so it is not counted as waiting.
        const reachUrl = new URL(request.mock.calls[1][0], 'https://x.invalid');
        expect(reachUrl.searchParams.getAll('exclude[]')).toEqual(['1', '2']);
    });

    test('payees with nothing in common say so, and offer no tick', async () => {
        const offer = initBulkRuleOffer(document, vi.fn().mockResolvedValue({ pattern: null, payees: 2 }));
        await offer.open({ ids: [1, 2] });

        expect($('[data-bulk-rule]').classList.contains('d-none')).toBe(true);
        expect($('[data-bulk-rule-none]').textContent).toBe('These payees share no text to make a rule from.');
        expect(offer.payload()).toBeNull();
    });

    test('reopening clears the last selection\'s tick', async () => {
        const request = vi.fn().mockResolvedValue({ pattern: 'SHELL OIL', payees: 1 });
        const offer = initBulkRuleOffer(document, request);
        await offer.open({ ids: [1] });
        $('[data-bulk-rule-on]').checked = true;

        await offer.open({ all: true, filter: {} });

        expect($('[data-bulk-rule-on]').checked).toBe(false);
        expect(offer.payload()).toBeNull();
    });

    test('a failed derive leaves the dialog as it was', async () => {
        const offer = initBulkRuleOffer(document, vi.fn().mockRejectedValue(new Error('403')));
        await offer.open({ ids: [1] });

        expect($('[data-bulk-rule]').classList.contains('d-none')).toBe(true);
        expect($('[data-bulk-rule-none]').classList.contains('d-none')).toBe(true);
    });
});
