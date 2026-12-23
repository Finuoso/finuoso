{{--
    Included *inside* the manage screen's single script type="module" block, not as
    its own block: module scope is per-script.

    Only that screen creates or edits a scenario, so only that screen needs this —
    the three planner tabs no longer carry the scenario modal at all.
--}}
const scenarioStoreUrl = '{{ route('insurance.scenarios.store') }}';

document.getElementById('scenarioModal')?.addEventListener('show.bs.modal', (e) => {
    const t = e.relatedTarget;
    const isEdit = t.dataset.mode === 'edit';
    document.getElementById('scenarioModalTitle').textContent = isEdit ? 'Edit Scenario' : 'New Scenario';
    document.getElementById('scenarioMethod').value = isEdit ? 'PUT' : 'POST';
    document.getElementById('scenarioForm').action = isEdit ? `/insurance-scenarios/${t.dataset.id}` : scenarioStoreUrl;
    document.getElementById('scenarioName').value = isEdit ? t.dataset.name : '';
    document.getElementById('scenarioStart').value = isEdit ? t.dataset.start : '{{ App\Support\UserClock::today()->year }}';
    document.getElementById('scenarioEnd').value = isEdit ? t.dataset.end : '{{ App\Support\UserClock::today()->year + 40 }}';
    document.getElementById('scenarioReturn').value = isEdit ? t.dataset.payoutReturn : '4';
    document.getElementById('scenarioNote').value = isEdit ? t.dataset.note : '';
    document.getElementById('scenarioInsured').value = isEdit ? (t.dataset.insured || '') : '';
});
