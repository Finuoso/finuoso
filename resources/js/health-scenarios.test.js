// The what-if modal's rows: what a template fills in (never a price), how a
// row is named for the post, and that an edit opens on the event's own rows.

import { afterEach, describe, expect, test } from 'vitest';
import { initHealthScenarioModal } from './health-scenarios';

afterEach(() => { document.body.innerHTML = ''; });

const templates = {
    fracture: { name: 'A broken bone', items: [
        { name: 'Emergency room', service: 'emergency_room', count: 1 },
        { name: 'Physical therapy', service: 'rehab_therapy', count: 8 },
    ] },
};

function mount() {
    document.body.innerHTML = `
        <div id="healthScenarioModal" data-store-url="/health-comparisons/1/scenarios">
            <form id="healthScenarioForm">
                <input id="healthScenarioMethod">
                <h5 id="healthScenarioModalTitle"></h5>
                <div id="healthScenarioTemplateField"><select id="healthScenarioTemplate"><option value=""></option><option value="fracture"></option></select></div>
                <input id="healthScenarioName">
                <select id="healthScenarioMember"><option value="3"></option><option value="4"></option></select>
                <input id="healthScenarioChance">
                <table><tbody id="healthScenarioItems"></tbody></table>
                <button type="button" id="healthScenarioAddItem"></button>
                <textarea id="healthScenarioNote"></textarea>
            </form>
        </div>
        <template id="healthScenarioItemRow"><tr data-scenario-item>
            <td><input data-item="name"></td>
            <td><select data-item="service"><option value="specialist"></option><option value="emergency_room"></option><option value="rehab_therapy"></option></select></td>
            <td><input data-item="unit_cost"></td>
            <td><input data-item="count" value="1"></td>
            <td><button type="button" data-remove-item></button></td>
        </tr></template>`;
    document.getElementById('healthScenarioModal').dataset.templates = JSON.stringify(templates);
    initHealthScenarioModal();
}

const open = (trigger = {}) => {
    const event = new Event('show.bs.modal');
    event.relatedTarget = { dataset: trigger };
    document.getElementById('healthScenarioModal').dispatchEvent(event);
};
const rows = () => [...document.querySelectorAll('[data-scenario-item]')];
const values = (row) => Object.fromEntries([...row.querySelectorAll('[data-item]')].map((f) => [f.name, f.value]));

describe('the what-if modal', () => {
    test('a template fills kinds of care and counts, never a price, and names the event', () => {
        mount();
        open({ mode: 'new' });
        expect(rows()).toHaveLength(1);

        const picker = document.getElementById('healthScenarioTemplate');
        picker.value = 'fracture';
        picker.dispatchEvent(new Event('change'));

        expect(rows()).toHaveLength(2);
        expect(values(rows()[1])).toEqual({
            'items[2][name]': 'Physical therapy',
            'items[2][service]': 'rehab_therapy',
            'items[2][unit_cost]': '',
            'items[2][count]': '8',
        });
        expect(document.getElementById('healthScenarioName').value).toBe('A broken bone');
        expect(document.getElementById('healthScenarioForm').action).toContain('/health-comparisons/1/scenarios');
    });

    test('rows add and remove, and the last one is never taken away', () => {
        mount();
        open({ mode: 'new' });
        document.getElementById('healthScenarioAddItem').click();
        expect(rows().map((r) => r.querySelector('[data-item="name"]').name)).toEqual(['items[0][name]', 'items[1][name]']);

        rows()[0].querySelector('[data-remove-item]').click();
        expect(rows().map((r) => r.querySelector('[data-item="name"]').name)).toEqual(['items[1][name]']);
        rows()[0].querySelector('[data-remove-item]').click();
        expect(rows()).toHaveLength(1);
    });

    test('an edit opens on the event as saved, with no template to start from', () => {
        mount();
        open({ mode: 'edit', scenario: JSON.stringify({
            id: 9, member_id: 4, name: 'Arm', chance_pct: 15, note: null,
            items: [{ name: 'ER', service: 'emergency_room', unit_cost: 2000, count: 1 }],
        }) });

        expect(document.getElementById('healthScenarioMethod').value).toBe('PUT');
        expect(document.getElementById('healthScenarioForm').action).toContain('/health-scenarios/9');
        expect(document.getElementById('healthScenarioMember').value).toBe('4');
        expect(document.getElementById('healthScenarioChance').value).toBe('15');
        expect(document.getElementById('healthScenarioTemplateField').classList.contains('d-none')).toBe(true);
        expect(values(rows()[0])['items[0][unit_cost]']).toBe('2000');
    });
});
