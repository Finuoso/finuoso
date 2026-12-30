// The feed-change confirm: its wording, and that a change which needs confirming
// is held until the owner answers while one that does not just submits.
//
// The PHP suite renders the form and never runs the script, so this is the only
// cover for the hold-then-send flow and for which answers are offered.

import { beforeEach, describe, expect, test, vi } from 'vitest';
import { describeImpact, initBankLink, openOnHash, wireEdit, wireFedNote, wireStart } from './bank-link';

const base = {
    needs_confirm: true, unlinking: false, changes_ledger: true, creating: false,
    from_ledger: 'Ledger A', to_ledger: 'Ledger B', written: 12, movable: 10, movable_sum: '-340.50',
    transfers_left: 1, duplicates_left: 1, take_over_from: null, staged_to_write: 0,
    current_from: '2026-01-01', new_from: null, date_changed: false,
};

describe('describeImpact', () => {
    test('a ledger change offers to move what is movable, and says what stays', () => {
        const text = describeImpact(base, 'Everyday Checking');

        expect(text.move.show).toBe(true);
        expect(text.move.checked).toBe(true);
        expect(text.move.label).toContain('Move 10 transactions');
        expect(text.move.label).toContain('from Ledger A to Ledger B');
        expect(text.lines.join(' ')).toContain('Everyday Checking will feed Ledger B instead of Ledger A');
        expect(text.lines.join(' ')).toContain('1 transfer between Ledger A and Ledger B stay in Ledger A');
        expect(text.lines.join(' ')).toContain('1 transaction already in Ledger B');
    });

    test('the old ledger rises when what leaves it is net money out', () => {
        expect(describeImpact(base).lines.join(' ')).toContain("Ledger A's balance rises by $340.50");
        expect(describeImpact({ ...base, movable_sum: '120.00' }).lines.join(' ')).toContain("Ledger A's balance drops by $120.00");
    });

    test('a feed unlinked earlier names the ledger it last fed and still offers the move', () => {
        const text = describeImpact({ ...base, currently_linked: false }, 'Everyday Checking');

        expect(text.lines[0]).toBe('Everyday Checking is not linked now, but it last fed Ledger A. It will feed Ledger B.');
        expect(text.move.show).toBe(true);
    });

    test('nothing movable means no move choice, only a plain statement', () => {
        const text = describeImpact({ ...base, movable: 0, movable_sum: '0.00' });

        expect(text.move.show).toBe(false);
        expect(text.lines.join(' ')).toContain('they stay there');
    });

    test('a new ledger says it opens at the bank balance', () => {
        const text = describeImpact({ ...base, creating: true, to_ledger: null });

        expect(text.lines.join(' ')).toContain('a new ledger instead of Ledger A');
        expect(text.lines.join(' ')).toContain("opens at the bank's balance");
    });

    test('taking a ledger names the feed that loses it', () => {
        const text = describeImpact({ ...base, changes_ledger: true, from_ledger: null, take_over_from: 'Savings (Other Bank)' });

        expect(text.lines[0]).toContain('Ledger B is fed by Savings (Other Bank) today. That feed stops feeding it.');
    });

    test('an earlier date says what it adds, and asks nothing more', () => {
        const text = describeImpact({ ...base, changes_ledger: false, date_changed: true, new_from: '2025-12-01', staged_to_write: 3 });

        expect(text.lines.join(' ')).toContain('will be written, not just from');
        expect(text.lines.join(' ')).toContain('3 transactions already received');
        expect(text).not.toHaveProperty('fetchBack');
    });

    test('a later date says what stays', () => {
        const text = describeImpact({ ...base, changes_ledger: false, date_changed: true, new_from: '2026-02-01' });

        expect(text.lines.join(' ')).toContain('Rows already written stay where they are');
    });

    test('resetting an unlinked feed is its own confirm, with the duplicate warning', () => {
        const text = describeImpact({ ...base, changes_ledger: false, currently_linked: false, resettable: 4 }, 'Everyday Checking');

        expect(text.title).toBe('Reset Everyday Checking?');
        expect(text.confirm).toBeNull();
        expect(text.reset).toEqual({ show: true, label: 'Reset' });
        expect(text.lines[0]).toContain('4 transactions it wrote have since been deleted');
        expect(text.warning).toContain('may appear twice');
    });

    test('unlinking a feed with deleted rows offers unlinking alone or with a reset', () => {
        const text = describeImpact({ ...base, unlinking: true, resettable: 1 });

        expect(text.confirm).toBe('Unlink');
        expect(text.reset.label).toBe('Unlink and reset');
        expect(text.lines[0]).toContain('will stop feeding Ledger A');
        expect(text.lines[2]).toContain('1 transaction it wrote has since been deleted');
    });

    test('unlinking a feed whose rows were all deleted does not count zero of them', () => {
        const text = describeImpact({ ...base, unlinking: true, written: 0, resettable: 2 });

        expect(text.lines[1]).toBe('New transactions from the bank wait in staging until you link it again.');
    });

    test('nothing to reset offers no reset', () => {
        const text = describeImpact({ ...base, unlinking: true, resettable: 0 });

        expect(text.reset.show).toBe(false);
        expect(text.warning).toBe('');
    });

    test('unlinking says the written rows stay', () => {
        const text = describeImpact({ ...base, unlinking: true });

        expect(text.title).toBe('Stop feeding Ledger A?');
        expect(text.confirm).toBe('Unlink');
        expect(text.move.show).toBe(false);
    });
});

describe('the submit flow', () => {
    let fetchMock;
    let show;

    function mount() {
        document.head.innerHTML = '<meta name="csrf-token" content="t">';
        document.body.innerHTML = `
            <form class="bank-link-form" data-preview-url="/preview" data-remote-name="Everyday Checking">
                <input type="hidden" name="confirmed" disabled>
                <input type="hidden" name="move" disabled>
                <input type="hidden" name="reset" disabled>
                <select name="account_id"><option value=""></option><option value="5" selected>B</option></select>
                <input name="sync_from" value="">
            </form>
            <div class="modal" id="bankLinkConfirmModal">
                <h5 data-link-title></h5><ul data-link-lines></ul>
                <div data-link-move-field class="d-none"><input type="checkbox" data-link-move><label data-link-move-label></label></div>
                <div data-link-warning class="d-none"></div>
                <button data-link-reset class="d-none"></button>
                <button data-link-confirm></button>
            </div>`;
        const form = document.querySelector('form');
        form.submit = vi.fn();
        initBankLink();

        return form;
    }

    beforeEach(() => {
        show = vi.fn();
        window.bootstrap = { Modal: { getOrCreateInstance: () => ({ show, hide: vi.fn() }) } };
        fetchMock = vi.fn();
        vi.stubGlobal('fetch', fetchMock);
    });

    const answer = (body) => fetchMock.mockResolvedValue({ ok: true, status: 200, json: async () => body });
    const submit = async (form) => {
        form.dispatchEvent(new Event('submit', { cancelable: true }));
        await vi.waitFor(() => expect(fetchMock).toHaveBeenCalled());
        await new Promise((r) => setTimeout(r, 0));
    };

    test('a change that needs no confirmation just submits', async () => {
        answer({ ...base, needs_confirm: false });
        const form = mount();

        await submit(form);

        expect(form.submit).toHaveBeenCalledTimes(1);
        expect(show).not.toHaveBeenCalled();
        expect(fetchMock.mock.calls[0][0]).toBe('/preview?account_id=5');
    });

    test('a change that needs confirming is held, and confirming sends the answers', async () => {
        answer(base);
        const form = mount();

        await submit(form);
        expect(form.submit).not.toHaveBeenCalled();
        expect(show).toHaveBeenCalledTimes(1);

        document.querySelector('[data-link-confirm]').click();

        expect(form.submit).toHaveBeenCalledTimes(1);
        expect(form.elements.confirmed.value).toBe('1');
        expect(form.elements.move.value).toBe('1');
        expect(form.elements.reset.value).toBe('0');
        expect(form.elements.confirmed.disabled).toBe(false);
    });

    test('confirm posts once however often it is clicked', async () => {
        answer(base);
        const form = mount();

        await submit(form);
        const button = document.querySelector('[data-link-confirm]');
        button.click();
        button.click();

        expect(form.submit).toHaveBeenCalledTimes(1);
    });

    test('a page restored from the back-forward cache asks again', async () => {
        answer(base);
        const form = mount();
        await submit(form);
        document.querySelector('[data-link-confirm]').click();

        const restored = new Event('pageshow');
        restored.persisted = true;
        window.dispatchEvent(restored);

        expect(form.elements.confirmed.disabled).toBe(true);
        expect(form.dataset.sending).toBeUndefined();
    });

    test('unticking the move answer is sent as no', async () => {
        answer(base);
        const form = mount();

        await submit(form);
        document.querySelector('[data-link-move]').checked = false;
        document.querySelector('[data-link-confirm]').click();

        expect(form.elements.move.value).toBe('0');
    });

    test('the reset button sends the reset answer, and only it shows when there is nothing else to confirm', async () => {
        answer({ ...base, changes_ledger: false, currently_linked: false, resettable: 4 });
        const form = mount();

        await submit(form);
        const reset = document.querySelector('[data-link-reset]');
        expect(reset.classList.contains('d-none')).toBe(false);
        expect(document.querySelector('[data-link-confirm]').classList.contains('d-none')).toBe(true);
        expect(document.querySelector('[data-link-warning]').classList.contains('d-none')).toBe(false);

        reset.click();
        reset.click();

        expect(form.submit).toHaveBeenCalledTimes(1);
        expect(form.elements.confirmed.value).toBe('1');
        expect(form.elements.reset.value).toBe('1');
    });

    test('a failed preview submits and leaves the refusal to the server', async () => {
        fetchMock.mockRejectedValue(new Error('offline'));
        const form = mount();

        form.dispatchEvent(new Event('submit', { cancelable: true }));
        await vi.waitFor(() => expect(form.submit).toHaveBeenCalledTimes(1));

        expect(show).not.toHaveBeenCalled();
    });
});

// "Import from" under a feed's ledger choice. Markup mirrors
// accounts/partials/bank-start-choice.blade.php.
describe('import from', () => {
    const option = (key, label, value, date, readout, checked = false) => `
        <div class="form-check"><input type="radio" name="sync_from" id="s-${key}" value="${value}"
               data-date="${date}" data-readout="${readout}" ${checked ? 'checked' : ''}>
        <label for="s-${key}">${label}</label></div>`;
    const choice = (readout, options = []) => `
        <div><span data-start-readout>${readout}</span>${options.length ? '<button type="button" data-start-change aria-expanded="false">Change</button>' : ''}</div>
        ${options.length ? `<div data-start-options hidden>${options.join('')}
            <div class="form-check"><input type="radio" name="sync_from" value="" id="s-other" data-start-custom>
            <label for="s-other">Another date</label>
            <input type="date" data-start-date disabled min="2025-12-20" max="2026-03-20"></div></div>` : ''}`;
    const handover = choice('Mar 13, where the last feed left off.');
    const fresh = choice('Dec 20: everything.', [
        option('default', 'Everything available', '', '2025-12-20', 'Dec 20: everything.', true),
        option('today', 'Only new', '2026-03-20', '2026-03-20', 'today: only new.'),
    ]);

    function mount(selected = '7') {
        document.body.innerHTML = `
            <form>
                <select name="account_id">
                    <option value="">Not linked</option>
                    <option value="7" ${selected === '7' ? 'selected' : ''}>Checking</option>
                    <option value="new" ${selected === 'new' ? 'selected' : ''}>New</option>
                </select>
                <div data-bank-start>
                    <div data-start-choice data-start-key="${selected || 'none'}">${selected === '7' ? handover : fresh}</div>
                    <template data-start-for="none"></template>
                    <template data-start-for="7">${handover}</template>
                    <template data-start-for="new">${fresh}</template>
                </div>
            </form>`;
        const form = document.querySelector('form');
        wireStart(form);

        return form;
    }
    const posted = (form) => new FormData(form).get('sync_from');
    const readout = (form) => form.querySelector('[data-start-readout]').textContent;
    const pick = (el) => {
        el.checked = true;
        el.dispatchEvent(new Event('change', { bubbles: true }));
    };

    test('where there is no choice it only says what happens, and posts nothing', () => {
        const form = mount();

        expect(readout(form)).toBe('Mar 13, where the last feed left off.');
        expect(form.querySelector('[data-start-change]')).toBeNull();
        expect(posted(form)).toBeNull();
    });

    test('changing the ledger swaps in that choice, and unlinking hides it', () => {
        const form = mount();
        const select = form.elements.account_id;

        select.value = 'new';
        select.dispatchEvent(new Event('change'));
        expect(readout(form)).toBe('Dec 20: everything.');
        expect(posted(form)).toBe('');

        select.value = '';
        select.dispatchEvent(new Event('change'));
        expect(form.querySelector('[data-bank-start]').hidden).toBe(true);
    });

    test('Change opens the options, and picking one posts its date and says so', () => {
        const form = mount('new');
        const toggle = form.querySelector('[data-start-change]');

        toggle.click();
        expect(form.querySelector('[data-start-options]').hidden).toBe(false);
        expect(toggle.getAttribute('aria-expanded')).toBe('true');

        pick(form.querySelector('#s-today'));
        expect(posted(form)).toBe('2026-03-20');
        expect(readout(form)).toBe('today: only new.');
    });

    test('another date opens at the option picked and posts what is typed', () => {
        const form = mount('new');
        const field = form.querySelector('[data-start-date]');

        pick(form.querySelector('[data-start-custom]'));
        expect(field.disabled).toBe(false);
        expect(field.value).toBe('');
        field.value = '2026-01-15';
        field.dispatchEvent(new Event('input', { bubbles: true }));
        expect(posted(form)).toBe('2026-01-15');
        expect(readout(form)).toBe('the date picked below.');

        pick(form.querySelector('#s-default'));
        expect(field.disabled).toBe(true);
        expect(posted(form)).toBe('');
    });

    test('each row of the one-save setup form is its own Import from, posting its own start', () => {
        const asked = (id) => `
            <div><span data-start-readout>Mar 3: where it leaves off.</span></div>
            <div data-start-options>
                <div class="form-check"><input type="radio" name="starts[${id}]" id="e-${id}" value="2025-12-20"
                       data-date="2025-12-20" data-readout="Dec 20: everything."><label for="e-${id}">Everything</label></div>
                <div class="form-check"><input type="radio" name="starts[${id}]" id="d-${id}" value=""
                       data-date="2026-03-03" data-readout="Mar 3: where it leaves off." checked><label for="d-${id}">Suggested</label></div>
            </div>`;
        const row = (id) => `
            <tr data-setup-row><td>
                <select name="links[${id}]" data-start-select>
                    <option value="">Not now</option>
                    <option value="7" selected>Checking</option>
                </select>
                <div data-bank-start>
                    <div data-start-choice data-start-key="7">${asked(id)}</div>
                    <template data-start-for="none"></template>
                    <template data-start-for="7">${asked(id)}</template>
                </div>
            </td></tr>`;
        document.body.innerHTML = `<form data-bank-setup><table><tbody>${row(1)}${row(2)}</tbody></table></form>`;
        initBankLink();
        const form = document.querySelector('form');
        const rows = form.querySelectorAll('[data-setup-row]');

        // Drawn open: the suggestion is picked and posts nothing.
        expect(new FormData(form).get('starts[1]')).toBe('');
        pick(form.querySelector('#e-1'));
        expect(new FormData(form).get('starts[1]')).toBe('2025-12-20');
        expect(rows[0].querySelector('[data-start-readout]').textContent).toBe('Dec 20: everything.');
        // The other row is untouched.
        expect(new FormData(form).get('starts[2]')).toBe('');
        expect(rows[1].querySelector('[data-start-readout]').textContent).toBe('Mar 3: where it leaves off.');

        // "Not now" on one row hides only that row's start.
        const select = rows[1].querySelector('select');
        select.value = '';
        select.dispatchEvent(new Event('change'));
        expect(rows[1].querySelector('[data-bank-start]').hidden).toBe(true);
        expect(rows[0].querySelector('[data-bank-start]').hidden).toBe(false);
    });

    test('a page restored with another ledger chosen gets that ledger\'s choice', () => {
        const form = mount();
        form.elements.account_id.value = 'new';

        window.dispatchEvent(new Event('pageshow'));

        expect(form.querySelector('[data-start-choice]').dataset.startKey).toBe('new');
        expect(readout(form)).toBe('Dec 20: everything.');
    });
});

// A linked feed's ledger picker behind its Change link. Markup mirrors
// accounts/partials/bank-connections.blade.php.
describe('changing the ledger', () => {
    function mount() {
        document.body.innerHTML = `
            <form class="bank-link-form">
                <div data-link-summary>Feeds Checking <button type="button" data-link-edit-open>Change</button></div>
                <div data-link-edit>
                    <select name="account_id">
                        <option value="">Not linked / Reset</option>
                        <option value="7" selected>Checking</option>
                        <option value="8">Savings</option>
                    </select>
                    <button type="button" data-link-edit-cancel>Cancel</button>
                </div>
            </form>`;
        const form = document.querySelector('form');
        wireEdit(form);

        return form;
    }

    test('Change opens the picker, and Cancel puts the saved ledger back', () => {
        const form = mount();
        const select = form.elements.account_id;
        const changes = vi.fn();
        select.addEventListener('change', changes);

        form.querySelector('[data-link-edit-open]').click();
        expect(form.classList.contains('is-editing')).toBe(true);

        select.value = '8';
        form.querySelector('[data-link-edit-cancel]').click();

        expect(form.classList.contains('is-editing')).toBe(false);
        expect(select.value).toBe('7');
        expect(changes).toHaveBeenCalledTimes(1);
    });

    test('a restored page with an unsaved pick stays open', () => {
        const form = mount();
        form.elements.account_id.value = '8';

        window.dispatchEvent(new Event('pageshow'));

        expect(form.classList.contains('is-editing')).toBe(true);
    });
});

// A held ledger is listed by name; the note under the picker names its feed.
describe('the already-fed note', () => {
    function mount() {
        document.body.innerHTML = `
            <form class="bank-link-form">
                <select name="account_id">
                    <option value="">Not linked / Reset</option>
                    <optgroup label="Available"><option value="7" selected>Checking</option></optgroup>
                    <optgroup label="Already fed">
                        <option value="8" data-fed-note="Visa feeds this ledger now. Saving takes it over.">Savings</option>
                    </optgroup>
                </select>
                <div data-fed-note-box hidden></div>
            </form>`;
        const form = document.querySelector('form');
        wireFedNote(form);

        return form;
    }

    test('picking a held ledger names its feed, and a free one clears it', () => {
        const form = mount();
        const select = form.elements.account_id;
        const box = form.querySelector('[data-fed-note-box]');
        expect(box.hidden).toBe(true);

        select.value = '8';
        select.dispatchEvent(new Event('change'));
        expect(box.hidden).toBe(false);
        expect(box.textContent).toBe('Visa feeds this ledger now. Saving takes it over.');

        select.value = '7';
        select.dispatchEvent(new Event('change'));
        expect(box.hidden).toBe(true);
        expect(box.textContent).toBe('');
    });
});

describe('opening the card for a #bankConnections link', () => {
    const show = vi.fn();

    beforeEach(() => {
        show.mockClear();
        vi.stubGlobal('bootstrap', { Collapse: { getOrCreateInstance: () => ({ show }) } });
        document.body.innerHTML = '<div id="bankConnectionsBody" class="collapse"></div>';
    });

    test('the anchor the needs-attention nudge links to opens a collapsed card', () => {
        window.location.hash = '#bankConnections';
        openOnHash();
        expect(show).toHaveBeenCalledOnce();
    });

    test('any other arrival leaves it as the server rendered it', () => {
        window.location.hash = '';
        openOnHash();
        expect(show).not.toHaveBeenCalled();
    });

    test('a card the server already opened is left alone', () => {
        window.location.hash = '#bankConnections';
        document.getElementById('bankConnectionsBody').classList.add('show');
        openOnHash();
        expect(show).not.toHaveBeenCalled();
    });
});
