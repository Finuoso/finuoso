@extends('layouts.app')

@section('title', 'Finuoso: Categories')

@section('content')
<x-page-header
    title="Categories"
    lead="Categories are used to identify and group how income and expenses are occurring.
          Reports use these categories to describe and compare your financial situation. Renaming a
          category will affect any existing data." />

<div class="alert alert-warning" role="alert">
    This page is deprecated. Manage categories from the
    <a href="{{ route('budget.index') }}" class="alert-link">Budget Planner's Edit Categories mode</a> instead.
</div>

<div class="d-flex justify-content-end mb-3">
    <button type="button" class="btn btn-primary" data-bs-toggle="modal" data-bs-target="#newModal">New Category</button>
</div>

<div class="table-responsive">
    <table class="table table-bordered table-hover">
        <thead>
            <tr>
                <th scope="col">Category</th>
                <th scope="col">Group</th>
                <th scope="col">Cash Flow</th>
                <th scope="col">Type</th>
            </tr>
        </thead>
        <tbody>
            @forelse ($categories as $category)
                <tr class="onclick-edit"
                    data-id="{{ $category->id }}"
                    data-name="{{ $category->name }}"
                    data-group="{{ $category->group_name }}"
                    data-cashflow="{{ $category->cash_flow->label() }}"
                    data-showas="{{ $category->show_as->value }}"
                    data-bs-toggle="modal" data-bs-target="#editModal">
                    <th scope="row">{{ $category->name }}</th>
                    <td>{{ $category->group_name }}</td>
                    <td>{{ $category->cash_flow->label() }}</td>
                    <td>{{ $category->show_as->label() }}</td>
                </tr>
            @empty
                <tr><td colspan="4" class="text-center text-muted">No categories yet — create your first one.</td></tr>
            @endforelse
        </tbody>
    </table>
</div>

<datalist id="groupOptions">
    @foreach ($groups as $group)
        <option value="{{ $group }}">
    @endforeach
</datalist>

{{-- New category modal --}}
<div class="modal fade" id="newModal" tabindex="-1" aria-hidden="true" data-bs-backdrop="static">
    <div class="modal-dialog modal-dialog-centered">
        <form class="modal-content" id="newForm">
            <div class="modal-header">
                <h5 class="modal-title">New Category</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="mb-3">
                    <label class="form-label fw-bold" for="newName">Name</label>
                    <input type="text" class="form-control" id="newName" name="name" maxlength="40" required>
                </div>
                <div class="mb-3">
                    <label class="form-label fw-bold" for="newGroup">Group</label>
                    <input type="text" class="form-control" id="newGroup" name="group_name" list="groupOptions" maxlength="40" required>
                </div>
                <div class="mb-3">
                    <label class="form-label fw-bold" for="newCashFlow">Cash Flow</label>
                    <select class="form-select" id="newCashFlow" name="cash_flow" required>
                        <option value="">Select Cash Flow</option>
                        @foreach (App\Enums\CashFlow::cases() as $cashFlow)
                            <option value="{{ $cashFlow->value }}">{{ $cashFlow->label() }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="mb-3">
                    <label class="form-label fw-bold" for="newShowAs">Type</label>
                    <select class="form-select" id="newShowAs" name="show_as" required>
                        <option value="">Select Type</option>
                        <option value="0">Fixed</option>
                        <option value="1">Variable</option>
                        <option value="2">Discretionary</option>
                    </select>
                </div>
                <div class="alert alert-danger d-none" id="newError" role="alert"></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary">Save</button>
            </div>
        </form>
    </div>
</div>

{{-- Edit category modal --}}
<div class="modal fade" id="editModal" tabindex="-1" aria-hidden="true" data-bs-backdrop="static">
    <div class="modal-dialog modal-dialog-centered">
        <form class="modal-content" id="editForm">
            <input type="hidden" name="id" id="editId">
            <div class="modal-header">
                <h5 class="modal-title">Edit Category</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="mb-3">
                    <label class="form-label fw-bold" for="editName">Name</label>
                    <input type="text" class="form-control" id="editName" name="name" maxlength="40" required>
                </div>
                <div class="mb-3">
                    <label class="form-label fw-bold" for="editGroup">Group</label>
                    <input type="text" class="form-control" id="editGroup" name="group_name" list="groupOptions" maxlength="40" required>
                </div>
                <div class="mb-3">
                    <label class="form-label fw-bold">Cash Flow</label>
                    <p class="form-control-plaintext" id="editCashFlow"></p>
                </div>
                <div class="mb-3">
                    <label class="form-label fw-bold" for="editShowAs">Type</label>
                    <select class="form-select" id="editShowAs" name="show_as" required>
                        <option value="0">Fixed</option>
                        <option value="1">Variable</option>
                        <option value="2">Discretionary</option>
                    </select>
                </div>
                <div class="alert alert-danger d-none" id="editError" role="alert"></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary">Save</button>
            </div>
        </form>
    </div>
</div>
@endsection

@push('scripts')
<script type="module" @cspNonce>
const showError = (el, message) => { el.textContent = message; el.classList.remove('d-none'); };

async function submitCategory(form, url, method, errorEl) {
    const body = Object.fromEntries(new FormData(form).entries());
    delete body.id;
    const button = form.querySelector('button[type="submit"]');
    button.disabled = true;
    try {
        await apiFetch(url, { method, body });
        location.reload();
    } catch (e) {
        showError(errorEl, e.message || 'Could not save the category.');
        button.disabled = false;
    }
}

document.getElementById('newForm').addEventListener('submit', (e) => {
    e.preventDefault();
    submitCategory(e.target, '{{ route('categories.store') }}', 'POST', document.getElementById('newError'));
});

document.getElementById('editForm').addEventListener('submit', (e) => {
    e.preventDefault();
    const id = document.getElementById('editId').value;
    submitCategory(e.target, `/categories/${id}`, 'PUT', document.getElementById('editError'));
});

document.getElementById('editModal').addEventListener('show.bs.modal', (e) => {
    const row = e.relatedTarget;
    document.getElementById('editId').value = row.dataset.id;
    document.getElementById('editName').value = row.dataset.name;
    document.getElementById('editGroup').value = row.dataset.group;
    document.getElementById('editCashFlow').textContent = row.dataset.cashflow;
    document.getElementById('editShowAs').value = row.dataset.showas;
    document.getElementById('editError').classList.add('d-none');
});
</script>
@endpush
