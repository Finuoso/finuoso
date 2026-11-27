// The health-insurance Plans tab's one modal (#healthPlanModal): fill it from
// the Edit button that opened it, and keep the benefits table's copay and
// coinsurance inputs in step with each row's rule.
//
// The handler reads the trigger's dataset, never a form field: app.js binds
// before the page's own scripts, so on `show` the form still holds the last
// plan opened (the split-editor reason in docs/frontend-rules.md). Nothing here
// enforces a rule — HealthPlanController validates every one of them — it only
// stops offering inputs a rule makes meaningless.

const FIELDS = [
    'name', 'premium_per_period', 'premium_employee_spouse', 'premium_employee_children', 'premium_family',
    'spousal_surcharge_per_period', 'sponsor_member_id', 'deductible_individual', 'deductible_family',
    'deductible_embedded_individual', 'oop_max_individual',
    'oop_max_family', 'coinsurance_pct', 'oon_deductible_individual', 'oon_deductible_family',
    'oon_oop_max_individual', 'oon_oop_max_family', 'oon_coinsurance_pct', 'hsa_employee', 'hsa_employer',
    'fsa_election', 'fsa_employer', 'fsa_carryover', 'hra_amount', 'note', 'plan_type', 'fsa_kind', 'premium_period',
];
const CHECKBOXES = { premium_pre_tax: true, hsa_eligible: false, deductible_embedded: true, hsa_via_payroll: true };
const COPAY_RULES = ['copay', 'deductible_then_copay'];
const COINSURANCE_RULES = ['coinsurance', 'deductible_then_coinsurance'];

export function initHealthPlanModal(root = document) {
    const modal = root.getElementById('healthPlanModal');
    if (!modal) return;
    const form = root.getElementById('healthPlanForm');

    const field = (name) => form.querySelector(`[name="${name}"]:not([type="hidden"])`);

    modal.addEventListener('show.bs.modal', (e) => {
        const plan = e.relatedTarget?.dataset.plan ? JSON.parse(e.relatedTarget.dataset.plan) : null;

        root.getElementById('healthPlanModalTitle').textContent = plan ? 'Edit Plan' : 'New Plan';
        root.getElementById('healthPlanMethod').value = plan ? 'PUT' : 'POST';
        form.action = plan ? `/health-plans/${plan.id}` : modal.dataset.storeUrl;

        for (const name of FIELDS) {
            const input = field(name);
            if (!input) continue;
            const value = plan?.[name];
            if (input.tagName === 'SELECT') {
                input.value = value ?? input.options[0].value;
            } else {
                input.value = value === null || value === undefined || (plan && isZeroOptional(name, value)) ? '' : value;
            }
        }
        for (const [name, fallback] of Object.entries(CHECKBOXES)) {
            field(name).checked = plan ? Boolean(plan[name]) : fallback;
        }

        for (const row of form.querySelectorAll('[data-benefit]')) {
            const share = plan?.benefits?.[row.dataset.benefit];
            const select = row.querySelector('[data-benefit-rule]');
            select.value = share?.rule ?? defaultRule(select);
            row.querySelector('[data-benefit-copay]').value = share?.copay ?? '';
            row.querySelector('[data-benefit-coinsurance]').value = share?.coinsurance_pct ?? '';
        }

        showNewSponsor(form, false);
        syncAll(form, root);
    });

    form.addEventListener('click', (e) => {
        if (e.target.matches('[data-new-sponsor-cancel]')) showNewSponsor(form, false);
    });
    form.addEventListener('change', (e) => {
        if (e.target.matches('#healthPlanSponsor') && e.target.value === 'new') showNewSponsor(form, true);
        if (e.target.matches('[data-benefit-rule]')) syncRow(e.target.closest('[data-benefit]'));
        if (e.target.matches('#healthPlanHsaEligible, #healthPlanFsaKind')) syncAccounts(form, root);
        if (e.target.matches('#healthPlanPremiumPeriod')) syncPremiumPeriod(form);
        if (e.target.matches('#healthPlanEmbedded')) syncEmbedded(form);
    });
    form.addEventListener('input', (e) => {
        if (e.target.matches('#healthPlanHsaEmployee, #healthPlanHsaEmployer')) syncAccounts(form, root);
    });
}

// "New person…" in the Offered through picker swaps the picker for a name box:
// the select is disabled while the box is live so only one of the two posts,
// and the server adds the name as an adult (HealthPlanController).
function showNewSponsor(form, on) {
    const select = form.querySelector('#healthPlanSponsor');
    const box = form.querySelector('[data-new-sponsor]');
    const input = form.querySelector('#healthPlanNewSponsor');
    select.hidden = on;
    select.disabled = on;
    box.hidden = !on;
    input.disabled = !on;
    input.value = '';
    if (on) input.focus();
    else if (select.value === 'new') select.value = '';
}

// The coverage-option modal (#healthOptionModal): a name and a plan per
// person, filled from the Edit button's data-option. A new option starts with
// everyone on the first plan, which the server refuses on its own — the reader
// has to move somebody, which is the whole point of an option.
export function initHealthOptionModal(root = document) {
    const modal = root.getElementById('healthOptionModal');
    if (!modal) return;
    const form = root.getElementById('healthOptionForm');

    modal.addEventListener('show.bs.modal', (e) => {
        const option = e.relatedTarget?.dataset.option ? JSON.parse(e.relatedTarget.dataset.option) : null;

        root.getElementById('healthOptionModalTitle').textContent = option ? 'Edit Coverage Option' : 'New Coverage Option';
        root.getElementById('healthOptionMethod').value = option ? 'PUT' : 'POST';
        form.action = option ? `/health-coverage-options/${option.id}` : modal.dataset.storeUrl;
        root.getElementById('healthOptionName').value = option?.name ?? '';
        root.getElementById('healthOptionNote').value = option?.note ?? '';

        for (const select of form.querySelectorAll('[data-option-member]')) {
            const planId = option?.plans?.[select.dataset.optionMember];
            select.value = planId === undefined ? select.options[0]?.value ?? '' : String(planId);
        }
    });
}

// Account amounts and the surcharge are stored as 0 for "none"; an empty box reads better.
function isZeroOptional(name, value) {
    return /^(hsa_|fsa_|hra_|spousal_)/.test(name) && Number(value) === 0;
}

// The option the server rendered as selected is the service's default rule.
function defaultRule(select) {
    return [...select.options].find((o) => o.defaultSelected)?.value ?? select.options[0].value;
}

export function syncRow(row) {
    const rule = row.querySelector('[data-benefit-rule]').value;
    const copay = row.querySelector('[data-benefit-copay]');
    const coinsurance = row.querySelector('[data-benefit-coinsurance]');
    copay.disabled = !COPAY_RULES.includes(rule);
    coinsurance.disabled = !COINSURANCE_RULES.includes(rule);
    copay.required = !copay.disabled;
}

export function syncAccounts(form, root = document) {
    const eligible = root.getElementById('healthPlanHsaEligible').checked;
    const hsaFields = root.getElementById('healthPlanHsaFields');
    hsaFields.classList.toggle('d-none', !eligible);
    hsaFields.querySelectorAll('input').forEach((input) => { input.disabled = !eligible; });

    // A healthcare FSA cannot sit beside an HSA; a limited-purpose one can.
    const hsaMoney = eligible && ['healthPlanHsaEmployee', 'healthPlanHsaEmployer']
        .some((id) => Number(root.getElementById(id).value) > 0);
    const kind = root.getElementById('healthPlanFsaKind');
    const general = kind.querySelector('option[value="general"]');
    general.disabled = hsaMoney;
    if (hsaMoney && kind.value === 'general') kind.value = 'limited';

    const fsa = kind.value !== 'none';
    form.querySelectorAll('[data-fsa-field]').forEach((col) => {
        col.classList.toggle('d-none', !fsa);
        col.querySelectorAll('input').forEach((input) => { input.disabled = !fsa; });
    });
}

// Each unit carries its own heading and tip over the premium boxes — per
// paycheck names the pay frequency it is multiplied by — and only the chosen
// unit's shows.
export function syncPremiumPeriod(form) {
    const period = form.querySelector('[name="premium_period"]').value;
    form.querySelectorAll('[data-premium-period-tip]').forEach((tip) => {
        tip.hidden = tip.dataset.premiumPeriodTip !== period;
    });
}

function syncAll(form, root) {
    form.querySelectorAll('[data-benefit]').forEach(syncRow);
    syncAccounts(form, root);
    syncPremiumPeriod(form);
    syncEmbedded(form);
}

// A per-person figure inside family coverage only exists when the deductible
// is embedded; the server stores none for an aggregate one.
export function syncEmbedded(form) {
    const amount = form.querySelector('#healthPlanDedEmb');
    if (amount) amount.disabled = !form.querySelector('#healthPlanEmbedded')?.checked;
}
