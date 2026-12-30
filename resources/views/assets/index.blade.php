@extends('layouts.app')

@section('title', 'Finuoso: Assets')

@section('content')
{{--
    What a household owns beyond its accounts. Reached from the net worth
    widget and from a secured debt's row; the debt modal can create one too.
    The lead says what these figures are *for* — net worth, and nothing else —
    because the one misreading worth heading off is that a house is money the
    debt advisor could spend. See the asset rule in docs/asset-rules.md.
--}}
<x-page-header
    title="Assets"
    lead="What you own beyond your accounts, such as a home or a car. These count toward your net worth and nothing else." />

<x-flash-errors />

<div class="card mb-4">
    <div class="card-header section-head">
        Assets
        <x-sort-restore for="assetsTable" />
        <button type="button" class="btn btn-sm btn-primary" data-bs-toggle="modal" data-bs-target="#assetModal" data-mode="new">Add Asset</button>
    </div>
    <div class="card-body p-0">
        @if ($assets->isEmpty())
            <p class="text-muted text-center my-3">No assets yet. Add your home or car so your net worth counts what
                your loans paid for, not only what you still owe on them.</p>
        @else
            <div class="table-responsive">
                <table class="table table-hover mb-0 align-middle table-stack" id="assetsTable" data-sortable>
                    <thead>
                        <tr>
                            <x-sort-th>Name</x-sort-th>
                            <x-sort-th>Kind</x-sort-th>
                            <x-sort-th type="number" class="text-end">Value</x-sort-th>
                            <th>Paid for by</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($assets as $asset)
                            <tr>
                                <td>{{ $asset->name }}</td>
                                <td class="stack-half" data-label="Kind">{{ $asset->kind->label() }}</td>
                                <td class="text-end stack-half" data-label="Value" data-sort-value="{{ $asset->value }}">
                                    <x-money :amount="$asset->value" />
                                    <div class="small text-muted">as of {{ $asset->valued_on->format('M Y') }}</div>
                                </td>
                                <td data-label="Paid for by">
                                    @forelse ($asset->debts as $debt)
                                        <div>
                                            {{ $debt->name }}
                                            @if ($debt->isClosed())
                                                <span class="badge text-bg-success ms-1">Paid off</span>
                                            @endif
                                        </div>
                                    @empty
                                        <span class="text-muted">—</span>
                                    @endforelse
                                </td>
                                <td class="text-end stack-actions">
                                    <button type="button" class="btn btn-sm btn-outline-primary"
                                            data-bs-toggle="modal" data-bs-target="#assetModal"
                                            data-mode="edit"
                                            data-id="{{ $asset->id }}"
                                            data-name="{{ $asset->name }}"
                                            data-kind="{{ $asset->kind->value }}"
                                            data-value="{{ $asset->value }}"
                                            data-valued-on="{{ $asset->valued_on->format('M j, Y') }}">Edit</button>
                                    <form class="d-inline" method="post" action="{{ route('assets.destroy', $asset) }}"
                                          data-confirm="{{ $asset->debts->isEmpty() ? 'Remove this asset?' : 'Remove this asset? The loans that name it stay as they are.' }}">
                                        @csrf @method('DELETE')
                                        <button type="submit" class="btn btn-sm btn-outline-danger">Remove</button>
                                    </form>
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                    <tfoot>
                        <tr class="fw-bold">
                            <td colspan="2">Total</td>
                            <td class="text-end"><x-money :amount="$assets->sum(fn ($asset) => (float) $asset->value)" /></td>
                            <td colspan="2"></td>
                        </tr>
                    </tfoot>
                </table>
            </div>
        @endif
    </div>
</div>

<div class="modal fade" id="assetModal" tabindex="-1" aria-hidden="true" data-bs-backdrop="static">
    <div class="modal-dialog modal-dialog-centered">
        <form class="modal-content" method="post" data-modal-form id="assetForm" action="{{ route('assets.store') }}">
            @csrf
            <input type="hidden" name="_method" id="assetMethod" value="POST">
            <div class="modal-header">
                <h5 class="modal-title" id="assetModalTitle">Add Asset</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="mb-3">
                    <label class="form-label fw-bold" for="assetName">Name</label>
                    <input type="text" class="form-control" id="assetName" name="name" maxlength="60" required>
                </div>
                <div class="mb-3">
                    <label class="form-label fw-bold" for="assetKind">Kind</label>
                    <select class="form-select" id="assetKind" name="kind" required>
                        @foreach (\App\Enums\AssetKind::cases() as $kind)
                            <option value="{{ $kind->value }}">{{ $kind->label() }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="mb-0">
                    <label class="form-label fw-bold" for="assetValue">What it's worth</label>
                    <div class="input-group"><span class="input-group-text">$</span>
                        <input type="text" inputmode="decimal" class="form-control money-input" id="assetValue" name="value" required></div>
                    <div class="form-text" id="assetValueHint">A rough figure is fine: what you could sell it for, or
                        what you paid if you're not sure.</div>
                </div>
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
const roughHint = document.getElementById('assetValueHint').textContent;

document.getElementById('assetModal').addEventListener('show.bs.modal', (e) => {
    const trigger = e.relatedTarget;
    const isEdit = trigger.dataset.mode === 'edit';
    document.getElementById('assetModalTitle').textContent = isEdit ? 'Edit Asset' : 'Add Asset';
    document.getElementById('assetMethod').value = isEdit ? 'PUT' : 'POST';
    document.getElementById('assetForm').action = isEdit ? `/assets/${trigger.dataset.id}` : '{{ route('assets.store') }}';
    document.getElementById('assetName').value = isEdit ? trigger.dataset.name : '';
    document.getElementById('assetKind').value = isEdit ? trigger.dataset.kind : '{{ \App\Enums\AssetKind::Home->value }}';
    document.getElementById('assetValue').value = isEdit ? trigger.dataset.value : '';
    document.getElementById('assetValueHint').textContent = isEdit
        ? `Last set on ${trigger.dataset.valuedOn}. Change it and that date moves to today.`
        : roughHint;
});
</script>
@endpush
