@extends('layouts.app')

@section('title', 'Finuoso: Accounts')

@section('content')
<x-page-header
    title="Accounts"
    lead="The bank, card, and cash accounts behind your transaction ledgers" />

<x-flash-errors />

<div class="card mb-4">
    <div class="card-header d-flex justify-content-between align-items-center">
        Accounts
        <button type="button" class="btn btn-sm btn-primary" data-bs-toggle="modal" data-bs-target="#accountModal" data-mode="new">Add Account</button>
    </div>
    <div class="card-body p-0">
        @if ($accounts->isEmpty())
            <p class="text-muted text-center my-3">No accounts yet — add one to start a transaction ledger.</p>
        @else
            <div class="table-responsive">
                <table class="table table-hover mb-0 align-middle table-stack">
                    <thead>
                        <tr>
                            <th>Name</th>
                            <th>Type</th>
                            <th>Institution</th>
                            <th class="text-end">Balance</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($accounts as $account)
                            <tr>
                                <td>
                                    <a href="{{ route('ledger.index', $account) }}">{{ $account->name }}</a>
                                    @unless ($account->active)
                                        <span class="badge text-bg-secondary ms-1">Closed</span>
                                    @endunless
                                </td>
                                <td class="stack-half" data-label="Type">{{ $account->type->label() }}</td>
                                <td class="stack-half" data-label="Institution">{{ $account->institution ?? '—' }}</td>
                                <td class="text-end" data-label="Balance">
                                    <x-money :amount="(float) $account->starting_balance + (float) ($account->transactions_sum_amount ?? 0)" />
                                </td>
                                <td class="text-end stack-actions">
                                    <a class="btn btn-sm btn-outline-secondary" href="{{ route('ledger.index', $account) }}">Ledger</a>
                                    <a class="btn btn-sm btn-outline-secondary" href="{{ route('import.create', $account) }}">Import</a>
                                    <button type="button" class="btn btn-sm btn-outline-primary"
                                            data-bs-toggle="modal" data-bs-target="#accountModal"
                                            data-mode="edit"
                                            data-id="{{ $account->id }}"
                                            data-name="{{ $account->name }}"
                                            data-type="{{ $account->type->value }}"
                                            data-institution="{{ $account->institution }}"
                                            data-starting-balance="{{ $account->starting_balance }}"
                                            data-started-on="{{ $account->started_on->toDateString() }}"
                                            data-active="{{ $account->active ? '1' : '' }}"
                                            data-show-in-menu="{{ $account->show_in_menu ? '1' : '' }}">Edit</button>
                                    <button type="button" class="btn btn-sm btn-outline-danger"
                                            data-bs-toggle="modal" data-bs-target="#accountDeleteModal"
                                            data-id="{{ $account->id }}"
                                            data-name="{{ $account->name }}"
                                            data-active="{{ $account->active ? '1' : '' }}"
                                            data-transactions="{{ $account->transactions_count }}">Delete</button>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    </div>
</div>

@if ($bankSync['enabled'])
    @include('accounts.partials.bank-connections')
@endif

{{-- Account create/edit modal --}}
<div class="modal fade" id="accountModal" tabindex="-1" aria-hidden="true" data-bs-backdrop="static">
    <div class="modal-dialog modal-dialog-centered">
        <form class="modal-content" method="post" data-modal-form id="accountForm" action="{{ route('accounts.store') }}">
            @csrf
            <input type="hidden" name="_method" id="accountMethod" value="POST">
            <div class="modal-header">
                <h5 class="modal-title" id="accountModalTitle">Add Account</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="mb-3">
                    <label class="form-label fw-bold" for="accountName">Name</label>
                    <input type="text" class="form-control" id="accountName" name="name" maxlength="60" required>
                </div>
                <div class="row g-2 mb-3">
                    <div class="col-6">
                        <label class="form-label fw-bold" for="accountType">Type</label>
                        <select class="form-select" id="accountType" name="type" required>
                            @foreach (\App\Enums\AccountType::cases() as $type)
                                <option value="{{ $type->value }}">{{ $type->label() }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-6">
                        <label class="form-label fw-bold" for="accountInstitution">Institution
                            <span class="text-muted fw-normal">(optional)</span></label>
                        <input type="text" class="form-control" id="accountInstitution" name="institution" maxlength="60">
                    </div>
                </div>
                <div class="row g-2 mb-3">
                    <div class="col-6">
                        <label class="form-label fw-bold" for="accountStartingBalance" id="accountStartingBalanceLabel">Starting balance</label>
                        <div class="input-group"><span class="input-group-text">$</span>
                            <input type="text" inputmode="decimal" class="form-control money-input" id="accountStartingBalance" name="starting_balance" required></div>
                    </div>
                    <div class="col-6">
                        <label class="form-label fw-bold" for="accountStartedOn">As of</label>
                        <input type="date" class="form-control" id="accountStartedOn" name="started_on" required>
                    </div>
                    {{-- Full-width so the hint reads as one line under both fields it describes. --}}
                    <div class="col-12">
                        <div class="form-text mt-1" id="accountStartingBalanceHint">The balance on that date; the ledger builds from here.</div>
                    </div>
                </div>
                <div class="row g-2">
                    <div class="col-6">
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" id="accountActive" name="active" value="1" checked>
                            <label class="form-check-label" for="accountActive">Active</label>
                        </div>
                    </div>
                    <div class="col-6">
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" id="accountShowInMenu" name="show_in_menu" value="1" checked>
                            <label class="form-check-label" for="accountShowInMenu">Show in menu</label>
                        </div>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary">Save</button>
            </div>
        </form>
    </div>
</div>
{{-- Account close/delete confirmation modal --}}
<div class="modal fade" id="accountDeleteModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="deleteModalTitle">Close or delete account?</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <p id="deleteModalCloseInfo"><strong>Mark closed</strong> keeps
                    <span class="deleteModalName fw-bold"></span> and
                    <span class="deleteModalCount"></span> in place for history and reports.
                    The account is labeled Closed and drops out of the ledger switcher and
                    transfer pickers. You can reopen it later from Edit.</p>
                <p class="mb-0"><strong>Delete permanently</strong> removes
                    <span class="deleteModalName fw-bold"></span> and
                    <span class="deleteModalCount"></span> from its ledger.
                    This cannot be undone.</p>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary me-auto" data-bs-dismiss="modal">Cancel</button>
                <form class="d-inline" method="post" id="accountCloseForm">
                    @csrf @method('PUT')
                    <button type="submit" class="btn btn-primary">Mark Closed</button>
                </form>
                <form class="d-inline" method="post" id="accountDeleteForm">
                    @csrf @method('DELETE')
                    <button type="submit" class="btn btn-outline-danger">Delete Permanently</button>
                </form>
            </div>
        </div>
    </div>
</div>
@endsection

@push('scripts')
<script type="module" @cspNonce>
// AccountType::CreditCard->value — the only type this app treats as unambiguously a
// liability (see AccountType::canBeAsset()). Its starting balance is stored the same
// negative-means-owed way as every other account, but people picture "how much I owe"
// as a positive number, so this field displays and accepts the negated figure for that
// one type and flips it back immediately before the form's submit reaches modal-form.js.
const CREDIT_CARD_TYPE = '2';
const isCreditCard = (typeValue) => typeValue === CREDIT_CARD_TYPE;
let startingBalanceIsFlipped = false;

function negate(value) {
    const n = parseFloat(value);
    return Number.isFinite(n) ? (-n).toFixed(2) : value;
}

function applyBalanceMode(creditCard) {
    document.getElementById('accountStartingBalanceLabel').textContent = creditCard ? 'Amount owed' : 'Starting balance';
    document.getElementById('accountStartingBalanceHint').textContent = creditCard
        ? 'What you owed on that date; enter it as negative if you had a credit balance instead.'
        : 'The balance on that date; the ledger builds from here.';
    startingBalanceIsFlipped = creditCard;
}

document.getElementById('accountModal').addEventListener('show.bs.modal', (e) => {
    const trigger = e.relatedTarget;
    const isEdit = trigger.dataset.mode === 'edit';
    const creditCard = isEdit && isCreditCard(trigger.dataset.type);
    document.getElementById('accountModalTitle').textContent = isEdit ? 'Edit Account' : 'Add Account';
    document.getElementById('accountMethod').value = isEdit ? 'PUT' : 'POST';
    document.getElementById('accountForm').action = isEdit ? `/accounts/${trigger.dataset.id}` : '{{ route('accounts.store') }}';
    document.getElementById('accountName').value = isEdit ? trigger.dataset.name : '';
    document.getElementById('accountType').value = isEdit ? trigger.dataset.type : '0';
    document.getElementById('accountInstitution').value = isEdit ? (trigger.dataset.institution || '') : '';
    document.getElementById('accountStartingBalance').value = isEdit
        ? (creditCard ? negate(trigger.dataset.startingBalance) : trigger.dataset.startingBalance)
        : '';
    document.getElementById('accountStartedOn').value = isEdit ? trigger.dataset.startedOn : new Date().toLocaleDateString('en-CA');
    document.getElementById('accountActive').checked = isEdit ? trigger.dataset.active === '1' : true;
    document.getElementById('accountShowInMenu').checked = isEdit ? trigger.dataset.showInMenu === '1' : true;
    applyBalanceMode(creditCard);
});

document.getElementById('accountType').addEventListener('change', (e) => {
    const creditCard = isCreditCard(e.target.value);
    if (creditCard !== startingBalanceIsFlipped) {
        const field = document.getElementById('accountStartingBalance');
        if (field.value.trim() !== '') field.value = negate(field.value);
    }
    applyBalanceMode(creditCard);
});

// Bound directly on the form, not delegated from document like modal-form.js's own
// listener — a listener on the target fires during the bubble phase before one on
// document, so this runs first and modal-form.js reads the already-flipped-back value.
document.getElementById('accountForm').addEventListener('submit', () => {
    if (isCreditCard(document.getElementById('accountType').value)) {
        const field = document.getElementById('accountStartingBalance');
        if (field.value.trim() !== '') field.value = negate(field.value);
    }
});

document.getElementById('accountDeleteModal').addEventListener('show.bs.modal', (e) => {
    const trigger = e.relatedTarget;
    const isOpen = trigger.dataset.active === '1';
    const count = parseInt(trigger.dataset.transactions, 10) || 0;
    const countText = count === 1 ? 'its 1 transaction' : `its ${count} transactions`;
    document.getElementById('deleteModalTitle').textContent =
        isOpen ? 'Close or delete account?' : 'Delete closed account?';
    document.querySelectorAll('#accountDeleteModal .deleteModalName').forEach((el) => el.textContent = trigger.dataset.name);
    document.querySelectorAll('#accountDeleteModal .deleteModalCount').forEach((el) => el.textContent = countText);
    document.getElementById('deleteModalCloseInfo').classList.toggle('d-none', !isOpen);
    document.getElementById('accountCloseForm').classList.toggle('d-none', !isOpen);
    document.getElementById('accountCloseForm').action = `/accounts/${trigger.dataset.id}/close`;
    document.getElementById('accountDeleteForm').action = `/accounts/${trigger.dataset.id}`;
});
</script>
@endpush
