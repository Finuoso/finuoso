// The milestone modal: one form serving five kinds and two owners.
//
// Mirrors initActionModal()/fillActionFields() in debt-advisor.js, and for the
// same reasons. Every control is reached through one delegated `change`
// listener on the modal, so there is no per-control wiring to redo and the edit
// branch stays a matter of setting values. The Kind picker swaps which fieldset
// is shown *and enabled* — a disabled input is not submitted, which is what
// keeps the posted params exactly one kind's shape.
//
// Every function guards on its root existing: app.js wires this on every page.

/** Show and enable only the fieldset for the chosen kind. */
function syncMilestoneFields(form) {
    const type = form.querySelector('#milestoneType');
    if (!type) return;

    form.querySelectorAll('[data-milestone-fields]').forEach((set) => {
        const active = set.dataset.milestoneFields === type.value;
        set.classList.toggle('d-none', !active);
        set.disabled = !active;
    });

    const help = form.querySelector('#milestoneTypeHelp');
    const option = type.selectedOptions[0];
    if (help) help.textContent = option ? option.dataset.description || '' : '';

    // The sub-toggles live inside the fieldsets, so they have to be re-run
    // whenever a different one becomes the visible form.
    syncDestination(form);
    syncEnd(form);
    syncRises(form);
    syncSpendMode(form);
}

/**
 * The offset box means something different per anchor — an age, a calendar
 * year, a number of years either side of retiring — so its label and its bounds
 * come off the selected option rather than being three separate controls.
 */
function syncAnchor(form) {
    const anchor = form.querySelector('#milestoneAnchor');
    const offset = form.querySelector('#milestoneOffset');
    const label = form.querySelector('#milestoneOffsetLabel');
    if (!anchor || !offset) return;

    const option = anchor.selectedOptions[0];
    if (!option) return;

    if (label) label.textContent = option.dataset.offsetLabel || '';
    offset.min = option.dataset.min;
    offset.max = option.dataset.max;
}

/** The new-account name and rate exist only when the destination is a new one. */
function syncDestination(form) {
    const select = form.querySelector('[data-milestone-destination]');
    const fields = form.querySelector('[data-milestone-new-account]');
    if (!select || !fields) return;

    const isNew = select.value === '';
    fields.classList.toggle('d-none', !isNew);
    fields.querySelectorAll('input').forEach((input) => {
        input.disabled = !isNew;
        if (!isNew) input.value = '';
    });
}

/** An income stream only needs an end date once it has been given an end anchor. */
function syncEnd(form) {
    const select = form.querySelector('[data-milestone-end]');
    const wrap = form.querySelector('[data-milestone-end-offset]');
    if (!select || !wrap) return;

    const ends = select.value !== '';
    wrap.classList.toggle('d-none', !ends);
    const input = wrap.querySelector('input');
    if (input) {
        input.disabled = !ends;
        if (!ends) input.value = '';
    }
}

/** Only an income rising at a rate of its own has a rate to type. */
function syncRises(form) {
    const select = form.querySelector('[data-milestone-rises]');
    const wrap = form.querySelector('[data-milestone-rate]');
    if (!select || !wrap) return;

    const active = select.value === 'rate';
    wrap.classList.toggle('d-none', !active);
    const input = wrap.querySelector('input');
    if (input) {
        input.disabled = !active;
        if (!active) input.value = '';
    }
}

/** A spend change is a share or an amount, never both on the wire. */
function syncSpendMode(form) {
    const select = form.querySelector('[data-milestone-spend-mode]');
    if (!select) return;

    form.querySelectorAll('[data-milestone-spend]').forEach((block) => {
        const active = block.dataset.milestoneSpend === select.value;
        block.classList.toggle('d-none', !active);
        block.querySelectorAll('input').forEach((input) => {
            input.disabled = !active;
        });
    });
}

const setValue = (form, id, value) => {
    const field = form.querySelector(id);
    if (field) field.value = value ?? '';
};

/**
 * Put a stored params blob back into the form.
 *
 * The one place in JS that knows each kind's schema, an explicit branch per key
 * rather than anything clever — the same shape debt-advisor.js settled on,
 * because a generic name-to-param mapper reads worse than five short branches
 * and hides exactly the mismatches it would be written to prevent.
 */
export function fillMilestoneFields(form, type, params) {
    if (type === 'allocation_shift') {
        setValue(form, '#asFrom', params.from_account_id);
        setValue(form, '#asPercent', params.percent);
        // An empty destination is the "a new account" option, which is exactly
        // what a stored row with a to_name carries.
        setValue(form, '#asTo', params.to_account_id ?? '');
        syncDestination(form);
        setValue(form, '#asToName', params.to_name);
        setValue(form, '#asToReturn', params.to_return_pct);
    } else if (type === 'return_change') {
        setValue(form, '#rcAccount', params.account_id ?? '');
        setValue(form, '#rcReturn', params.return_pct);
    } else if (type === 'one_off') {
        setValue(form, '#ooAmount', params.amount);
        setValue(form, '#ooAccount', params.account_id ?? '');
        const inflate = form.querySelector('#ooInflate');
        if (inflate) inflate.checked = Boolean(Number(params.inflate ?? 0));
    } else if (type === 'income_stream') {
        setValue(form, '#isAmount', params.monthly_amount);
        // A row from before this was asked says it by its rate, the reading
        // IncomeStream::rises() gives it.
        setValue(form, '#isRises', params.rises ?? (Number(params.growth_pct) > 0 ? 'rate' : 'none'));
        syncRises(form);
        if (form.querySelector('#isRises')?.value === 'rate') setValue(form, '#isGrowth', params.growth_pct);
        setValue(form, '#isEndAnchor', params.end_anchor ?? '');
        syncEnd(form);
        setValue(form, '#isEndOffset', params.end_offset);
    } else if (type === 'spend_change') {
        setValue(form, '#scMode', params.mode ?? 'share');
        syncSpendMode(form);
        setValue(form, '#scShare', params.share_pct);
        setValue(form, '#scAmount', params.amount_monthly);
    } else if (type === 'contribution_change') {
        setValue(form, '#ccPercent', params.percent);
    }
}

export function initMilestoneModal() {
    const modal = document.getElementById('milestoneModal');
    if (!modal) return;

    const form = modal.querySelector('#milestoneForm');
    if (!form) return;

    modal.addEventListener('change', (event) => {
        if (event.target.id === 'milestoneType') syncMilestoneFields(form);
        if (event.target.id === 'milestoneAnchor') syncAnchor(form);
        if (event.target.matches('[data-milestone-destination]')) syncDestination(form);
        if (event.target.matches('[data-milestone-end]')) syncEnd(form);
        if (event.target.matches('[data-milestone-rises]')) syncRises(form);
        if (event.target.matches('[data-milestone-spend-mode]')) syncSpendMode(form);
    });

    modal.addEventListener('show.bs.modal', (event) => {
        const trigger = event.relatedTarget;
        if (!trigger) return;

        const isEdit = trigger.dataset.mode === 'edit';
        const type = form.querySelector('#milestoneType');

        form.reset();

        // reset() restores `checked` but not `disabled`, so the sub-toggles are
        // re-run below rather than trusted to have survived it.
        form.action = isEdit
            ? `/retirement-milestones/${trigger.dataset.id}`
            : (trigger.dataset.owner
                ? `/retirement-strategies/${trigger.dataset.owner}/milestones`
                : '/retirement/milestones');

        setValue(form, '#milestoneMethod', isEdit ? 'PUT' : 'POST');
        modal.querySelector('#milestoneModalTitle').textContent = isEdit ? 'Edit Milestone' : 'Add Milestone';
        modal.querySelector('#milestoneSubmit').textContent = isEdit ? 'Save Milestone' : 'Add Milestone';

        // The controller re-validates an edit against the stored type, so the
        // picker cannot be the way to change a milestone's kind.
        if (type) {
            type.value = isEdit ? trigger.dataset.type : type.options[0]?.value;
            type.disabled = isEdit;
        }

        setValue(form, '#milestoneAnchor', isEdit ? trigger.dataset.anchor : 'age');
        setValue(form, '#milestoneOffset', isEdit ? trigger.dataset.offset : '');
        setValue(form, '#milestoneNote', isEdit ? trigger.dataset.note : '');

        syncAnchor(form);
        syncMilestoneFields(form);

        if (isEdit) {
            let params = {};
            try {
                params = JSON.parse(trigger.dataset.params || '{}');
            } catch {
                params = {};
            }
            fillMilestoneFields(form, trigger.dataset.type, params);
        }
    });
}
