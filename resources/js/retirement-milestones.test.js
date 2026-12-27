import { describe, it, expect, beforeEach } from 'vitest';
import { fillMilestoneFields } from './retirement-milestones';

// The fill function is the one place in JS that knows each milestone kind's
// schema, and it is what an edit depends on: a mismatch between a param name
// here and the name the handler validates leaves a field silently blank when a
// milestone is reopened, and the save then writes an empty value over a good
// one. Nothing on the PHP side can see that — the suite renders Blade but never
// runs a line of the JS Blade loads.

function form() {
    const el = document.createElement('form');
    el.innerHTML = `
        <select id="asFrom"><option value="1">A</option><option value="2">B</option></select>
        <input id="asPercent">
        <select id="asTo" data-milestone-destination>
            <option value="1">A</option><option value="2">B</option><option value="">New…</option>
        </select>
        <div data-milestone-new-account class="d-none">
            <input id="asToName"><input id="asToReturn">
        </div>

        <select id="rcAccount"><option value="">Everything</option><option value="1">A</option></select>
        <input id="rcReturn">

        <input id="ooAmount">
        <select id="ooAccount"><option value="">Split</option><option value="1">A</option></select>
        <input type="checkbox" id="ooInflate">

        <input id="isAmount">
        <select id="isRises" data-milestone-rises>
            <option value="inflation">Prices</option><option value="rate">Rate</option><option value="none">Never</option>
        </select>
        <div data-milestone-rate class="d-none"><input id="isGrowth"></div>
        <select id="isEndAnchor" data-milestone-end>
            <option value="">Never</option><option value="age">Age</option>
        </select>
        <div data-milestone-end-offset class="d-none"><input id="isEndOffset"></div>

        <select id="scMode" data-milestone-spend-mode>
            <option value="share">Share</option><option value="amount">Amount</option>
        </select>
        <div data-milestone-spend="share"><input id="scShare"></div>
        <div data-milestone-spend="amount" class="d-none"><input id="scAmount"></div>

        <input id="ccPercent">
    `;
    return el;
}

describe('fillMilestoneFields', () => {
    let el;

    beforeEach(() => {
        el = form();
    });

    it('puts an allocation shift back into an existing destination', () => {
        fillMilestoneFields(el, 'allocation_shift', {
            from_account_id: 1,
            to_account_id: 2,
            percent: 40,
        });

        expect(el.querySelector('#asFrom').value).toBe('1');
        expect(el.querySelector('#asTo').value).toBe('2');
        expect(el.querySelector('#asPercent').value).toBe('40');

        // The new-account fields stay hidden *and disabled*, so they post
        // nothing — a hidden-but-enabled field is the trap the modal's own
        // comment records.
        expect(el.querySelector('[data-milestone-new-account]').classList.contains('d-none')).toBe(true);
        expect(el.querySelector('#asToName').disabled).toBe(true);
    });

    it('recognizes a shift into a new account by its missing destination id', () => {
        fillMilestoneFields(el, 'allocation_shift', {
            from_account_id: 1,
            to_name: 'Short bonds',
            to_return_pct: 2.5,
            percent: 30,
        });

        expect(el.querySelector('#asTo').value).toBe('');
        expect(el.querySelector('[data-milestone-new-account]').classList.contains('d-none')).toBe(false);
        expect(el.querySelector('#asToName').disabled).toBe(false);
        expect(el.querySelector('#asToName').value).toBe('Short bonds');
        expect(el.querySelector('#asToReturn').value).toBe('2.5');
    });

    it('reads a null account on a rate change as "everything"', () => {
        fillMilestoneFields(el, 'return_change', { account_id: null, return_pct: 3.5 });

        expect(el.querySelector('#rcAccount').value).toBe('');
        expect(el.querySelector('#rcReturn').value).toBe('3.5');
    });

    it('restores a one-off, including a negative amount and the inflate flag', () => {
        fillMilestoneFields(el, 'one_off', { amount: -45000, account_id: 1, inflate: 1 });

        expect(el.querySelector('#ooAmount').value).toBe('-45000');
        expect(el.querySelector('#ooAccount').value).toBe('1');
        expect(el.querySelector('#ooInflate').checked).toBe(true);
    });

    it('leaves the inflate flag off when it was never set', () => {
        fillMilestoneFields(el, 'one_off', { amount: 1000 });

        expect(el.querySelector('#ooInflate').checked).toBe(false);
    });

    it('reveals the end date only for a stream that has one', () => {
        fillMilestoneFields(el, 'income_stream', { monthly_amount: 2800, growth_pct: 2.5 });
        expect(el.querySelector('[data-milestone-end-offset]').classList.contains('d-none')).toBe(true);
        expect(el.querySelector('#isEndOffset').disabled).toBe(true);

        fillMilestoneFields(el, 'income_stream', {
            monthly_amount: 1500, end_anchor: 'age', end_offset: 72,
        });
        expect(el.querySelector('[data-milestone-end-offset]').classList.contains('d-none')).toBe(false);
        expect(el.querySelector('#isEndOffset').value).toBe('72');
    });

    it('says how an income rises, reading an older one by its rate', () => {
        const rises = () => [el.querySelector('#isRises').value, el.querySelector('#isGrowth').value, el.querySelector('#isGrowth').disabled];

        fillMilestoneFields(el, 'income_stream', { monthly_amount: 2850, rises: 'inflation' });
        expect(rises()).toEqual(['inflation', '', true]);
        fillMilestoneFields(el, 'income_stream', { monthly_amount: 2850, rises: 'rate', growth_pct: 1.5 });
        expect(rises()).toEqual(['rate', '1.5', false]);

        // From before it was asked: a rate is a rate, and a blank never rose.
        fillMilestoneFields(el, 'income_stream', { monthly_amount: 2850, growth_pct: 2 });
        expect(rises()).toEqual(['rate', '2', false]);
        fillMilestoneFields(el, 'income_stream', { monthly_amount: 2850, growth_pct: null });
        expect(rises()).toEqual(['none', '', true]);
    });

    it('enables only the half of a spend change its mode names', () => {
        fillMilestoneFields(el, 'spend_change', { mode: 'amount', amount_monthly: -500 });

        expect(el.querySelector('#scAmount').disabled).toBe(false);
        expect(el.querySelector('#scAmount').value).toBe('-500');
        expect(el.querySelector('#scShare').disabled).toBe(true);

        fillMilestoneFields(el, 'spend_change', { mode: 'share', share_pct: 85 });

        expect(el.querySelector('#scShare').disabled).toBe(false);
        expect(el.querySelector('#scShare').value).toBe('85');
        expect(el.querySelector('#scAmount').disabled).toBe(true);
    });

    // A stop is a stored 0, and 0 is the value most likely to be lost to a
    // falsy check on the way back into the form.
    it('puts a contribution change back, including a stop', () => {
        fillMilestoneFields(el, 'contribution_change', { percent: 150 });
        expect(el.querySelector('#ccPercent').value).toBe('150');

        fillMilestoneFields(el, 'contribution_change', { percent: 0 });
        expect(el.querySelector('#ccPercent').value).toBe('0');
    });
});
