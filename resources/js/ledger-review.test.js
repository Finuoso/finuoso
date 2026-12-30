// The ledger's category review lines. The PHP suite renders the modal and
// never runs this module, so what a line *posts* — which fields are enabled
// beside which answer — is decided here alone.

import { beforeEach, describe, expect, test, vi } from 'vitest';
import { initLedgerReview } from './ledger-review';

function mount({ withSource = true, always = true, alwaysChecked = true } = {}) {
    document.body.innerHTML = `
        ${withSource ? `
        <select id="txnCategory">
            <option value="">— Uncategorized —</option>
            <optgroup label="Cash Out · Food">
                <option value="4">Groceries</option>
                <option value="7">Dining Out</option>
            </optgroup>
            <optgroup label="Cash Out · Home">
                <option value="9">Household</option>
            </optgroup>
        </select>` : ''}
        <ul>
            <li data-suggestion-group>
                <input type="radio" name="g[a][action]" value="use" checked>
                <input type="radio" name="g[a][action]" value="skip">
                <input type="radio" name="g[a][action]" value="dismiss">
                ${always ? `
                <div data-suggestion-always>
                    <input type="checkbox" name="g[a][always]" value="1" ${alwaysChecked ? 'checked' : ''}>
                    under <span data-suggestion-always-category>Groceries</span>
                </div>` : ''}
                <div data-suggestion-change>
                    <button type="button" data-suggestion-change-open>Change category…</button>
                    <div class="d-none" data-suggestion-change-field>
                        <select disabled name="g[a][category_id]" data-suggestion-category data-suggested="4"></select>
                    </div>
                </div>
                <div class="d-none" data-suggestion-never>dropped</div>
            </li>
        </ul>`;
    initLedgerReview(document);
}

const $ = (selector) => document.querySelector(selector);
const choose = (value) => {
    const radio = document.querySelector(`input[type="radio"][value="${value}"]`);
    radio.checked = true;
    radio.dispatchEvent(new Event('change'));
};
const pick = (value) => {
    $('[data-suggestion-category]').value = value;
    $('[data-suggestion-category]').dispatchEvent(new Event('change'));
};

describe('the review line', () => {
    beforeEach(() => mount());

    test('posts no category until Change is opened', () => {
        expect($('[data-suggestion-category]').disabled).toBe(true);
        expect($('[data-suggestion-category]').options.length).toBe(0);
    });

    test('Change clones the transaction picker without its placeholder, on the suggestion', () => {
        $('[data-suggestion-change-open]').click();
        const picker = $('[data-suggestion-category]');

        expect(picker.disabled).toBe(false);
        expect(picker.value).toBe('4');
        expect([...picker.options].map((o) => o.value)).toEqual(['4', '7', '9']);
        expect(picker.querySelectorAll('optgroup').length).toBe(2);
        expect($('[data-suggestion-change-field]').classList.contains('d-none')).toBe(false);
        expect($('[data-suggestion-change-open]').classList.contains('d-none')).toBe(true);
    });

    test('choosing another category renames the rule and unticks it once', () => {
        $('[data-suggestion-change-open]').click();
        pick('9');

        expect($('[data-suggestion-always-category]').textContent).toBe('Household');
        expect($('[data-suggestion-always] input').checked).toBe(false);

        // Re-ticked by the reader, a further change leaves it alone.
        $('[data-suggestion-always] input').checked = true;
        pick('7');
        expect($('[data-suggestion-always] input').checked).toBe(true);
        expect($('[data-suggestion-always-category]').textContent).toBe('Dining Out');

        pick('4');
        expect($('[data-suggestion-always-category]').textContent).toBe('Groceries');
    });

    test('any answer but Use disables the picker and the tick, so neither posts', () => {
        $('[data-suggestion-change-open]').click();
        choose('skip');
        expect($('[data-suggestion-category]').disabled).toBe(true);
        expect($('[data-suggestion-always] input').disabled).toBe(true);
        expect($('[data-suggestion-change]').classList.contains('d-none')).toBe(true);

        choose('dismiss');
        expect($('[data-suggestion-never]').classList.contains('d-none')).toBe(false);

        choose('use');
        expect($('[data-suggestion-category]').disabled).toBe(false);
        expect($('[data-suggestion-never]').classList.contains('d-none')).toBe(true);
    });
});

test('without a source picker the Change link hides instead of offering an empty list', () => {
    mount({ withSource: false });
    expect($('[data-suggestion-change]').classList.contains('d-none')).toBe(true);
    $('[data-suggestion-change-open]').click();
    expect($('[data-suggestion-category]').disabled).toBe(true);
});

describe('the manual run', () => {
    const fakeWindow = (href) => {
        const win = { location: { href }, history: { state: { s: 1 }, replaceState: vi.fn() } };
        return win;
    };

    test('opens the review by itself and drops the run flag from the address', () => {
        document.body.innerHTML = '<div id="suggestionsModal" data-auto-open></div>';
        const open = vi.fn();
        const win = fakeWindow('https://app.test/accounts/3/ledger?category=4&categorize=1&page=2');

        initLedgerReview(document, open, win);

        expect(open).toHaveBeenCalledWith(document.getElementById('suggestionsModal'));
        expect(win.history.replaceState).toHaveBeenCalledWith(
            { s: 1 }, '', 'https://app.test/accounts/3/ledger?category=4&page=2',
        );
    });

    test('a review drawn for the banner waits to be asked', () => {
        document.body.innerHTML = '<div id="suggestionsModal"></div>';
        const open = vi.fn();
        const win = fakeWindow('https://app.test/accounts/3/ledger');

        initLedgerReview(document, open, win);

        expect(open).not.toHaveBeenCalled();
        expect(win.history.replaceState).not.toHaveBeenCalled();
    });
});

test('a filed line has no answers, so its picker posts once it is opened', () => {
    document.body.innerHTML = `
        <select id="txnCategory"><option value="">—</option><option value="4">Groceries</option><option value="9">Household</option></select>
        <li data-filed-group>
            <div data-suggestion-change>
                <button type="button" data-suggestion-change-open>Change category…</button>
                <div class="d-none" data-suggestion-change-field>
                    <select disabled name="filed[a][category_id]" data-suggestion-category data-suggested="4"></select>
                </div>
            </div>
        </li>`;
    initLedgerReview(document);

    expect($('[data-suggestion-change]').classList.contains('d-none')).toBe(false);
    expect($('[data-suggestion-category]').disabled).toBe(true);

    $('[data-suggestion-change-open]').click();
    expect($('[data-suggestion-category]').disabled).toBe(false);
    expect($('[data-suggestion-category]').value).toBe('4');
});

test('a line with no rule to offer still changes category', () => {
    mount({ always: false });
    $('[data-suggestion-change-open]').click();
    pick('9');
    expect($('[data-suggestion-category]').value).toBe('9');
});

describe('a card payment line', () => {
    test('Never says what it does, and only while it is chosen', () => {
        document.body.innerHTML = `<ul><li data-payment-group>
            <input type="radio" name="p" value="use" checked><input type="radio" name="p" value="dismiss">
            <div data-suggestion-never class="d-none"></div></li></ul>`;
        initLedgerReview(document, () => {});
        const note = document.querySelector('[data-suggestion-never]');
        const pick = (value) => {
            const radio = document.querySelector(`input[value=${value}]`);
            radio.checked = true;
            radio.dispatchEvent(new Event('change'));
        };

        expect(note.classList.contains('d-none')).toBe(true);
        pick('dismiss');
        expect(note.classList.contains('d-none')).toBe(false);
        pick('use');
        expect(note.classList.contains('d-none')).toBe(true);
    });
});
