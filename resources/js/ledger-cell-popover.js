// Ledger popovers — the transactions behind a tracking cell's ledger figure.
//
// A cell with ledger activity used to say so only in its `title`: "Tracked: X ·
// Transactions: Y", hover-only, so a phone never saw it, and a sum with nothing
// under it, so a reader whose tracked figure disagreed with the ledger had to go
// and find out why in another tab. The button opens a popover listing the
// transactions instead, each linking to its row in its account's ledger.
//
// The note popover's rules, for the note popover's reasons (see
// note-popover.js): a manual trigger, contained in <body>, built with
// textContent and never innerHTML, one open at a time, and dismissed by a click
// elsewhere, Escape, a modal opening or the page going away.
//
// Markup contract:
//
//   data-ledger-popover   opts the <button> in
//   data-url="…"          the GET that answers the list (tracking.cell.transactions)
//
// The list is fetched on first open and kept for the page's life: the ledger
// does not change under this page. The header is not cached — it reads the
// cell's tracked value at every open, since that is what the reader is editing.
//
// The header also carries the cell's budget hint, read from the input's
// data-budget-hint at open as well: an autosave rewrites it (applyVariance on
// the worksheet), since an edit moves the running year-to-date figure. A cell
// with this button carries no `title` for that reason; the popover says it
// where a phone can read it too, and a cell without one keeps the title.

import { apiFetch } from './api';
import { formatMoney } from './money-input';

/** The trigger whose popover is on screen, or null. */
let openTrigger = null;

/** url → the answered list, or the in-flight promise for it. */
const cache = new Map();

/**
 * trigger → the element its popover shows. Bootstrap appends an element
 * `content` as-is when `html` is on, so the list is filled into this node in
 * place once it arrives. Not setContent(): on a shown popover that re-runs
 * show(), whose completion callback then finds `_isHovered === false` and
 * calls `_leave()`, which hides a manual popover outright — it opened, showed
 * the list and faded away half a second later, in a real browser.
 */
const holders = new WeakMap();

/** Forget every cached list. For the tests; nothing on the page needs it. */
export function resetLedgerCellCache() {
    cache.clear();
}

function text(tag, className, value) {
    const el = document.createElement(tag);
    if (className) el.className = className;
    el.textContent = value;

    return el;
}

/** "2026-03-04" → "Mar 4", read as a calendar date with no timezone to shift it. */
function shortDate(iso) {
    const [y, m, d] = iso.split('-').map(Number);

    return new Date(Date.UTC(y, m - 1, d))
        .toLocaleDateString(undefined, { month: 'short', day: 'numeric', timeZone: 'UTC' });
}

/** The figure the reader tracked in this cell, or null if it is empty. */
function trackedFor(trigger) {
    const value = trigger.closest('td')?.querySelector('.currency-input')?.value.trim() ?? '';
    const amount = Number(value.replace(/[$,\s]/g, ''));

    return value === '' || ! Number.isFinite(amount) ? null : amount;
}

/** The cell's budget hint as its lines ("Budget/mo: …", "YTD: …"), or [] where it has none. */
function budgetLinesFor(trigger) {
    const hint = trigger.closest('td')?.querySelector('.currency-input')?.dataset.budgetHint ?? '';

    return hint.split('\n').map((line) => line.trim()).filter((line) => line !== '');
}

function buildHeader(trigger, total) {
    const header = document.createElement('div');
    header.className = 'ledger-popover-header';
    header.append(text('div', null, `Transactions: ${formatMoney(Number(total ?? 0))}`));

    const tracked = trackedFor(trigger);
    if (tracked !== null && Math.abs(tracked - Number(total ?? 0)) >= 0.005) {
        header.append(text('div', 'text-body-secondary', `You tracked ${formatMoney(tracked)}`));
    }

    const budget = budgetLinesFor(trigger);
    if (budget.length > 0) {
        const block = document.createElement('div');
        block.className = 'ledger-popover-budget text-body-secondary small';
        for (const line of budget) block.append(text('div', null, line));
        header.append(block);
    }

    return header;
}

export function buildList(trigger, data) {
    const wrap = document.createElement('div');
    wrap.append(buildHeader(trigger, data.total));

    if (data.rows.length === 0) {
        wrap.append(text('div', 'text-body-secondary', 'No categorized transactions this month.'));

        return wrap;
    }

    const list = document.createElement('ul');
    list.className = 'ledger-popover-list list-unstyled mb-0';

    for (const row of data.rows) {
        const item = document.createElement('li');

        const link = document.createElement('a');
        link.href = row.url;
        link.className = 'ledger-popover-row';
        link.append(text('span', 'ledger-popover-date', shortDate(row.date)));

        const what = document.createElement('span');
        what.className = 'ledger-popover-what';
        what.append(text('span', null, row.payee || row.memo || 'No payee'));
        what.append(text('small', 'text-body-secondary', row.split ? `${row.account} · split` : row.account));
        link.append(what);

        link.append(text('span', 'ledger-popover-amount', formatMoney(Number(row.amount))));
        item.append(link);
        list.append(item);
    }
    wrap.append(list);

    if (data.more > 0) {
        wrap.append(text('div', 'text-body-secondary small mt-1',
            `and ${data.more} more — open a row to see the rest in its ledger`));
    }

    return wrap;
}

function load(url) {
    if (! cache.has(url)) {
        // A failure is not cached, so the next open tries again.
        cache.set(url, apiFetch(url).catch((error) => {
            cache.delete(url);
            throw error;
        }));
    }

    return cache.get(url);
}

function popoverFor(trigger) {
    return window.bootstrap.Popover.getOrCreateInstance(trigger, {
        container: 'body',
        html: true,
        sanitize: false,
        trigger: 'manual',
        placement: 'top',
        fallbackPlacements: ['top', 'bottom', 'right', 'left'],
        customClass: 'ledger-popover',
        content: () => holders.get(trigger),
    });
}

function fill(trigger, content) {
    // The reader may have closed it, or opened another, while the list loaded.
    if (openTrigger !== trigger) return;

    holders.get(trigger)?.replaceChildren(content);
    // The tip changed size; let Popper re-place it.
    window.bootstrap.Popover.getInstance(trigger)?.update();
}

async function open(trigger) {
    close();

    const holder = document.createElement('div');
    holder.append(text('div', 'text-body-secondary', 'Loading…'));
    holders.set(trigger, holder);

    const popover = popoverFor(trigger);
    trigger.setAttribute('aria-expanded', 'true');
    openTrigger = trigger;
    popover.show();

    try {
        fill(trigger, buildList(trigger, await load(trigger.dataset.url)));
    } catch (error) {
        // ApiError keeps a 4xx's own message (the demo's "not part of the
        // demo" included) and never a 5xx's.
        fill(trigger, text('div', 'text-danger', error?.status && error.status < 500
            ? error.message
            : 'Could not load the transactions. Try again in a moment.'));
    }
}

function close({ restoreFocus = true } = {}) {
    if (! openTrigger) return;

    const trigger = openTrigger;
    openTrigger = null;
    trigger.setAttribute('aria-expanded', 'false');
    window.bootstrap.Popover.getInstance(trigger)?.hide();

    if (restoreFocus && document.activeElement === document.body) trigger.focus({ preventScroll: true });
}

/** Wire every ledger button on the page; delegated, so called once from app.js. */
export function initLedgerCellPopovers() {
    document.addEventListener('click', (e) => {
        const trigger = e.target.closest('[data-ledger-popover]');

        if (trigger) {
            e.preventDefault();
            if (trigger === openTrigger) close();
            else open(trigger);

            return;
        }

        // A row link inside the popover navigates on its own.
        if (openTrigger && ! e.target.closest('.popover')) close({ restoreFocus: false });
    });

    document.addEventListener('keydown', (e) => {
        if (e.key === 'Escape') close();
    });

    // One popover on screen across both kinds. The note popover claims its
    // click in the capture phase and stops it there, so the click-elsewhere
    // branch above never sees it; its show event still reaches the document.
    document.addEventListener('show.bs.popover', (e) => {
        if (openTrigger && e.target !== openTrigger) close({ restoreFocus: false });
    });

    document.addEventListener('show.bs.modal', () => close({ restoreFocus: false }));
    window.addEventListener('pagehide', () => close({ restoreFocus: false }));
}
