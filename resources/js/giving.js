// The giving tool's pages — docs/giving-rules.md.
//
// One engine: every saved cell answers with the year recomputed by
// GivingPlanCalculator, and this module only writes those figures into the
// page. It never works out a total, a share or the bar itself. The one figure
// it does compute is the "How much" step's *preview*, which is a single
// multiplication standing in for a save that has not happened yet; the pool
// that is stored is always the server's.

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

    row.querySelector('[data-giving-annual]').textContent = figures ? dollars.format(figures.annual) : '—';
    row.querySelector('[data-giving-share]').textContent = figures && figures.share !== null ? `${figures.share}%` : '—';

    const value = row.querySelector('[data-giving-value]');
    value.value = allocation ? cents.format(Number(allocation.value)) : '';
    if (allocation) {
        row.querySelector('[data-giving-mode]').value = allocation.mode;
        row.querySelector('[data-giving-cadence]').value = allocation.cadence;
    }
    row.querySelector('[data-giving-cadence]').disabled = row.querySelector('[data-giving-mode]').value === 'percent';
}

function initGrid(root) {
    const grid = root.getElementById?.('givingGrid') ?? root.querySelector('#givingGrid');
    if (!grid) return;

    const repaint = (row, data) => {
        repaintRow(row, data);
        repaintSummary(root, data.summary);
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
        const select = e.target.closest('[data-giving-mode], [data-giving-cadence]');
        if (!select) return;
        const row = select.closest('[data-giving-row]');
        const field = select.matches('[data-giving-mode]') ? 'mode' : 'cadence';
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

/**
 * The preview the "How much" step shows while the reader moves the slider:
 * the pool, its month, and Budget Remaining once it is given. Pure, so the
 * test can hand it a plain object.
 *
 * @returns {{pool: number|null, remaining: number|null}}
 */
export function previewPool({ source, base, pct, gross, fixed, budgetIncome, lineBudget, remaining }) {
    let pool = null;
    if (source === 'fixed') pool = fixed;
    else if (source === 'budget') pool = lineBudget;
    else {
        const income = base === 'gross' ? gross : budgetIncome;
        pool = income === null || pct === null ? null : Math.round(income * pct) / 100;
    }

    // A linked line's own amount is giving the budget already counts, so only
    // the difference moves Budget Remaining — GivingPoolAdvisor::remainingAfter().
    const after = pool === null ? null : Math.round((remaining + (lineBudget ?? 0) - pool) * 100) / 100;

    return { pool, remaining: after };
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
    const category = form.querySelector('[data-giving-category]');
    const remainingNow = Number(form.dataset.remaining);

    const update = () => {
        const source = form.querySelector('[data-giving-source]:checked')?.value ?? 'income_share';
        const base = form.querySelector('[data-giving-base]:checked')?.value ?? 'budget';

        form.querySelectorAll('[data-giving-panel]').forEach((panel) => {
            panel.classList.toggle('d-none', panel.dataset.givingPanel !== source);
        });
        form.querySelectorAll('[data-giving-panel-base]').forEach((panel) => {
            panel.classList.toggle('d-none', panel.dataset.givingPanelBase !== base);
        });

        const { pool, remaining } = previewPool({
            source,
            base,
            pct: number(pctInput.value),
            gross: number(form.querySelector('[name="gross"]').value),
            fixed: number(form.querySelector('[name="amount"]').value),
            budgetIncome: number(form.dataset.budgetIncome),
            lineBudget: number(category.selectedOptions[0]?.dataset.budget),
            remaining: remainingNow,
        });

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
    form.addEventListener('input', update);
    form.addEventListener('change', update);
    update();
}
