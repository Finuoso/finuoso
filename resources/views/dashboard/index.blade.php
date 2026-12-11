@extends('layouts.app')

@section('title', 'Finuoso: Dashboard')

@section('content')
<x-page-header title="Dashboard" lead="A quick check-in on your finances" class="mb-4 position-relative">
    <div class="page-header-actions">
        <button type="button" id="addWidgetBtn" class="btn btn-sm btn-primary d-none"
                data-bs-toggle="modal" data-bs-target="#addWidgetModal">Add widget</button>
        <form method="post" action="{{ route('dashboard.widgets.restore') }}" id="restoreDefaultsForm" class="d-none"
              data-confirm="Replace this dashboard with the default widgets? Every widget you have now is removed.">
            @csrf
            <button type="submit" class="btn btn-sm btn-outline-secondary">Restore defaults</button>
        </form>
        <button type="button" id="editDashboardBtn" class="btn btn-sm btn-outline-secondary">Edit</button>
    </div>
</x-page-header>

<div id="dashboardGrid" class="row row-cols-1 row-cols-md-2 row-cols-lg-3 g-4">
    @foreach ($widgets as $entry)
        @include('dashboard.widgets._frame', $entry)
    @endforeach
    {{-- A tip, not a widget: no dashboard_widgets row and no registry type
         (a registry key can never be removed). Shown until the user first
         changes the dashboard themselves; see user_settings.dashboard_hint_dismissed_at.
         Not .dashboard-widget, so it is neither draggable nor in the order payload. --}}
    {{-- Not before set-up either: an empty account has one thing to do, and it
         is Next Steps'. Nothing is recorded, so the tip is there once it is done. --}}
    @if ($showHint && ! $beforeSetUp)
        <div class="col dashboard-hint" id="dashboardHint">
            <div class="card h-100">
                <button type="button" class="btn-close hint-dismiss" aria-label="Dismiss this tip"></button>
                <div class="card-body d-flex align-items-center justify-content-center text-center">
                    <p class="text-muted mb-0">Make this dashboard your own: choose <strong>Edit</strong>
                        to add, move or remove widgets.</p>
                </div>
            </div>
        </div>
    @endif
</div>

{{-- Rendered always and toggled, so leaving edit mode after removing the last
     widget can show it without a reload; edit mode itself hides it. Nothing on the board means nothing to lose, so
     Restore here carries no confirm. --}}
<div id="dashboardEmpty" class="dashboard-empty {{ $widgets->isEmpty() ? '' : 'd-none' }}">
    <p class="text-muted mb-3">No dashboard widgets configured</p>
    <div class="d-flex justify-content-center gap-2">
        <button type="button" class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#addWidgetModal">Add widget</button>
        <form method="post" action="{{ route('dashboard.widgets.restore') }}">
            @csrf
            <button type="submit" class="btn btn-outline-secondary">Restore defaults</button>
        </form>
    </div>
</div>

{{-- Add-widget modal --}}
<div class="modal fade" id="addWidgetModal" tabindex="-1" aria-labelledby="addWidgetLabel" aria-hidden="true" data-bs-backdrop="static">
    <div class="modal-dialog">
        <form class="modal-content" id="addWidgetForm">
            <div class="modal-header">
                <h5 class="modal-title" id="addWidgetLabel">Add a widget</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="mb-3">
                    <label class="form-label" for="widgetType">Widget</label>
                    <select id="widgetType" class="form-select">
                        @foreach ($available as $key => $type)
                            <option value="{{ $key }}" data-description="{{ $type->description() }}">
                                {{ $type->label() }}</option>
                        @endforeach
                    </select>
                    <div id="widgetDescription" class="form-text"></div>
                </div>
                @foreach ($available as $key => $type)
                    @if ($type->isConfigurable())
                        <div class="mb-3 widget-config d-none" data-for="{{ $key }}">
                            <label class="form-label" for="widgetConfig-{{ $key }}">
                                {{ Str::of($type->configField())->beforeLast('_id')->replace('_', ' ')->title() }}</label>
                            <select id="widgetConfig-{{ $key }}" class="form-select" data-field="{{ $type->configField() }}">
                                @forelse ($type->configOptions() as $value => $label)
                                    <option value="{{ $value }}">{{ $label }}</option>
                                @empty
                                    <option value="">Nothing to pick yet</option>
                                @endforelse
                            </select>
                        </div>
                    @endif
                @endforeach
                <div id="addWidgetError" class="text-danger small d-none"></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary">Add widget</button>
            </div>
        </form>
    </div>
</div>

{{-- Change-subject modal: points a spotlight at another account, goal or
     category in place, so it keeps its position. Opened from the header's
     Change button in edit mode and from a broken card's "Choose another"
     button at any time. Its choices are copied from the add modal's picker for
     that type when it opens, so the two lists are one list. --}}
<div class="modal fade" id="configureWidgetModal" tabindex="-1" aria-labelledby="configureWidgetLabel" aria-hidden="true" data-bs-backdrop="static">
    <div class="modal-dialog">
        <form class="modal-content" id="configureWidgetForm">
            <div class="modal-header">
                <h5 class="modal-title" id="configureWidgetLabel">Change what this widget shows</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="mb-3" id="configureWidgetField">
                    <label class="form-label" for="configureWidgetSelect"></label>
                    <select id="configureWidgetSelect" class="form-select"></select>
                </div>
                <p id="configureWidgetNone" class="text-muted d-none">There is nothing else to choose. Choose
                    <strong>Edit</strong> and remove this widget instead.</p>
                <div id="configureWidgetError" class="text-danger small d-none"></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary" id="configureWidgetSave">Save</button>
            </div>
        </form>
    </div>
</div>
@endsection

@push('scripts')
<script type="module" @cspNonce>
    const grid = document.getElementById('dashboardGrid');
    const editBtn = document.getElementById('editDashboardBtn');
    const addBtn = document.getElementById('addWidgetBtn');
    const restoreForm = document.getElementById('restoreDefaultsForm');
    const emptyState = document.getElementById('dashboardEmpty');
    // Hidden in edit mode too, where the header already carries the same two
    // buttons.
    // The tip tile goes the moment the user changes anything; the server has
    // already recorded it by the time each of these calls lands.
    const dropHint = () => document.getElementById('dashboardHint')?.remove();
    const syncEmptyState = () => {
        emptyState.classList.toggle('d-none',
            grid.classList.contains('editing') || grid.querySelector('.dashboard-widget') !== null);
    };
    const modalEl = document.getElementById('addWidgetModal');
    const form = document.getElementById('addWidgetForm');
    const typeSelect = document.getElementById('widgetType');
    const description = document.getElementById('widgetDescription');
    const errorBox = document.getElementById('addWidgetError');

    const sortable = new Sortable(grid, {
        handle: '.card-header',
        draggable: '.dashboard-widget',
        ghostClass: 'sortable-ghost',
        disabled: true,
        onEnd: async () => {
            const ids = [...grid.querySelectorAll('.dashboard-widget')]
                .map((el) => Number(el.dataset.widgetId));
            try {
                await apiFetch('{{ route('dashboard.widgets.order') }}', { method: 'PUT', body: { ids } });
                dropHint();
            } catch {
                window.location.reload();
            }
        },
    });

    editBtn.addEventListener('click', () => {
        const editing = grid.classList.toggle('editing');
        editBtn.textContent = editing ? 'Done' : 'Edit';
        editBtn.classList.toggle('btn-outline-secondary', !editing);
        editBtn.classList.toggle('btn-secondary', editing);
        addBtn.classList.toggle('d-none', !editing);
        restoreForm.classList.toggle('d-none', !editing);
        syncEmptyState();
        sortable.option('disabled', !editing);
    });

    // The type picker drives the help text and which config select shows
    const syncTypePicker = () => {
        description.textContent = typeSelect.selectedOptions[0]?.dataset.description ?? '';
        modalEl.querySelectorAll('.widget-config').forEach((div) => {
            div.classList.toggle('d-none', div.dataset.for !== typeSelect.value);
        });
        errorBox.classList.add('d-none');
    };
    typeSelect.addEventListener('change', syncTypePicker);
    syncTypePicker();

    form.addEventListener('submit', async (e) => {
        e.preventDefault();
        errorBox.classList.add('d-none');

        const settings = {};
        const config = modalEl.querySelector(`.widget-config[data-for="${typeSelect.value}"] select`);
        if (config) {
            settings[config.dataset.field] = config.value;
        }

        try {
            const data = await apiFetch('{{ route('dashboard.widgets.store') }}', {
                method: 'POST',
                body: { type: typeSelect.value, settings },
            });
            dropHint();
            grid.insertAdjacentHTML('beforeend', data.html);
            syncEmptyState();
            bootstrap.Modal.getOrCreateInstance(modalEl).hide();
        } catch (err) {
            errorBox.textContent = err.message || 'Could not add that widget.';
            errorBox.classList.remove('d-none');
        }
    });

    const configModalEl = document.getElementById('configureWidgetModal');
    const configForm = document.getElementById('configureWidgetForm');
    const configField = document.getElementById('configureWidgetField');
    const configSelect = document.getElementById('configureWidgetSelect');
    const configNone = document.getElementById('configureWidgetNone');
    const configSave = document.getElementById('configureWidgetSave');
    const configError = document.getElementById('configureWidgetError');
    let configuring = null;

    const openConfigure = (col) => {
        const source = document.getElementById(`widgetConfig-${col.dataset.widgetType}`);
        if (!source) {
            return;
        }
        configuring = { col, field: source.dataset.field };
        configField.querySelector('label').textContent =
            modalEl.querySelector(`label[for="${source.id}"]`)?.textContent.trim() ?? '';
        // The add picker's "Nothing to pick yet" placeholder carries an empty value.
        configSelect.replaceChildren(...[...source.options]
            .filter((o) => o.value !== '')
            .map((o) => o.cloneNode(true)));
        // A deleted or finished subject is not among the choices; start on the first.
        configSelect.value = col.dataset.widgetSubject ?? '';
        if (configSelect.selectedIndex === -1 && configSelect.options.length) {
            configSelect.selectedIndex = 0;
        }
        const nothing = configSelect.options.length === 0;
        configField.classList.toggle('d-none', nothing);
        configNone.classList.toggle('d-none', !nothing);
        configSave.disabled = nothing;
        configError.classList.add('d-none');
        bootstrap.Modal.getOrCreateInstance(configModalEl).show();
    };

    configForm.addEventListener('submit', async (e) => {
        e.preventDefault();
        if (!configuring) {
            return;
        }
        configError.classList.add('d-none');
        const { col, field } = configuring;
        try {
            const data = await apiFetch(`/dashboard/widgets/${col.dataset.widgetId}`, {
                method: 'PUT',
                body: { settings: { [field]: configSelect.value } },
            });
            col.insertAdjacentHTML('afterend', data.html);
            col.remove();
            dropHint();
            bootstrap.Modal.getOrCreateInstance(configModalEl).hide();
        } catch (err) {
            configError.textContent = err.message || 'Could not change that widget.';
            configError.classList.remove('d-none');
        }
    });

    grid.addEventListener('click', async (e) => {
        const configure = e.target.closest('.widget-configure');
        if (configure) {
            openConfigure(configure.closest('.dashboard-widget'));
            return;
        }
        if (e.target.closest('.hint-dismiss')) {
            dropHint();
            // Best effort: a failure only means the tip is back on the next visit.
            apiFetch('{{ route('dashboard.hint.dismiss') }}', { method: 'DELETE' })
                .catch((err) => console.error('dashboard: dismissing the tip failed', err));
            return;
        }
        const btn = e.target.closest('.widget-remove');
        if (!btn) {
            return;
        }
        const col = btn.closest('.dashboard-widget');
        try {
            await apiFetch(`/dashboard/widgets/${col.dataset.widgetId}`, { method: 'DELETE' });
            col.remove();
            dropHint();
            syncEmptyState();
        } catch {
            window.location.reload();
        }
    });
</script>
@endpush
