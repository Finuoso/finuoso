// The guided retirement-spend estimate.
//
// Fills #spendModal from GET /retirement/spend/estimate, keeps the totals in
// step as the planned figures and the inflation rate change, and — on "Use this
// figure" — **stages** the answer rather than saving it.
//
// Staging is the whole point. This form used to post its own PUT and redirect,
// and the redirect reset the contribution slider, so a reader who had spent a
// minute placing that handle lost it to a modal that never mentioned it. Now
// the figure goes onto the spend handle and the rows go into the model form's
// hidden container, and one "Save these settings" writes the pair. The rows
// keep the names they always had, so the endpoint validates them with the
// rules the deleted one used.
//
// Why the rows are fetched rather than server-rendered with the page: the
// worksheet is a dozen rows of arithmetic that most visits never open, and it
// is the only thing on the Overview that reads tracked spend. Rendering it into
// every page load would make every visit pay for a query almost none of them
// use.
//
// Every row is one number — what to plan for, in today's dollars. There is no
// per-row treatment: inflation is the single rate in #spendGrowthPct, applied
// to every row alike to preview "Then". That mirrors
// RetirementProjector's own growth of this figure from now to retirement
// (`pow(1 + growth, monthsToRetirement / 12)`), so the two cannot disagree
// unless the rate is changed and saved. It is a live preview only — the server
// recomputes the stored total from the rows it receives and never takes a
// total from this page, so a disagreement shows up as a total that changes on
// save rather than as a wrong figure in the database.

import { apiFetch } from './api';

const money = new Intl.NumberFormat('en-US', {
    style: 'currency', currency: 'USD', maximumFractionDigits: 0,
});

const SOURCE_LEAD = {
    tracked: (year) => `Built from what you actually spent in ${year}. Edit any figure to what you expect to spend in retirement.`,
    budget: (year) => `You have no tracked spending yet, so this is your ${year} budget. Edit any figure to what you expect to spend in retirement.`,
    manual: () => 'There are no figures to go on yet, so fill these in for what you expect to spend.',
};

export function initRetirementSpend() {
    const modal = document.getElementById('spendModal');
    if (!modal) return;

    const body = document.getElementById('spendRows');
    const lead = document.getElementById('spendModalLead');
    const form = document.getElementById('spendForm');
    const submit = document.getElementById('spendSubmit');
    const growthPct = document.getElementById('spendGrowthPct');
    let loaded = false;

    // monthsToRetirement travels alongside growthPct's own value rather than
    // through a data attribute, since nothing else on the page needs it.
    const state = { monthsToRetirement: 0 };

    modal.addEventListener('show.bs.modal', async () => {
        // Once per page: reopening after a cancel must find the answers the
        // user was part-way through, not the seeds again.
        if (loaded) return;

        try {
            const seed = await apiFetch('/retirement/spend/estimate');
            render(seed, body, lead, submit, growthPct, state);
            loaded = true;
        } catch (err) {
            lead.textContent = err.message || 'Could not load your spending.';
        }
    });

    body.addEventListener('input', () => retotal(body, growthPct, state));
    growthPct.addEventListener('input', () => retotal(body, growthPct, state));

    // Cents make no sense on a planning figure this rough, and the auto-filled
    // values already arrive rounded to match the Today column — this is only
    // for what the reader types in. `focusout` rather than `blur`: `blur`
    // does not bubble, and the listener is delegated from the body since rows
    // are (re)built after the fetch.
    body.addEventListener('focusout', (event) => {
        const input = event.target.closest('[data-spend-planned]');
        if (!input) return;

        const rounded = Math.round(Number(input.value) || 0);
        if (String(rounded) !== input.value) {
            input.value = rounded;
            retotal(body, growthPct, state);
        }
    });

    // Nothing is posted, but this stays a submit handler rather than a click
    // one: a submit event only fires once the browser's own constraint
    // validation has passed, so the min/max/step on every row are still doing
    // their job with no rule reimplemented here — the modal-form rule's
    // reasoning, which does not depend on the form actually going anywhere.
    form.addEventListener('submit', (event) => {
        event.preventDefault();

        const total = stage(body, growthPct);
        if (total === null) return;

        document.dispatchEvent(new CustomEvent('retirement:set-spend', { detail: { value: total } }));
        window.bootstrap.Modal.getOrCreateInstance(modal).hide();
    });

    // Reset threw the staged rows away, so the next open has to ask the server
    // again. Without this the `loaded` guard would reopen the worksheet on the
    // very answers the reader just discarded.
    document.addEventListener('retirement:reset', () => { loaded = false; });
}

/**
 * Copy the worksheet onto the model form and answer with the figure that
 * belongs on the slider.
 *
 * That figure is the *planned* column's sum, in today's dollars — the same
 * quantity RetirementSpendDerivation::total() recomputes from these rows on the
 * way in, so the handle and the eventual write agree by construction. Neither
 * total in the footer's outer cells is it: one is what the groups cost now, the
 * other is the plan grown to the retirement year.
 */
function stage(body, growthPct) {
    const target = document.querySelector('[data-model-estimate]');
    if (!target) return null;

    const rows = [...body.querySelectorAll('[data-spend-row]')];
    if (rows.length === 0) return null;

    target.replaceChildren();
    let total = 0;

    rows.forEach((row, i) => {
        const group = row.querySelector('input[type="hidden"]')?.value ?? '';
        // Rounded per row and then summed, which is the order the server uses
        // (stagedEstimate() rounds each row, total() sums them) — to the
        // nearest dollar, since this field never carries cents.
        const planned = Math.round(Number(row.querySelector('[data-spend-planned]')?.value) || 0);

        total += planned;
        target.append(
            hidden(`rows[${i}][group]`, group),
            hidden(`rows[${i}][planned]`, String(planned)),
        );
    });

    target.append(
        hidden('source', document.getElementById('spendSource').value),
        hidden('source_year', document.getElementById('spendSourceYear').value),
        hidden('spend_growth_pct', growthPct.value),
    );

    return total;
}

function render(seed, body, lead, submit, growthPct, state) {
    lead.textContent = (SOURCE_LEAD[seed.source] ?? SOURCE_LEAD.manual)(seed.source_year);

    document.getElementById('spendSource').value = seed.source;
    document.getElementById('spendSourceYear').value = seed.source_year ?? '';
    growthPct.value = seed.spend_growth_pct;
    state.monthsToRetirement = seed.months_to_retirement ?? 0;

    body.replaceChildren();

    if (!seed.rows.length) {
        lead.textContent = 'There are no spending categories to work from yet. '
            + 'Add some categories to your budget, then come back.';
        return;
    }

    seed.rows.forEach((row, i) => body.appendChild(rowEl(row, i)));

    if (seed.other_groups && seed.other_groups.length) {
        body.appendChild(addGroupsRow(seed.other_groups, seed.rows.length, body, growthPct, state));
    }

    submit.disabled = false;
    retotal(body, growthPct, state);
}

/**
 * A closing row offering the groups groupSpend() left out because they carried
 * no money in the winning source — present on request, not by default, the
 * same restraint RetirementSpendEstimator::seed() documents for them.
 */
function addGroupsRow(otherGroups, startIndex, body, growthPct, state) {
    const tr = document.createElement('tr');
    tr.dataset.spendAddRow = '';

    const td = document.createElement('td');
    td.colSpan = 5;

    const link = document.createElement('button');
    link.type = 'button';
    link.className = 'btn btn-link btn-sm p-0';
    link.textContent = otherGroups.length === 1
        ? '+ Add other spending group'
        : '+ Add other spending groups';

    link.addEventListener('click', () => {
        let i = startIndex;
        for (const group of otherGroups) {
            const row = {
                group, today: 0, planned: 0, reason: null,
            };
            tr.before(rowEl(row, i));
            i += 1;
        }
        tr.remove();
        retotal(body, growthPct, state);
    });

    td.appendChild(link);
    tr.appendChild(td);
    return tr;
}

function rowEl(row, i) {
    const tr = document.createElement('tr');
    tr.dataset.spendRow = '';

    // --- name, plus the reason a pre-fill was chosen ---
    const name = document.createElement('td');
    name.append(document.createTextNode(row.group));
    name.appendChild(hidden(`rows[${i}][group]`, row.group));

    if (row.reason) {
        const help = document.createElement('button');
        help.type = 'button';
        help.className = 'spend-reason-badge';
        help.textContent = '?';
        // No `title` — Bootstrap moves one into the popover header, saying the
        // reason twice (the same trap note-popover.js strips for).
        help.setAttribute('aria-label', `Why: ${row.reason}`);
        name.appendChild(help);

        new window.bootstrap.Popover(help, {
            trigger: 'hover focus',
            placement: 'top',
            // The modal is .modal-dialog-scrollable, which would clip a
            // popover contained within it.
            container: 'body',
            content: row.reason,
        });
    }

    // --- what it costs today: a plain figure, never edited here ---
    const today = document.createElement('td');
    today.className = 'text-end text-body-secondary';
    today.textContent = money.format(row.today);
    today.dataset.spendToday = row.today;

    // --- what to plan for, in today's dollars ---
    // Rounded to the nearest dollar, matching the Today column — this figure
    // is a planning estimate, not a tracked amount, so cents are noise.
    const planned = document.createElement('td');
    const input = document.createElement('input');
    input.type = 'number';
    input.className = 'form-control form-control-sm text-end';
    input.name = `rows[${i}][planned]`;
    input.value = Math.round(row.planned);
    input.min = '0';
    input.step = '1';
    input.setAttribute('aria-label', `${row.group}, planned expense today's dollars`);
    input.dataset.spendPlanned = '';
    planned.appendChild(input);

    // --- the arrow implying the conversion to future dollars ---
    const arrow = document.createElement('td');
    arrow.className = 'text-center text-body-secondary';
    arrow.setAttribute('aria-hidden', 'true');
    arrow.textContent = '→';

    // --- what that becomes at retirement, grown by the inflation rate ---
    const then = document.createElement('td');
    then.className = 'text-end';
    then.dataset.spendResult = '';

    tr.append(name, today, planned, arrow, then);
    return tr;
}

function hidden(name, value) {
    const el = document.createElement('input');
    el.type = 'hidden';
    el.name = name;
    el.value = value;
    return el;
}

/**
 * Recompute every row's "Then" and both totals. Mirrors the growth
 * RetirementProjector applies to this same figure between now and
 * retirement: planned * (1 + rate / 100) ^ (monthsToRetirement / 12).
 */
function retotal(body, growthPct, state) {
    const rate = Number(growthPct.value) || 0;
    const factor = (1 + rate / 100) ** (state.monthsToRetirement / 12);

    let todayTotal = 0;
    let plannedTotal = 0;
    let futureTotal = 0;

    for (const row of body.querySelectorAll('[data-spend-row]')) {
        const todayCell = row.querySelector('[data-spend-today]');
        const plannedInput = row.querySelector('[data-spend-planned]');
        const planned = Number(plannedInput.value) || 0;
        const future = planned * factor;

        todayTotal += Number(todayCell.dataset.spendToday) || 0;
        plannedTotal += planned;
        futureTotal += future;

        const cell = row.querySelector('[data-spend-result]');
        cell.textContent = money.format(future);
        cell.className = `text-end${future === 0 ? ' text-body-secondary' : ''}`;
    }

    document.getElementById('spendTodayTotal').textContent = money.format(todayTotal);
    // The figure that will land on the slider, so it is on screen before the
    // button that puts it there is pressed.
    document.getElementById('spendPlannedTotal').textContent = money.format(plannedTotal);
    document.getElementById('spendFutureTotal').textContent = money.format(futureTotal);
}
