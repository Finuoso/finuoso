import { apiFetch } from './api.js';

/**
 * The confirm for changing what a bank account feeds.
 *
 * A link form submits as usual unless the server says the change touches a feed
 * that is already linked (or takes a ledger from another live feed). Then the
 * submit is held, the server's own account of the impact is shown, and the
 * owner's answer — whether to move the rows already written — rides back on
 * the same form. See the feed-change rule in docs/bank-sync-rules.md.
 *
 * Two things are deliberate. **The impact is fetched, never worked out here**:
 * the counts a reader confirms must be the rows the save moves, and only the
 * server knows which rows the duplicate tiers would leave behind. And **nothing
 * is trusted client-side**: a failed preview just submits the form, because the
 * server refuses an unconfirmed change on its own account.
 */

const money = (value) => Number(value).toLocaleString(undefined, { style: 'currency', currency: 'USD' });
const count = (n, one, many) => `${n} ${n === 1 ? one : many}`;
const day = (iso) => new Date(`${iso}T00:00:00`).toLocaleDateString(undefined, { month: 'short', day: 'numeric', year: 'numeric' });

/**
 * The words for one impact: a title, the lines saying what changes, the
 * optional answer, and — for "Not linked / Reset" — the reset button and its
 * duplicate warning. `confirm` is null when resetting is the only thing to
 * confirm. Pure, so the copy is tested without a DOM.
 */
export function describeImpact(impact, remoteName = 'This account') {
    const from = impact.from_ledger;
    const to = impact.creating ? 'a new ledger' : impact.to_ledger;
    const lines = [];
    const move = { show: false, checked: false, label: '' };
    const reset = { show: false, label: '' };
    let warning = '';

    if (impact.resettable > 0) {
        const n = impact.resettable;
        reset.show = true;
        lines.push(`${n} ${n === 1 ? 'transaction it wrote has' : 'transactions it wrote have'} since been deleted from the ledger. Reset brings ${n === 1 ? 'it' : 'them'} back: the next time ${remoteName} is linked, ${n === 1 ? 'it is' : 'they are'} written again from its import date.`);
        warning = 'Reset only if they were deleted by mistake or you want them back. If you entered them again yourself or imported them from a file, they may appear twice: Finuoso holds back ones it recognizes as already in the ledger, but one with a different date or payee can slip through.';
    }

    if (impact.unlinking) {
        lines.unshift(
            `${remoteName} will stop feeding ${from}.`,
            impact.written > 0
                ? `The ${count(impact.written, 'transaction', 'transactions')} it already wrote stay in ${from}. New ones from the bank wait in staging until you link it again.`
                : 'New transactions from the bank wait in staging until you link it again.',
        );
        reset.label = 'Unlink and reset';

        return { title: `Stop feeding ${from}?`, lines, move, reset, warning, confirm: 'Unlink' };
    }

    if (reset.show) {
        reset.label = 'Reset';

        return { title: `Reset ${remoteName}?`, lines, move, reset, warning, confirm: null };
    }

    if (impact.take_over_from) {
        lines.push(`${impact.to_ledger} is fed by ${impact.take_over_from} today. That feed stops feeding it.`);
    }

    if (impact.changes_ledger && from) {
        lines.push(impact.currently_linked === false
            ? `${remoteName} is not linked now, but it last fed ${from}. It will feed ${to}.`
            : `${remoteName} will feed ${to} instead of ${from}.`);
        if (impact.written > 0) {
            if (impact.movable > 0) {
                move.show = true;
                move.checked = true;
                move.label = `Move ${count(impact.movable, 'transaction', 'transactions')} (net ${money(impact.movable_sum)}) from ${from} to ${to}`;
                const net = Number(impact.movable_sum);
                const shift = net === 0 ? `${from}'s balance does not change` : `${from}'s balance ${net > 0 ? 'drops' : 'rises'} by ${money(Math.abs(net))}`;
                lines.push(`It has written ${count(impact.written, 'transaction', 'transactions')} into ${from}. Unless you move them, they stay there and ${to} starts without them; if you do, ${shift}.`);
            } else {
                lines.push(`It has written ${count(impact.written, 'transaction', 'transactions')} into ${from}, and they stay there.`);
            }
            if (impact.transfers_left > 0) {
                lines.push(`${count(impact.transfers_left, 'transfer leg', 'transfer legs')} stay in ${from} either way: a transfer belongs to two accounts.`);
            }
            if (impact.duplicates_left > 0) {
                lines.push(`${count(impact.duplicates_left, 'transaction', 'transactions')} already in ${to}, or that look like ones that are, stay in ${from} so nothing is counted twice.`);
            }
        }
        if (impact.creating) {
            lines.push("The new ledger opens at the bank's balance, so the two agree.");
        }
    }

    if (impact.staged_to_write > 0) {
        lines.push(`${count(impact.staged_to_write, 'transaction', 'transactions')} already received from the bank will be written to ${to ?? 'the ledger'} now.`);
    }

    if (impact.date_changed && impact.new_from) {
        const earlier = impact.current_from && impact.new_from < impact.current_from;
        lines.push(earlier
            ? `Transactions posted from ${day(impact.new_from)} on will be written, not just from ${day(impact.current_from)}.`
            : `Only transactions posted on or after ${day(impact.new_from)} will be written from now on. Rows already written stay where they are.`);
    }

    return { title: 'Change this feed?', lines, move, reset, warning, confirm: 'Confirm change' };
}

export function initBankLink(root = document) {
    root.querySelectorAll('[data-bank-setup] [data-setup-row]').forEach((row) => {
        wireStart(row, row.querySelector('[data-start-select]'));
    });
    const modal = root.querySelector('#bankLinkConfirmModal');
    if (!modal) return;
    openOnHash(root);
    root.querySelectorAll('.bank-link-form[data-preview-url]').forEach((form) => {
        wireStart(form);
        wireEdit(form);
        wireFedNote(form);
        wire(form, modal);
    });
}

/**
 * The Bank connections card ships collapsed unless the server found something
 * waiting. A link to #bankConnections (the needs-attention nudge's) is a
 * reader arriving to look at it, so it opens; Bootstrap moves the toggle's
 * `collapsed` class and aria-expanded itself.
 */
export function openOnHash(root = document) {
    if (window.location.hash !== '#bankConnections') return;
    const body = root.querySelector('#bankConnectionsBody');
    if (body && !body.classList.contains('show')) {
        window.bootstrap.Collapse.getOrCreateInstance(body, { toggle: false }).show();
    }
}

/**
 * A linked feed's picker waits behind its Change link: re-pointing a feed is
 * rare. Cancel puts the saved ledger back, which also restores its Import
 * from (wireStart() answers the change event).
 */
export function wireEdit(form) {
    const select = form.elements.account_id;
    const open = form.querySelector('[data-link-edit-open]');
    if (!select || !open) return;
    const saved = [...select.options].find((option) => option.defaultSelected)?.value ?? '';

    open.addEventListener('click', () => {
        form.classList.add('is-editing');
        select.focus();
    });
    form.querySelector('[data-link-edit-cancel]')?.addEventListener('click', () => {
        if (select.value !== saved) {
            select.value = saved;
            select.dispatchEvent(new Event('change'));
        }
        form.classList.remove('is-editing');
        open.focus();
    });
    // A restored page can bring back a ledger picked but not saved; it stays
    // in view rather than hidden behind a summary that no longer matches.
    window.addEventListener('pageshow', () => {
        if (select.value !== saved) form.classList.add('is-editing');
    });
}

/**
 * A ledger another feed holds is listed by name alone, under "Already fed"
 * (a native select is as wide as its longest option, and the holder's name
 * made that one option the table's width). The holder is named here instead,
 * from the option's data-fed-note, for whichever ledger is picked.
 */
export function wireFedNote(form) {
    const select = form.elements.account_id;
    const box = form.querySelector('[data-fed-note-box]');
    if (!select || !box) return;
    const paint = () => {
        const note = select.selectedOptions[0]?.dataset.fedNote ?? '';
        box.textContent = note;
        box.hidden = note === '';
    };
    select.addEventListener('change', paint);
    window.addEventListener('pageshow', paint);
    paint();
}

/**
 * "Import from" under a feed's ledger choice. What it says and offers is the
 * server's (one `<template>` per choice), so a ledger change swaps that in
 * rather than working a default out here. The sentence follows the option
 * picked; "Another date" posts what is typed, within the bounds the server
 * rendered onto the field.
 *
 * $scope is a feed's own form, or one row of the several-accounts setup form,
 * which carries a start per bank account — so the ledger picker is passed in
 * and the radios are found by type, never by their (per-row) name.
 */
export function wireStart(scope, select = scope.elements?.account_id) {
    const box = scope.querySelector('[data-bank-start]');
    if (!box || !select) return;
    const choice = box.querySelector('[data-start-choice]');
    const keyOf = () => (select.value === '' ? 'none' : select.value);
    const find = (selector) => choice.querySelector(selector);

    const swap = () => {
        const key = keyOf();
        const template = [...box.querySelectorAll('template[data-start-for]')].find((t) => t.dataset.startFor === key);
        choice.replaceChildren(template ? template.content.cloneNode(true) : '');
        choice.dataset.startKey = key;
        box.hidden = key === 'none';
        paint();
    };

    const paint = () => {
        const custom = find('[data-start-custom]');
        const field = find('[data-start-date]');
        const checked = find('input[type="radio"]:checked');
        if (custom && field) {
            field.disabled = !custom.checked;
            custom.value = custom.checked ? field.value : '';
        }
        const readout = find('[data-start-readout]');
        if (readout && checked) {
            readout.textContent = checked === custom ? 'the date picked below.' : checked.dataset.readout;
        }
    };

    select.addEventListener('change', swap);
    choice.addEventListener('click', (event) => {
        const toggle = event.target.closest('[data-start-change]');
        if (!toggle) return;
        const options = find('[data-start-options]');
        options.hidden = !options.hidden;
        toggle.setAttribute('aria-expanded', String(!options.hidden));
    });
    choice.addEventListener('change', (event) => {
        // The date field opens at the option that was picked, so "a little
        // earlier than that" is a nudge rather than a fresh pick.
        const field = find('[data-start-date]');
        if (event.target.matches('[data-start-custom]') && field && field.value === '') {
            field.value = choice.dataset.lastDate ?? '';
        } else if (event.target.matches('input[type="radio"]')) {
            choice.dataset.lastDate = event.target.dataset.date ?? '';
        }
        paint();
    });
    choice.addEventListener('input', paint);

    // A restored page (back button, bfcache) can bring the ledger choice back
    // without the sentence and options that go with it.
    const sync = () => (choice.dataset.startKey === keyOf() ? paint() : swap());
    window.addEventListener('pageshow', sync);
    sync();
}

function wire(form, modal) {
    // A page restored from the back-forward cache keeps the answers of the
    // save that left it, and would post them again without asking.
    window.addEventListener('pageshow', (event) => {
        if (event.persisted) reset(form);
    });

    form.addEventListener('submit', async (event) => {
        if (form.dataset.sending === '1') return;
        event.preventDefault();

        let impact = null;
        try {
            impact = await apiFetch(`${form.dataset.previewUrl}?${query(form)}`);
        } catch {
            // The server refuses an unconfirmed change itself.
        }

        if (impact === null || !impact.needs_confirm) {
            send(form);

            return;
        }
        open(form, modal, impact);
    });
}

function query(form) {
    // Through FormData: sync_from is a group of radios, and an unchecked one's
    // value is not what the form would post.
    const data = new FormData(form);
    const params = new URLSearchParams();
    ['account_id', 'sync_from'].forEach((name) => {
        const value = data.get(name);
        if (value) params.set(name, value);
    });

    return params.toString();
}

function reset(form) {
    delete form.dataset.sending;
    ['confirmed', 'move', 'reset'].forEach((name) => {
        const input = form.elements[name];
        if (input) {
            input.value = '';
            input.disabled = true;
        }
    });
}

function send(form) {
    form.dataset.sending = '1';
    form.submit();
}

function open(form, modal, impact) {
    const text = describeImpact(impact, form.dataset.remoteName || 'This account');
    modal.querySelector('[data-link-title]').textContent = text.title;

    const list = modal.querySelector('[data-link-lines]');
    list.replaceChildren(...text.lines.map((line) => {
        const li = document.createElement('li');
        li.textContent = line;

        return li;
    }));

    answer(modal, 'move', text.move);
    const warning = modal.querySelector('[data-link-warning]');
    warning.textContent = text.warning;
    warning.classList.toggle('d-none', text.warning === '');

    // Re-armed on every open: a button that kept an earlier form's handler
    // would submit the wrong feed. Either button sends once, and disables the
    // other: a second click would post the change again.
    const confirm = rearm(modal, '[data-link-confirm]', text.confirm);
    const reset = rearm(modal, '[data-link-reset]', text.reset.show ? text.reset.label : null);
    const go = (resetting) => {
        confirm.disabled = true;
        reset.disabled = true;
        set(form, 'confirmed', '1');
        set(form, 'move', modal.querySelector('[data-link-move]').checked && text.move.show ? '1' : '0');
        set(form, 'reset', resetting ? '1' : '0');
        window.bootstrap.Modal.getOrCreateInstance(modal).hide();
        send(form);
    };
    confirm.addEventListener('click', () => go(false));
    reset.addEventListener('click', () => go(true));

    window.bootstrap.Modal.getOrCreateInstance(modal).show();
}

/** A fresh copy of the button, labeled, or hidden when it has no label. */
function rearm(modal, selector, label) {
    const old = modal.querySelector(selector);
    const fresh = old.cloneNode(true);
    old.replaceWith(fresh);
    fresh.disabled = false;
    fresh.classList.toggle('d-none', label === null);
    if (label !== null) fresh.textContent = label;

    return fresh;
}

function answer(modal, name, spec) {
    const field = modal.querySelector(`[data-link-${name}-field]`);
    const box = modal.querySelector(`[data-link-${name}]`);
    field.classList.toggle('d-none', !spec.show);
    box.checked = spec.checked;
    modal.querySelector(`[data-link-${name}-label]`).textContent = spec.label;
}

function set(form, name, value) {
    const input = form.elements[name];
    input.disabled = false;
    input.value = value;
}
