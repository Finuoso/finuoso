import { afterEach, beforeAll, beforeEach, describe, expect, it, vi } from 'vitest';

vi.mock('./api', () => ({ apiFetch: vi.fn() }));

import { apiFetch } from './api';
import { initLedgerCellPopovers, resetLedgerCellCache } from './ledger-cell-popover';

// The note popover test's stand-in, plus update(), and a setContent() that does
// what Bootstrap's really does to a shown manual popover: re-shows it and then
// hides it (its show-complete callback calls _leave() with no active trigger).
// The module must never call it; the first build did, and the popover faded
// away half a second after opening in a real browser while this file passed.
class FakePopover {
    static instances = new Map();

    static getOrCreateInstance(el, options) {
        if (!this.instances.has(el)) this.instances.set(el, new FakePopover(el, options));
        return this.instances.get(el);
    }

    static getInstance(el) {
        return this.instances.get(el) ?? null;
    }

    constructor(el, options) {
        this.el = el;
        this.options = options;
        this.tip = null;
    }

    show() {
        this.tip = document.createElement('div');
        this.tip.className = 'popover';
        const body = document.createElement('div');
        body.className = 'popover-body';
        body.append(this.options.content());
        this.tip.append(body);
        document.body.append(this.tip);
        this.el.dispatchEvent(new Event('show.bs.popover', { bubbles: true }));
    }

    setContent() {
        this.hide();
    }

    update() {
        this.updates = (this.updates ?? 0) + 1;
    }

    hide() {
        this.tip?.remove();
        this.tip = null;
    }
}

const row = (overrides = {}) => ({
    id: 7, date: '2026-03-04', payee: 'Grocer', memo: null, account: 'Checking',
    amount: '50.00', split: false, url: '/accounts/1/ledger?highlight=7#txn-7', ...overrides,
});

beforeAll(() => initLedgerCellPopovers());

beforeEach(() => {
    FakePopover.instances.clear();
    window.bootstrap = { Popover: FakePopover };
    resetLedgerCellCache();
    apiFetch.mockReset();

    document.body.innerHTML = `
        <table><tbody><tr>
            <td><input class="currency-input" value="80.00" data-budget-hint="Budget/mo: 50.00 · +60%&#10;YTD: 230.00 of 150.00">
                <button id="a" data-ledger-popover data-url="/tracking/2026/1/3/transactions">l</button></td>
            <td><input class="currency-input" value="">
                <button id="b" data-ledger-popover data-url="/tracking/2026/1/4/transactions">l</button></td>
        </tr></tbody></table>
        <p id="elsewhere">text</p>`;
});

afterEach(() => {
    document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }));
});

const click = (id) => document.getElementById(id).dispatchEvent(new MouseEvent('click', { bubbles: true }));
const tips = () => document.querySelectorAll('.popover');
const settle = () => new Promise((resolve) => setTimeout(resolve, 0));

describe('the ledger popover', () => {
    it('lists the transactions under a header, and says when the tracked figure differs', async () => {
        apiFetch.mockResolvedValue({ total: '60.00', rows: [row(), row({ id: 8, payee: null, memo: 'Bulk', split: true, amount: '10.00' })], more: 0 });

        click('a');
        await settle();

        const tip = tips()[0];
        expect(apiFetch).toHaveBeenCalledWith('/tracking/2026/1/3/transactions');
        expect(tip.querySelector('.ledger-popover-header').textContent).toContain('Transactions: $60.00');
        expect(tip.querySelector('.ledger-popover-header').textContent).toContain('You tracked $80.00');
        const links = tip.querySelectorAll('a.ledger-popover-row');
        expect(links).toHaveLength(2);
        expect(links[0].getAttribute('href')).toBe('/accounts/1/ledger?highlight=7#txn-7');
        // A row with no payee falls back to its memo, and a split says so.
        expect(links[1].textContent).toContain('Bulk');
        expect(links[1].textContent).toContain('Checking · split');
        expect(document.getElementById('a').getAttribute('aria-expanded')).toBe('true');
    });

    it("heads the list with the cell's budget hint, line by line", async () => {
        apiFetch.mockResolvedValue({ total: '60.00', rows: [row()], more: 0 });

        click('a');
        await settle();

        const lines = [...tips()[0].querySelectorAll('.ledger-popover-budget > div')].map((el) => el.textContent);
        expect(lines).toEqual(['Budget/mo: 50.00 · +60%', 'YTD: 230.00 of 150.00']);
    });

    it("reads the budget hint at open, so an autosave's new figure shows", async () => {
        apiFetch.mockResolvedValue({ total: '60.00', rows: [row()], more: 0 });
        const input = document.querySelector('#a').closest('td').querySelector('.currency-input');

        click('a');
        await settle();
        click('a');
        input.dataset.budgetHint = 'Budget/mo: 50.00 · +80%\nYTD: 240.00 of 150.00';
        click('a');
        await settle();

        expect(tips()[0].querySelector('.ledger-popover-budget').textContent).toContain('+80%');
        expect(apiFetch).toHaveBeenCalledTimes(1);
    });

    it('has no budget block on a cell without a budget', async () => {
        apiFetch.mockResolvedValue({ total: '60.00', rows: [row()], more: 0 });

        click('b');
        await settle();

        expect(tips()[0].querySelector('.ledger-popover-budget')).toBeNull();
    });

    it('stays open when the list arrives, filled into the tip already on screen', async () => {
        let resolve;
        apiFetch.mockReturnValue(new Promise((r) => { resolve = r; }));

        click('a');
        const tip = tips()[0];
        expect(tip.textContent).toContain('Loading');

        resolve({ total: '50.00', rows: [row()], more: 0 });
        await settle();

        expect(tips()).toHaveLength(1);
        expect(tips()[0]).toBe(tip);
        expect(tip.textContent).not.toContain('Loading');
        expect(tip.querySelectorAll('a.ledger-popover-row')).toHaveLength(1);
        expect(FakePopover.getInstance(document.getElementById('a')).updates).toBe(1);
    });

    it('says nothing about the tracked figure when the cell is empty', async () => {
        apiFetch.mockResolvedValue({ total: '60.00', rows: [row()], more: 0 });

        click('b');
        await settle();

        expect(tips()[0].textContent).not.toContain('You tracked');
    });

    it('never parses a payee as markup', async () => {
        apiFetch.mockResolvedValue({ total: '1.00', rows: [row({ payee: '<img src=x onerror=alert(1)>' })], more: 0 });

        click('a');
        await settle();

        expect(tips()[0].querySelector('img')).toBeNull();
        expect(tips()[0].textContent).toContain('<img src=x onerror=alert(1)>');
    });

    it('counts what it did not list', async () => {
        apiFetch.mockResolvedValue({ total: '27.00', rows: [row()], more: 2 });

        click('a');
        await settle();

        expect(tips()[0].textContent).toContain('and 2 more');
    });

    it('keeps one open at a time, and a second click on the same button closes it', async () => {
        apiFetch.mockResolvedValue({ total: '1.00', rows: [row()], more: 0 });

        click('a');
        click('b');
        await settle();
        expect(tips()).toHaveLength(1);
        expect(document.getElementById('a').getAttribute('aria-expanded')).toBe('false');

        click('b');
        expect(tips()).toHaveLength(0);
    });

    it('closes on Escape and on a click elsewhere', async () => {
        apiFetch.mockResolvedValue({ total: '1.00', rows: [row()], more: 0 });

        click('a');
        await settle();
        document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }));
        expect(tips()).toHaveLength(0);

        click('a');
        await settle();
        click('elsewhere');
        expect(tips()).toHaveLength(0);
    });

    it('closes when another popover opens', async () => {
        apiFetch.mockResolvedValue({ total: '1.00', rows: [row()], more: 0 });

        click('a');
        await settle();

        const other = document.createElement('button');
        document.body.append(other);
        other.dispatchEvent(new Event('show.bs.popover', { bubbles: true }));

        expect(tips()).toHaveLength(0);
    });

    it('fetches a cell once per page, and retries one that failed', async () => {
        apiFetch.mockRejectedValueOnce(Object.assign(new Error('boom'), { status: 500 }));

        click('a');
        await settle();
        expect(tips()[0].textContent).toContain('Could not load the transactions');
        expect(tips()[0].textContent).not.toContain('boom');

        click('a');
        apiFetch.mockResolvedValue({ total: '1.00', rows: [row()], more: 0 });
        click('a');
        await settle();
        click('a');
        click('a');
        await settle();

        expect(apiFetch).toHaveBeenCalledTimes(2);
        expect(tips()[0].querySelectorAll('a.ledger-popover-row')).toHaveLength(1);
    });

    it('lets a 4xx speak for itself', async () => {
        apiFetch.mockRejectedValue(Object.assign(new Error('That is not part of the demo.'), { status: 404 }));

        click('a');
        await settle();

        expect(tips()[0].textContent).toBe('That is not part of the demo.');
    });

    it('does not fill a popover the reader already closed', async () => {
        let resolve;
        apiFetch.mockReturnValue(new Promise((r) => { resolve = r; }));

        click('a');
        click('a');
        resolve({ total: '1.00', rows: [row()], more: 0 });
        await settle();

        expect(tips()).toHaveLength(0);
    });
});
