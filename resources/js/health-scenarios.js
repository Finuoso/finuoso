// The Care estimate tab's what-if modal: the rows of care an event brings,
// added and removed in place and posted whole with the form (data-modal-form
// does the posting). "Start from" fills the rows from a template's kinds of
// care and counts and leaves every price blank — HealthScenarioTemplates
// carries no prices, on purpose (the what-if rule in
// docs/health-insurance-rules.md).
//
// Row indexes only grow within one opening of the modal, so an error keyed
// items.3.unit_cost still lands on the row it is about after an earlier row
// was removed — the split editor's rule.

export function initHealthScenarioModal(root = document) {
    const modal = root.getElementById('healthScenarioModal');
    if (!modal) return;

    const form = root.getElementById('healthScenarioForm');
    const body = root.getElementById('healthScenarioItems');
    const rowTemplate = root.getElementById('healthScenarioItemRow');
    const picker = root.getElementById('healthScenarioTemplate');
    const name = root.getElementById('healthScenarioName');
    const templates = JSON.parse(modal.dataset.templates ?? '{}');
    let next = 0;
    let namedFromTemplate = false;

    const addRow = (item = {}) => {
        const row = rowTemplate.content.firstElementChild.cloneNode(true);
        const index = next++;
        for (const field of row.querySelectorAll('[data-item]')) {
            field.name = `items[${index}][${field.dataset.item}]`;
            const value = item[field.dataset.item];
            if (value !== undefined && value !== null) field.value = value;
        }
        body.appendChild(row);
        return row;
    };
    const replaceRows = (items) => {
        body.replaceChildren();
        if (items.length === 0) addRow();
        items.forEach((item) => addRow(item));
    };

    body.addEventListener('click', (e) => {
        const remove = e.target.closest('[data-remove-item]');
        if (!remove) return;
        remove.closest('tr').remove();
        // An event is at least one kind of care; an empty table would only
        // post a refusal.
        if (!body.querySelector('[data-scenario-item]')) addRow();
    });
    root.getElementById('healthScenarioAddItem')?.addEventListener('click', () => {
        addRow().querySelector('[data-item="name"]').focus();
    });
    picker?.addEventListener('change', () => {
        const template = templates[picker.value];
        if (!template) return;
        replaceRows(template.items.map(({ name: itemName, service, count }) => ({ name: itemName, service, count })));
        // Name the event after the template unless the reader already named it.
        if (name.value === '' || namedFromTemplate) {
            name.value = template.name;
            namedFromTemplate = true;
        }
    });
    name.addEventListener('input', () => { namedFromTemplate = false; });

    modal.addEventListener('show.bs.modal', (e) => {
        const t = e.relatedTarget?.dataset ?? {};
        const scenario = t.scenario ? JSON.parse(t.scenario) : null;
        const set = (id, value) => { root.getElementById(id).value = value ?? ''; };

        next = 0;
        namedFromTemplate = false;
        root.getElementById('healthScenarioModalTitle').textContent = scenario ? 'Edit What-if' : 'Add What-if';
        root.getElementById('healthScenarioMethod').value = scenario ? 'PUT' : 'POST';
        form.action = scenario ? `/health-scenarios/${scenario.id}` : modal.dataset.storeUrl;
        // A template is a way to start, not something an existing event has.
        root.getElementById('healthScenarioTemplateField')?.classList.toggle('d-none', Boolean(scenario));
        if (picker) picker.value = '';
        set('healthScenarioName', scenario?.name);
        set('healthScenarioChance', scenario?.chance_pct);
        set('healthScenarioNote', scenario?.note);
        const member = root.getElementById('healthScenarioMember');
        member.value = scenario?.member_id ?? member.options[0]?.value ?? '';
        replaceRows(scenario?.items ?? []);
    });
}
