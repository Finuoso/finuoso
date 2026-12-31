// The giving tool's pages — docs/giving-rules.md.
//
// One engine: every saved cell answers with the year recomputed by
// GivingPlanCalculator, and this module only writes those figures into the
// page. It never works out a total, a share or the bar itself. The one thing
// it does compute is the "How much" step's *preview*, the pool and how it falls
// across the budget lines, standing in for a save that has not happened yet;
// what is stored is always the server's.

import { apiFetch } from './api';
import { createMoneyCells } from './money-cell';
import { cleanMoneyValue } from './money-input';
import { showToast } from './toast';

const dollars = new Intl.NumberFormat('en-US', { style: 'currency', currency: 'USD', maximumFractionDigits: 0 });
const cents = new Intl.NumberFormat('en-US', { minimumFractionDigits: 2, maximumFractionDigits: 2 });

export function initGiving(root = document) {
    initCauseModal(root);
    initGrid(root);
    initAmountForm(root);
}

/** Write a GivingSummary (its toArray()) into the summary card. Every node is set with textContent. */
export function repaintSummary(root, summary) {
    const card = root.querySelector('[data-giving-summary]');
    if (!card || !summary) return;

    const node = (key) => card.querySelector(`[data-giving="${key}"]`);
    const over = summary.over > 0;
    card.dataset.state = summary.state;

    node('allocated').textContent = dollars.format(summary.allocated);
    node('percent-of-pool').textContent = summary.percent_of_pool === null ? '' : `${summary.percent_of_pool}% of plan`;

    if (summary.pool !== null) {
        node('remainder-label').textContent = over ? 'Over plan by' : 'Unallocated';
        const remainder = node('remainder');
        remainder.textContent = dollars.format(over ? summary.over : summary.unallocated);
        remainder.classList.toggle('text-warning-emphasis', over);
    }

    const fill = node('bar-fill');
    if (fill) {
        fill.style.width = `${summary.bar.fill}%`;
        fill.setAttribute('aria-valuenow', String(summary.percent_of_pool ?? 0));
        fill.setAttribute('aria-valuemax', String(Math.max(100, summary.percent_of_pool ?? 0)));
        node('bar-overage').style.width = `${summary.bar.overage}%`;
    }

    node('sentence').textContent = sentence(summary);
    node('percent-warning').classList.toggle('d-none', !summary.percentages_exceed_pool);
    node('percent-sum').textContent = String(Number(summary.percent_sum));
    node('over-moves')?.classList.toggle('d-none', !over);
}

/** The summary line, the same five states the server's partial renders. */
export function sentence(summary) {
    switch (summary.state) {
    case 'no-plan': return 'No plan for this year yet. Decide how much to give and the causes will be measured against it.';
    case 'empty': return 'Nothing allocated yet. Add the causes you give to and split your plan across them.';
    case 'under': return `${dollars.format(summary.unallocated)} of your plan is not given to a cause yet.`;
    case 'full': return 'Your plan is fully allocated.';
    case 'over': return `You have allocated ${dollars.format(summary.over)} more than you planned. That is fine — it is your call — but your budget only counts the plan.`;
    default: return '';
    }
}

/** One grid row from the server's answer: its value, selects, annual figure and share. */
export function repaintRow(row, data) {
    const figures = data.summary.rows[row.dataset.givingRow] ?? null;
    const allocation = data.allocation;

    // The sort value moves with the figure, but the row stays where it is: a sorted
    // list that jumped as each amount was typed would lose the reader's place.
    const paint = (cell, value, text) => {
        cell.textContent = value === null ? '—' : text;
        cell.dataset.sortValue = value ?? '';
    };
    paint(row.querySelector('[data-giving-annual]'), figures?.annual ?? null, dollars.format(figures?.annual ?? 0));
    paint(row.querySelector('[data-giving-share]'), figures?.share ?? null, `${figures?.share}%`);

    const value = row.querySelector('[data-giving-value]');
    value.value = allocation ? cents.format(Number(allocation.value)) : '';
    if (allocation) {
        row.querySelector('[data-giving-mode]').value = allocation.mode;
        row.querySelector('[data-giving-cadence]').value = allocation.cadence;
    }
    // An emptied row is gone from the year, so its next save starts where a new cause does.
    const line = row.querySelector('[data-giving-line]');
    if (line) line.value = allocation ? allocation.line : line.dataset.default;
    row.querySelector('[data-giving-cadence]').disabled = row.querySelector('[data-giving-mode]').value === 'percent';
}

/** What each budget line's causes come to against its share, from the server's GivingLines. */
export function repaintLines(root, lines) {
    if (!lines) return;

    const paint = (id, used, planned, over) => {
        const node = root.querySelector(`[data-giving-line-used="${id}"]`);
        if (!node) return;
        node.querySelector('[data-giving-line-figures]').textContent = `${dollars.format(used)} of ${dollars.format(planned)}`;
        node.classList.toggle('text-warning-emphasis', over > 0);
    };

    lines.lines.forEach((line) => paint(line.id, line.used, line.planned, line.over));
    // Money on no line is over and above the budget, so it never reads as a warning.
    paint('none', lines.off_line_used, lines.off_line, 0);
}

function initGrid(root) {
    const grid = root.getElementById?.('givingGrid') ?? root.querySelector('#givingGrid');
    if (!grid) return;

    const repaint = (row, data) => {
        repaintRow(row, data);
        repaintSummary(root, data.summary);
        repaintLines(root, data.lines);
    };

    createMoneyCells({
        blank: 'null',
        save: (input, value) => apiFetch(input.closest('[data-giving-row]').dataset.url, {
            method: 'PUT',
            body: { value },
        }),
        onResult: (input, data) => repaint(input.closest('[data-giving-row]'), data),
    }).attachAll(grid.querySelectorAll('[data-giving-value]'));

    grid.addEventListener('change', async (e) => {
        const select = e.target.closest('[data-giving-mode], [data-giving-cadence], [data-giving-line]');
        if (!select) return;
        const row = select.closest('[data-giving-row]');
        const field = select.matches('[data-giving-mode]') ? 'mode' : (select.matches('[data-giving-line]') ? 'line' : 'cadence');
        try {
            repaint(row, await apiFetch(row.dataset.url, { method: 'PUT', body: { [field]: select.value } }));
        } catch (err) {
            showToast(err.message || 'That change was not saved.', { variant: 'danger' });
        }
    });
}

function initCauseModal(root) {
    const modal = root.getElementById?.('givingCauseModal');
    if (!modal) return;

    modal.addEventListener('show.bs.modal', (e) => {
        const cause = e.relatedTarget?.dataset?.cause ? JSON.parse(e.relatedTarget.dataset.cause) : null;
        root.getElementById('givingCauseModalTitle').textContent = cause ? 'Edit Cause' : 'Add Cause';
        root.getElementById('givingCauseMethod').value = cause ? 'PUT' : 'POST';
        root.getElementById('givingCauseForm').action = cause ? `/giving-causes/${cause.id}` : modal.dataset.storeUrl;
        root.getElementById('givingCauseName').value = cause?.name ?? '';
        root.getElementById('givingCauseKind').value = cause?.kind ?? 'charity';
        root.getElementById('givingCauseNote').value = cause?.note ?? '';
    });
}

/** The income a share is taken of; GivingPoolAdvisor::shareOf() is the server's half. */
export function incomeFor(base, { gross, takeHome, budgetIncome }) {
    if (base === 'gross') return gross;
    return base === 'take_home' ? takeHome : budgetIncome;
}

/**
 * The preview the "How much" step shows while the reader moves the slider:
 * the pool, its month, and Budget Remaining once it is given. Pure, so the
 * test can hand it a plain object.
 *
 * @returns {{pool: number|null, remaining: number|null}}
 */
export function previewPool({ source, base, pct, gross, fixed, budgetIncome, takeHome = null, lineBudget, remaining }) {
    let pool = null;
    if (source === 'fixed') pool = fixed;
    else if (source === 'budget') pool = lineBudget;
    else {
        const income = incomeFor(base, { gross, takeHome, budgetIncome });
        pool = income === null || pct === null ? null : Math.round(income * pct) / 100;
    }

    // The linked lines' own amounts are giving the budget already counts, so only
    // the difference moves Budget Remaining — GivingPoolAdvisor::remainingAfter().
    const after = pool === null ? null : Math.round((remaining + (lineBudget ?? 0) - pool) * 100) / 100;

    return { pool, remaining: after };
}

const round2 = (n) => Math.round(n * 100) / 100;

/**
 * What one line asks for in the preview, or null when it cannot be worked out
 * yet. The rest of the plan asks for nothing. GivingPoolAdvisor::lineAmount() and
 * GivingPlanCalculator::lineAmount() are the server's half.
 */
export function previewShare({ source, value, budget }, pool, income) {
    if (source === 'rest') return 0;
    if (source === 'budget') return budget;
    if (value === null) return null;
    if (source === 'fixed') return value;
    const of = source === 'plan_share' ? pool : income;
    return of === null ? null : round2(of * value / 100);
}

/**
 * How the plan falls across its lines, mirroring GivingPlanCalculator::lines():
 * each takes its share, and the one that takes the rest gets what they leave.
 *
 * @returns {{amounts: (number|null)[], offLine: number, over: number}|null}
 */
export function previewLines({ pool, income, lines }) {
    if (pool === null) return null;

    const shares = lines.map((line) => previewShare(line, pool, income));
    const taken = round2(shares.reduce((sum, share) => sum + (share ?? 0), 0));
    const left = Math.max(0, round2(pool - taken));
    const amounts = lines.map((line, i) => (line.source === 'rest' ? left : shares[i]));

    return {
        amounts,
        offLine: lines.some((line) => line.source === 'rest') ? 0 : left,
        over: Math.max(0, round2(taken - pool)),
    };
}

function initAmountForm(root) {
    const form = root.getElementById?.('givingAmountForm');
    if (!form) return;

    const number = (raw) => {
        const cleaned = cleanMoneyValue(String(raw ?? ''));
        return cleaned === '' || Number.isNaN(Number(cleaned)) ? null : Number(cleaned);
    };
    const range = form.querySelector('[data-giving-pct-range]');
    const pctInput = form.querySelector('[data-giving-pct]');
    const remainingNow = Number(form.dataset.remaining);

    const list = form.querySelector('[data-giving-lines]');
    const status = form.querySelector('[data-giving-lines-status]');
    const money = (amount) => (amount === null || amount === undefined ? '—' : dollars.format(amount));

    /** One row's controls as previewShare() wants them, showing the unit its source takes. */
    const readLine = (row) => {
        const lineSource = row.querySelector('[data-giving-line-source]').value;
        const percent = lineSource === 'plan_share' || lineSource === 'income_share';
        const picker = row.querySelector('[data-giving-line-category]');
        row.querySelector('[data-giving-line-figure]').classList.toggle('d-none', !percent && lineSource !== 'fixed');
        row.querySelector('[data-giving-unit="percent"]').classList.toggle('d-none', !percent);
        row.querySelector('[data-giving-unit="fixed"]').classList.toggle('d-none', percent);

        return {
            category: picker.value,
            source: lineSource,
            value: number(row.querySelector('[data-giving-line-value]').value),
            budget: number(picker.selectedOptions[0]?.dataset.budget),
        };
    };

    /** A category is listed once, and one line takes the rest, so neither is offered again. */
    const limitChoices = (rows, lines) => rows.forEach((row, i) => {
        const others = lines.filter((_, j) => j !== i);
        row.querySelectorAll('[data-giving-line-category] option').forEach((option) => {
            option.disabled = option.value !== '' && others.some((line) => line.category === option.value);
        });
        row.querySelector('[data-giving-line-source] option[value="rest"]').disabled = others.some((line) => line.source === 'rest');
    });

    const paintLines = ({ source, pool, income, rows, lines }) => {
        const offBudget = source === 'budget';
        // A row with no line chosen yet is dropped on save, so it takes nothing here.
        const chosen = lines.map((line) => (line.category === '' ? { ...line, source: 'fixed', value: null } : line));
        const split = offBudget
            ? { amounts: lines.map((line) => line.budget), offLine: 0, over: 0 }
            : previewLines({ pool, income, lines: chosen });

        // A plan read off the budget reads every line off it, so no line has a share to set.
        form.querySelectorAll('[data-giving-takes]').forEach((cell) => cell.classList.toggle('d-none', offBudget));
        rows.forEach((row, i) => {
            row.querySelector('[data-giving-line-budget]').textContent = money(lines[i].budget);
            row.querySelector('[data-giving-line-amount]').textContent = money(split?.amounts[i]);
        });

        // Half a dollar is GivingSummary::TOLERANCE: under it, the figures agree.
        const over = (split?.over ?? 0) >= 0.5;
        const spare = (split?.offLine ?? 0) >= 0.5;
        const linked = lines.some((line) => line.category !== '');
        if (over) status.textContent = `These lines come to ${dollars.format(split.over)} more than your plan. Lower a line or raise the plan.`;
        else if (!linked || !pool) status.textContent = '';
        else if (spare) status.textContent = `${dollars.format(pool - split.offLine)} of ${dollars.format(pool)} is on a line. The other ${dollars.format(split.offLine)} is over and above what you budgeted.`;
        else status.textContent = `All ${dollars.format(pool)} is on ${lines.filter((line) => line.category !== '').length === 1 ? 'this line' : 'these lines'}.`;
        status.classList.toggle('text-warning-emphasis', over);
        status.classList.toggle('text-muted', !over);
    };

    const update = () => {
        const source = form.querySelector('[data-giving-source]:checked')?.value ?? 'income_share';
        const base = form.querySelector('[data-giving-base]:checked')?.value ?? 'budget';

        form.querySelectorAll('[data-giving-panel]').forEach((panel) => {
            panel.classList.toggle('d-none', panel.dataset.givingPanel !== source);
        });
        form.querySelectorAll('[data-giving-panel-base]').forEach((panel) => {
            panel.classList.toggle('d-none', panel.dataset.givingPanelBase !== base);
        });

        const rows = [...list.querySelectorAll('[data-giving-line-row]')];
        const lines = rows.map(readLine);
        limitChoices(rows, lines);
        const budgeted = lines.map((line) => line.budget).filter((amount) => amount !== null);

        // A line can be a share of income when the plan is not, and still needs to know which.
        const sharesIncome = source === 'income_share'
            || (source !== 'budget' && lines.some((line) => line.source === 'income_share'));
        form.querySelector('[data-giving-income]').classList.toggle('d-none', !sharesIncome);
        const budgetIncome = number(form.dataset.budgetIncome);
        const takeHome = number(form.dataset.takeHome);
        const gross = number(form.querySelector('[name="gross"]').value);

        const { pool, remaining } = previewPool({
            source,
            base,
            pct: number(pctInput.value),
            gross,
            fixed: number(form.querySelector('[name="amount"]').value),
            budgetIncome,
            takeHome,
            lineBudget: budgeted.length ? round2(budgeted.reduce((sum, amount) => sum + amount, 0)) : null,
            remaining: remainingNow,
        });
        paintLines({ source, pool, income: incomeFor(base, { gross, takeHome, budgetIncome }), rows, lines });

        const out = (key) => root.querySelector(`[data-giving-preview="${key}"]`);
        out('pool').textContent = pool === null ? '—' : dollars.format(pool);
        out('monthly').textContent = pool === null ? '' : `${dollars.format(pool / 12)} a month`;
        out('remaining').textContent = remaining === null ? ''
            : `Budget Remaining after this: ${dollars.format(remaining)} (now ${dollars.format(remainingNow)})`;
        out('remaining').classList.toggle('text-warning-emphasis', remaining !== null && remaining < 0);
    };

    range.addEventListener('input', () => { pctInput.value = range.value; update(); });
    pctInput.addEventListener('input', () => {
        const pct = number(pctInput.value);
        if (pct !== null) range.value = String(Math.min(20, pct));
        update();
    });
    form.querySelectorAll('[data-giving-ref]').forEach((button) => button.addEventListener('click', () => {
        pctInput.value = button.dataset.givingRef;
        range.value = String(Math.min(20, Number(button.dataset.givingRef)));
        update();
    }));
    form.querySelector('[data-giving-line-add]').addEventListener('click', () => {
        const row = root.getElementById('givingLineTemplate').content.firstElementChild.cloneNode(true);
        row.querySelectorAll('[name]').forEach((field) => { field.name = field.name.replace('__i__', list.dataset.next); });
        list.dataset.next = String(Number(list.dataset.next) + 1);
        const restTaken = [...list.querySelectorAll('[data-giving-line-source]')].some((select) => select.value === 'rest');
        row.querySelector('[data-giving-line-source]').value = restTaken ? 'plan_share' : 'rest';
        list.append(row);
        update();
        row.querySelector('[data-giving-line-category]').focus();
    });
    list.addEventListener('click', (e) => {
        const row = e.target.closest('[data-giving-line-remove]')?.closest('[data-giving-line-row]');
        if (!row) return;
        row.remove();
        update();
        form.querySelector('[data-giving-line-add]').focus();
    });
    form.addEventListener('input', update);
    form.addEventListener('change', update);
    update();
}
