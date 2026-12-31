@extends('layouts.app')

@section('title', 'Finuoso: Settings — Import Memory')

@section('content')
    <x-settings-layout title="Import Memory">
        <div class="card mb-4">
            <div class="card-header">Remembered Mappings</div>
            <div class="card-body">
                <p class="text-body-secondary mb-0">
                    When an import finds a name it can't match to one of your categories, choosing a
                    category for it is remembered here — the next file using that name resolves
                    automatically. <strong>From a file</strong> is a name a bank or another app
                    wrote; <strong>Merchant category</strong> is one of the labels Finuoso's own
                    merchant data answers in. Forgetting one just means the next import will ask
                    again.
                </p>
                @if ($aliases->isEmpty())
                    <div class="alert alert-info text-center mt-3 mb-0">
                        No remembered mappings yet — these appear the first time you resolve an
                        unmatched name during a CSV import.
                    </div>
                @endif
            </div>
            @if ($aliases->isNotEmpty())
                <div class="table-responsive">
                    <table class="table table-sm mb-0 align-middle">
                        <thead>
                            <tr>
                                <th scope="col">Name</th>
                                <th scope="col">Resolves to</th>
                                <th scope="col">Source</th>
                                <th scope="col" class="text-end">Forget</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($aliases as $alias)
                                <tr>
                                    <td>{{ $alias->alias }}</td>
                                    <td>{{ $alias->category?->name ?? '—' }}</td>
                                    <td class="text-body-secondary">{{ $alias->source?->label() ?? '—' }}</td>
                                    <td class="text-end">
                                        <button type="button" class="btn btn-sm btn-outline-secondary me-1"
                                                data-bs-toggle="modal" data-bs-target="#aliasEditModal"
                                                data-id="{{ $alias->id }}" data-alias="{{ $alias->alias }}"
                                                data-category="{{ $alias->category_id }}"
                                                aria-label="Edit {{ $alias->alias }}">Edit</button>
                                        <form method="post" action="{{ route('category-aliases.destroy', $alias) }}"
                                              class="d-inline">
                                            @csrf
                                            @method('DELETE')
                                            <button type="submit" class="btn btn-sm btn-outline-danger"
                                                    aria-label="Forget {{ $alias->alias }}">&times;</button>
                                        </form>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
            <div class="card-footer text-body-secondary small">
                Merchant categories come from a bundled table of
                {{ number_format($merchantCount) }} common merchants, and are mapped on the import
                preview when a file turns one up. {{ $merchantSource }}
                Last reviewed {{ $merchantAsOf }}.
            </div>
        </div>

        @if ($aliases->isNotEmpty())
            <div class="modal fade" id="aliasEditModal" tabindex="-1" aria-hidden="true">
                <div class="modal-dialog modal-dialog-centered">
                    <form class="modal-content" method="post" data-modal-form id="aliasEditForm" action="">
                        @csrf
                        @method('PUT')
                        <div class="modal-header">
                            <h5 class="modal-title">Edit Import Mapping</h5>
                            <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                        </div>
                        <div class="modal-body">
                            <p class="mb-1 text-body-secondary">Name</p>
                            <p class="fw-bold" id="aliasEditName"></p>
                            <label class="form-label fw-bold" for="aliasEditCategory">Resolves to</label>
                            <select data-category-picker class="form-select" id="aliasEditCategory" name="category_id" required>
                                <x-category-options :categories="$categories" />
                            </select>
                        </div>
                        <div class="modal-footer">
                            <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                            <button type="submit" class="btn btn-primary">OK</button>
                        </div>
                    </form>
                </div>
            </div>
        @endif

        {{-- The shape half of import memory, beside the name half above. Absent
             entirely when Accounts is off — the controller scopes the query
             through Account::visible(), so the rows survive and come back with
             the ledger rather than being listed against accounts the user has
             hidden. --}}
        @if ($layouts->isNotEmpty())
            <div class="card mb-4">
                <div class="card-header">Saved File Layouts</div>
                <div class="card-body">
                    <p class="text-body-secondary mb-0">
                        When you import a bank file, the columns you map it through are remembered
                        for that account and that set of headings — the next file with the same
                        headings arrives already mapped. Change the columns on the preview to
                        replace one, or forget it here to be asked from scratch.
                    </p>
                </div>
                <div class="table-responsive">
                    <table class="table table-sm mb-0 align-middle table-stack">
                        <thead>
                            <tr>
                                <th scope="col">Account</th>
                                <th scope="col">Headings in the file</th>
                                <th scope="col">Columns</th>
                                <th scope="col" class="text-end">Forget</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($layouts as $layout)
                                <tr>
                                    <td>{{ $layout->account?->name ?? '—' }}</td>
                                    <td class="text-body-secondary small" data-label="Headings in the file">{{ implode(', ', $layout->headers) }}</td>
                                    <td class="small" data-label="Columns">
                                        @foreach ($layout->columnLabels() as $field => $header)
                                            <span class="text-nowrap">{{ $field }}
                                                <span class="text-body-secondary">←</span>
                                                {{ $header }}</span>@if (! $loop->last), @endif
                                        @endforeach
                                        @if (! empty($layout->mapping['flip']))
                                            <span class="badge text-bg-secondary ms-1">signs flipped</span>
                                        @endif
                                    </td>
                                    <td class="text-end stack-actions">
                                        <form method="post" action="{{ route('import-layouts.destroy', $layout) }}">
                                            @csrf
                                            @method('DELETE')
                                            <button type="submit" class="btn btn-sm btn-outline-danger"
                                                    aria-label="Forget the layout for {{ $layout->account?->name }}">&times;</button>
                                        </form>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        @endif

        {{-- Suggestions the reader has refused from a ledger's review. Listed so a
             refusal can be taken back; nothing is authored here. --}}
        @if ($dismissals->isNotEmpty())
            <div class="card mb-4">
                <div class="card-header">Dismissed Suggestions</div>
                <div class="card-body">
                    <p class="text-body-secondary mb-0">
                        Things you chose <strong>Never</strong> for in a ledger's category review. A
                        <em>suggestion</em> refused is a category Finuoso will not suggest for that
                        payee again, from a bank sync or an imported file; a <em>rule</em> refused is
                        a payee rule it will not offer to make again. Forget one to let it come back.
                    </p>
                </div>
                <div class="table-responsive">
                    <table class="table table-sm mb-0 align-middle">
                        <thead>
                            <tr>
                                <th scope="col">Payee</th>
                                <th scope="col">Category</th>
                                <th scope="col">Refused</th>
                                <th scope="col" class="text-end">Forget</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($dismissals as $dismissal)
                                <tr>
                                    <td class="text-break">{{ $dismissal->payee }}</td>
                                    <td>{{ $dismissal->category?->name ?? '—' }}</td>
                                    <td>{{ $dismissal->kind === \App\Models\DismissedSuggestion::KIND_RULE ? 'As a rule' : 'As a suggestion' }}</td>
                                    <td class="text-end">
                                        <form method="post" action="{{ route('dismissed-suggestions.destroy', $dismissal) }}">
                                            @csrf
                                            @method('DELETE')
                                            <button type="submit" class="btn btn-sm btn-outline-danger"
                                                    aria-label="Forget the dismissed suggestion for {{ $dismissal->payee }}">&times;</button>
                                        </form>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        @endif

        {{-- Never in a ledger's card-payment review, or an unlinked payment. --}}
        @if ($refusedPairs->isNotEmpty())
            <div class="card mb-4">
                <div class="card-header">Payments Kept Separate</div>
                <div class="card-body">
                    <p class="text-body-secondary mb-0">
                        Transactions you unlinked, or said were not the same card payment. Forget one
                        to let Finuoso offer to link the two again.
                    </p>
                </div>
                <div class="table-responsive">
                    <table class="table table-sm mb-0 align-middle">
                        <thead>
                            <tr>
                                <th scope="col">From</th>
                                <th scope="col">To</th>
                                <th scope="col" class="text-end">Amount</th>
                                <th scope="col" class="text-end">Forget</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($refusedPairs as $pair)
                                <tr>
                                    @foreach ([$pair->out, $pair->in] as $side)
                                        <td class="text-break">{{ $side->payee }}
                                            <div class="small text-body-secondary">{{ $side->account->name }}, {{ $side->date->format('M j, Y') }}</div></td>
                                    @endforeach
                                    <td class="text-end"><x-money :amount="$pair->in->amount" /></td>
                                    <td class="text-end">
                                        <form method="post" action="{{ route('refused-transfer-pairs.destroy', $pair) }}">
                                            @csrf
                                            @method('DELETE')
                                            <button type="submit" class="btn btn-sm btn-outline-danger"
                                                    aria-label="Forget the pair {{ $pair->out->payee }} and {{ $pair->in->payee }}">&times;</button>
                                        </form>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        @endif

        {{-- Turned down on the bills page (the bill-suggestion rule in
             docs/bills-rules.md). --}}
        @if ($refusedBills->isNotEmpty())
            <div class="card mb-4">
                <div class="card-header">Bills Not Suggested</div>
                <div class="card-body">
                    <p class="text-body-secondary mb-0">
                        Repeating charges and paychecks you turned down on the Bills page. Forget one to
                        let Finuoso suggest it again.
                    </p>
                </div>
                <div class="table-responsive">
                    <table class="table table-sm mb-0 align-middle">
                        <thead>
                            <tr>
                                <th scope="col">Name</th>
                                <th scope="col">How often</th>
                                <th scope="col">Turned down</th>
                                <th scope="col" class="text-end">Forget</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($refusedBills as $refusal)
                                <tr>
                                    <td class="text-break">{{ $refusal->name }}</td>
                                    <td>{{ ucfirst($refusal->frequency->label()) }}</td>
                                    <td>{{ $refusal->until ? 'Until '.$refusal->until->format('M j, Y') : 'For good' }}</td>
                                    <td class="text-end">
                                        <form method="post" action="{{ route('refused-bill-suggestions.destroy', $refusal) }}">
                                            @csrf
                                            @method('DELETE')
                                            <button type="submit" class="btn btn-sm btn-outline-danger"
                                                    aria-label="Forget turning down {{ $refusal->name }}">&times;</button>
                                        </form>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
        @endif

        <div class="card mb-4">
            <div class="card-header section-head">
                <span>Categorization Rules</span>
                <button type="button" class="btn btn-sm btn-primary" data-bs-toggle="modal"
                        data-bs-target="#ruleModal" aria-label="Add Rule">Add Rule</button>
            </div>
            <div class="card-body">
                <p class="text-body-secondary mb-0">
                    A rule categorizes a transaction by what its payee or memo contains — useful
                    for a file with no category column of its own, or one whose category names
                    aren't worth trusting. A rule is tried after the file's own category (when it
                    has one and it resolves), in the order listed here; the first match wins.
                </p>
                @if ($rules->isEmpty())
                    <div class="alert alert-info text-center mt-3 mb-0">
                        No categorization rules yet — add one to auto-categorize imports by payee
                        or memo.
                    </div>
                @endif
            </div>
            @if ($rules->isNotEmpty())
                <div class="table-responsive">
                    <table class="table table-sm mb-0 align-middle" id="categoryRuleTable">
                        <thead>
                            <tr>
                                <th scope="col" class="position-relative"><span class="visually-hidden">Order</span></th>
                                <th scope="col">Pattern</th>
                                <th scope="col">Matches</th>
                                <th scope="col">Resolves to</th>
                                <th scope="col" class="text-end">Actions</th>
                            </tr>
                        </thead>
                        <tbody data-reorder-url="{{ route('category-rules.order') }}">
                            @foreach ($rules as $rule)
                                <tr data-reorder-id="{{ $rule->id }}">
                                    <td class="drag-cell"><x-drag-handle :label="'the rule for '.$rule->pattern" /></td>
                                    <td>{{ $rule->pattern }}</td>
                                    <td>{{ $rule->match_field->label() }}</td>
                                    <td>{{ $rule->category?->name ?? '—' }}</td>
                                    <td class="text-end">
                                        <button type="button" class="btn btn-sm btn-outline-secondary me-1"
                                                data-bs-toggle="modal" data-bs-target="#ruleModal"
                                                data-id="{{ $rule->id }}" data-pattern="{{ $rule->pattern }}"
                                                data-field="{{ $rule->match_field->value }}"
                                                data-category="{{ $rule->category_id }}"
                                                aria-label="Edit rule for {{ $rule->pattern }}">Edit</button>
                                        <form method="post" action="{{ route('category-rules.destroy', $rule) }}"
                                              class="d-inline">
                                            @csrf
                                            @method('DELETE')
                                            <button type="submit" class="btn btn-sm btn-outline-danger"
                                                    aria-label="Delete rule for {{ $rule->pattern }}">&times;</button>
                                        </form>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endif
        </div>

        <div class="modal fade" id="ruleModal" tabindex="-1" aria-hidden="true" data-bs-backdrop="static">
            <div class="modal-dialog modal-dialog-centered">
                <form class="modal-content" method="post" data-modal-form id="ruleForm"
                      action="{{ route('category-rules.store') }}">
                    @csrf
                    <input type="hidden" name="_method" id="ruleMethodField" value="PUT" disabled>
                    <div class="modal-header">
                        <h5 class="modal-title" id="ruleModalTitle">Add Rule</h5>
                        <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                    </div>
                    <div class="modal-body">
                        <div class="mb-3">
                            <label class="form-label fw-bold" for="rulePattern">Pattern</label>
                            <input type="text" class="form-control" id="rulePattern" name="pattern"
                                   maxlength="100" required>
                            <div class="form-text">Text to look for, case-insensitive — e.g. "AMAZON".</div>
                        </div>
                        <div class="mb-3">
                            <label class="form-label fw-bold" for="ruleMatchField">Matches</label>
                            <select class="form-select" id="ruleMatchField" name="match_field" required>
                                @foreach ($matchFields as $field)
                                    <option value="{{ $field->value }}">{{ $field->label() }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="mb-3">
                            <label class="form-label fw-bold" for="ruleCategory">Resolves to</label>
                            <select data-category-picker class="form-select" id="ruleCategory" name="category_id" required>
                                <option value="">Select Category</option>
                                <x-category-options :categories="$categories" />
                            </select>
                        </div>
                    </div>
                    <div class="modal-footer">
                        <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                        <button type="submit" class="btn btn-primary">Save</button>
                    </div>
                </form>
            </div>
        </div>
    </x-settings-layout>
@endsection

@push('scripts')
<script type="module" @cspNonce>
document.getElementById('aliasEditModal')?.addEventListener('show.bs.modal', (e) => {
    const trigger = e.relatedTarget;
    document.getElementById('aliasEditForm').action = `/category-aliases/${trigger.dataset.id}`;
    document.getElementById('aliasEditName').textContent = trigger.dataset.alias;
    document.getElementById('aliasEditCategory').value = trigger.dataset.category;
});

const ruleModal = document.getElementById('ruleModal');
const ruleForm = document.getElementById('ruleForm');
const ruleMethodField = document.getElementById('ruleMethodField');
const storeUrl = ruleForm.action;

ruleModal.addEventListener('show.bs.modal', (e) => {
    const trigger = e.relatedTarget;
    const editing = trigger?.dataset.id;

    document.getElementById('ruleModalTitle').textContent = editing ? 'Edit Rule' : 'Add Rule';
    ruleForm.action = editing ? `/category-rules/${trigger.dataset.id}` : storeUrl;
    ruleMethodField.disabled = !editing;
    document.getElementById('rulePattern').value = editing ? trigger.dataset.pattern : '';
    document.getElementById('ruleMatchField').value = editing ? trigger.dataset.field : 'either';
    document.getElementById('ruleCategory').value = editing ? trigger.dataset.category : '';
});
</script>
@endpush
