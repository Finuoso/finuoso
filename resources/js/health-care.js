// The health-insurance Care estimate tab: the count cells' autosave, the
// results strip and per-person chart they repaint, and the person and care
// modals.
//
// One engine (docs/health-insurance-rules.md): a saved count answers with the
// whole comparison recomputed by HealthPlanCostCalculator, and this module only
// writes those figures into the strip. It never works out a cost itself — a
// second copy of the adjudication in JavaScript is exactly what would drift.

import { apiFetch } from './api';
import { createMoneyCells } from './money-cell';
import { repaintPeople } from './health-charts';

const wholeDollars = new Intl.NumberFormat('en-US', { style: 'currency', currency: 'USD', maximumFractionDigits: 0 });

export function initHealthCare(root = document) {
    initPersonModal(root);
    initNeedModal(root);

    const grid = root.getElementById('healthCareGrid');
    if (!grid) return;

    createMoneyCells({
        decimals: 0,
        blank: 'revert',
        save: (input, value) => apiFetch(input.dataset.countUrl, {
            method: 'PUT',
            body: { [input.dataset.countField]: value },
        }),
        onResult: (input, data) => {
            repaintResults(root, data.results);
            repaintPeople(root, data.results);
        },
    }).attachAll(grid.querySelectorAll('[data-count-field]'));
}

/** Write a recomputed comparison into the strip. Every node is set with textContent. */
export function repaintResults(root, results) {
    const table = root.querySelector('[data-health-results]');
    if (!table || !results) return;

    for (const plan of results.plans) {
        const row = table.querySelector(`tr[data-plan="${plan.id}"]`);
        if (!row) continue;
        for (const [column, figures] of Object.entries(plan.columns)) {
            const cell = row.querySelector(`[data-column="${column}"]`);
            if (!cell) continue;
            const net = cell.querySelector('[data-net]');
            net.textContent = wholeDollars.format(figures.net);
            net.classList.toggle('fw-semibold', figures.cheapest);
            net.classList.toggle('text-success-emphasis', figures.cheapest);
            cell.querySelector('[data-cheapest]').classList.toggle('d-none', !figures.cheapest);
            cell.querySelector('[data-oop]').textContent = wholeDollars.format(figures.oop);
        }
    }
}

function initPersonModal(root) {
    const modal = root.getElementById('healthMemberModal');
    if (!modal) return;

    modal.addEventListener('show.bs.modal', (e) => {
        const t = e.relatedTarget?.dataset ?? {};
        const isEdit = t.mode === 'edit';
        root.getElementById('healthMemberModalTitle').textContent = isEdit ? 'Edit Person' : 'Add Person';
        root.getElementById('healthMemberMethod').value = isEdit ? 'PUT' : 'POST';
        root.getElementById('healthMemberForm').action = isEdit ? `/health-members/${t.id}` : modal.dataset.storeUrl;
        root.getElementById('healthMemberName').value = isEdit ? t.name : '';
        const role = isEdit ? t.role : 'adult';
        root.querySelectorAll('#healthMemberForm [name="role"]').forEach((radio) => { radio.checked = radio.value === role; });
    });
}

function initNeedModal(root) {
    const modal = root.getElementById('healthNeedModal');
    if (!modal) return;

    modal.addEventListener('show.bs.modal', (e) => {
        const t = e.relatedTarget?.dataset ?? {};
        const need = t.need ? JSON.parse(t.need) : null;
        const set = (id, value) => { root.getElementById(id).value = value ?? ''; };

        root.getElementById('healthNeedModalTitle').textContent = need ? 'Edit Care' : 'Add Care';
        root.getElementById('healthNeedMethod').value = need ? 'PUT' : 'POST';
        root.getElementById('healthNeedForm').action = need ? `/health-care-needs/${need.id}` : modal.dataset.storeUrl;

        const member = root.getElementById('healthNeedMember');
        member.value = need?.member_id ?? t.member ?? member.options[0]?.value ?? '';
        const service = root.getElementById('healthNeedService');
        service.value = need?.service ?? 'primary_care';
        set('healthNeedName', need?.name);
        set('healthNeedCost', need?.unit_cost);
        set('healthNeedLow', need?.low_count ?? 0);
        set('healthNeedMedium', need?.medium_count ?? 0);
        set('healthNeedHigh', need?.high_count ?? 0);
        set('healthNeedNote', need?.note);

        const prices = need?.prices ?? {};
        root.querySelectorAll('[data-plan-price]').forEach((input) => {
            input.value = prices[input.dataset.planPrice] ?? '';
        });
        const details = root.getElementById('healthNeedPrices');
        if (details) details.open = Object.keys(prices).length > 0;
    });
}
