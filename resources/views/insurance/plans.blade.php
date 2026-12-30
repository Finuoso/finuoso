@extends('layouts.app')

@section('title', 'Finuoso: Insurance Policy Plans')

{{-- Matches its sibling tabs — see the note on the Overview. --}}
@section('main-class', 'container-fluid container-cards')

@section('content')
@include('insurance.partials._scenario-header')

<x-flash-errors />

@unless ($scenario)
    <div class="alert alert-info text-center">
        Plans can be built before any scenario exists, but one is needed to make a plan
        active and see coverage against a need &mdash; create one on the
        <a href="{{ route('insurance.scenarios.index') }}">Manage Scenarios</a> page.
    </div>
@endunless

{{-- No outer card: the per-plan cards below are the list, the debt advisor's
     Payoff plans arrangement applied here. A boundary card around a list whose
     rows are themselves cards doubled the chrome without marking a real
     section edge — the page title already says what the list is. --}}
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <h2 class="h5 mb-0">Coverage Plans</h2>
    <button type="button" class="btn btn-sm btn-primary" data-bs-toggle="modal" data-bs-target="#planModal" data-mode="new">New Plan</button>
</div>

<p class="text-muted small mb-3">
    What you hold, quotes you're weighing &mdash;
    @if ($scenario)
        one is active for this scenario.
    @else
        make one active once you have a scenario.
    @endif
</p>

{{-- The baseline, always first when there is a scenario: "no coverage" is a
     choice the user can make, not just what happens before they pick. It is
     the absence of a plan, so it carries no body and no policies — only the
     Active badge and the way to select it. --}}
@if ($scenario)
    <div class="card card-subordinate mb-3">
        <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
            <span>
                No coverage
                <span class="text-muted">&mdash; the baseline: what the gap looks like with nothing in force</span>
                @if ($scenario->policy_plan_id === null)
                    <span class="badge text-bg-primary ms-1">Active</span>
                @endif
            </span>
            @if ($scenario->policy_plan_id !== null)
                <form class="d-inline" method="post" autocomplete="off"
                      action="{{ route('insurance.scenarios.plan', $scenario) }}">
                    @csrf
                    <input type="hidden" name="policy_plan_id" value="">
                    <button type="submit" class="btn btn-sm btn-outline-success">Make active</button>
                </form>
            @endif
        </div>
    </div>
@endif

@if ($plans->isEmpty())
    <p class="text-muted text-center my-3 mb-0">
        Create a plan (e.g. &ldquo;Current coverage&rdquo;) and add the policies it holds.
    </p>
@endif

@foreach ($plans as $plan)
    <div @class(['card', 'card-subordinate', 'mb-3' => ! $loop->last])>
        <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
            <span>
                {{ $plan->name }}
                <x-note-badge :note="$plan->note"
                              edit="#editPlan{{ $plan->id }}"
                              :label="'note for '.$plan->name" />
                @if ($scenario && $scenario->policy_plan_id === $plan->id)
                    <span class="badge text-bg-primary ms-1">Active</span>
                @endif
                @if ($plan->scenarios->isNotEmpty())
                    <small class="text-muted">— active in {{ $plan->scenarios->pluck('name')->join(', ') }}</small>
                @endif
                <x-sort-restore :for="'policyTable'.$plan->id" class="ms-2" />
            </span>
            <span>
                {{-- Making a plan active is deliberate and scenario-scoped, which is
                     why it lives here rather than in a picker that silently repoints
                     the numbers as you browse. --}}
                @if ($scenario && $scenario->policy_plan_id !== $plan->id)
                    <form class="d-inline" method="post" autocomplete="off"
                          action="{{ route('insurance.scenarios.plan', $scenario) }}">
                        @csrf
                        <input type="hidden" name="policy_plan_id" value="{{ $plan->id }}">
                        <button type="submit" class="btn btn-sm btn-outline-success">Make active</button>
                    </form>
                @endif
                <button type="button" class="btn btn-sm btn-primary" data-bs-toggle="modal" data-bs-target="#policyModal"
                        data-mode="new" data-plan="{{ $plan->id }}"
                        aria-label="Add Policy" title="Add Policy"
                ><span class="d-none d-md-inline">Add Policy</span><x-icon-plus class="d-md-none" /></button>
                {{-- id so the plan's note popover can hand off to this button. --}}
                <button type="button" class="btn btn-sm btn-outline-primary" data-bs-toggle="modal" data-bs-target="#planModal"
                        id="editPlan{{ $plan->id }}"
                        data-mode="edit"
                        data-id="{{ $plan->id }}"
                        data-name="{{ $plan->name }}"
                        data-note="{{ $plan->note }}"
                        aria-label="Edit {{ $plan->name }}" title="Edit"
                ><span class="d-none d-md-inline">Edit</span><x-icon-pencil class="d-md-none" /></button>
                <form class="d-inline" method="post" action="{{ route('insurance.plans.destroy', $plan) }}"
                      data-confirm="Remove this plan and all of its policies? Scenarios comparing it fall back to no coverage.">
                    @csrf @method('DELETE')
                    <button type="submit" class="btn btn-sm btn-outline-danger"
                            aria-label="Remove {{ $plan->name }}" title="Remove"
                    ><span class="d-none d-md-inline">Remove</span><x-icon-trash class="d-md-none" /></button>
                </form>
            </span>
        </div>
        <div class="card-body p-0">
            @if ($plan->policies->isEmpty())
                <p class="text-muted text-center my-3">No policies in this plan yet.</p>
            @else
                <div class="table-responsive">
                    <table class="table table-hover mb-0 table-stack" id="policyTable{{ $plan->id }}" data-sortable>
                        <thead>
                            <tr>
                                <x-sort-th>Policy</x-sort-th>
                                <x-sort-th>Type</x-sort-th>
                                <x-sort-th>Insured</x-sort-th>
                                <x-sort-th type="number" class="text-end">Coverage</x-sort-th>
                                <x-sort-th type="number" class="text-end">Years</x-sort-th>
                                <x-sort-th type="number" class="text-end">Annual premium</x-sort-th>
                                <th></th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($plan->policies as $policy)
                                <tr>
                                    <td data-sort-value="{{ $policy->name }}">
                                        {{ $policy->name }}
                                        <x-note-badge :note="$policy->note"
                                                      edit="#editPolicy{{ $policy->id }}"
                                                      :label="'note for '.$policy->name" />
                                    </td>
                                    <td class="stack-half" data-label="Type">{{ $policy->type?->label() ?? 'Term' }}</td>
                                    <td class="stack-half" data-label="Insured">{{ $policy->insured?->name ?? '—' }}</td>
                                    <td class="text-end stack-half" data-label="Coverage" data-sort-value="{{ \App\Support\Money::plain($policy->coverage_amount) }}">
                                        <x-money :amount="$policy->coverage_amount" />
                                        @if ($policy->isWholeLife())
                                            @if ($policy->annual_increase_pct !== null && (float) $policy->annual_increase_pct > 0)
                                                <div><small class="text-muted">+{{ rtrim(rtrim($policy->annual_increase_pct, '0'), '.') }}%/yr</small></div>
                                            @endif
                                            @if ($policy->coverageIsStale(App\Support\UserClock::today()->year))
                                                <div>
                                                    <span class="badge text-bg-warning" title="Whole-life coverage is locked in annually — edit this policy and enter the amount from your latest statement.">
                                                        coverage as of {{ $policy->coverage_as_of_year }}
                                                    </span>
                                                </div>
                                            @endif
                                        @endif
                                    </td>
                                    <td class="text-end stack-half" data-label="Years" data-sort-value="{{ $policy->start_year }}">
                                        @if ($policy->end_year === null)
                                            {{ $policy->start_year }}&ndash;
                                        @else
                                            {{ $policy->start_year }}&ndash;{{ $policy->end_year }}
                                        @endif
                                    </td>
                                    <td class="text-end stack-half" data-label="Annual premium" data-sort-value="{{ $policy->annual_premium === null ? '' : \App\Support\Money::plain($policy->annual_premium) }}">
                                        @if ($policy->annual_premium !== null)
                                            <x-money :amount="$policy->annual_premium" />
                                        @else
                                            &mdash;
                                        @endif
                                    </td>
                                    <td class="text-end stack-actions">
                                        {{-- id so the policy's note popover can hand off here. --}}
                                        <button type="button" class="btn btn-sm btn-outline-primary"
                                                id="editPolicy{{ $policy->id }}"
                                                data-bs-toggle="modal" data-bs-target="#policyModal"
                                                data-mode="edit"
                                                data-id="{{ $policy->id }}"
                                                data-name="{{ $policy->name }}"
                                                data-insured="{{ $policy->insured_id }}"
                                                data-type="{{ $policy->type?->value ?? 'term' }}"
                                                data-coverage="{{ $policy->coverage_amount }}"
                                                data-start="{{ $policy->start_year }}"
                                                data-end="{{ $policy->end_year }}"
                                                data-increase="{{ $policy->annual_increase_pct }}"
                                                data-asof="{{ $policy->coverage_as_of_year }}"
                                                data-premium="{{ $policy->annual_premium }}"
                                                data-note="{{ $policy->note }}"
                                                aria-label="Edit {{ $policy->name }}" title="Edit"
                                        >Edit</button>
                                        <form class="d-inline" method="post" action="{{ route('insurance.policies.destroy', $policy) }}"
                                              data-confirm="Remove this policy?">
                                            @csrf @method('DELETE')
                                            <button type="submit" class="btn btn-sm btn-outline-danger"
                                                    aria-label="Remove {{ $policy->name }}" title="Remove"
                                            >Remove</button>
                                        </form>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                        <tfoot class="table-group-divider">
                            <tr class="table-secondary">
                                <td colspan="3">Total ({{ $plan->policies->count() }} {{ Str::plural('policy', $plan->policies->count()) }})</td>
                                <td class="text-end stack-half" data-label="Coverage"><x-money :amount="$plan->policies->sum('coverage_amount')" /></td>
                                <td></td>
                                <td class="text-end stack-half" data-label="Annual premium"><x-money :amount="$plan->policies->sum('annual_premium')" /></td>
                                <td></td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            @endif
        </div>
    </div>
@endforeach

{{-- Plan create/edit modal --}}
<div class="modal fade" id="planModal" tabindex="-1" aria-hidden="true" data-bs-backdrop="static">
    <div class="modal-dialog modal-dialog-centered">
        <form class="modal-content" method="post" data-modal-form autocomplete="off" id="planForm"
              action="{{ route('insurance.plans.store') }}">
            @csrf
            <input type="hidden" name="_method" id="planMethod" value="POST">
            {{-- Which scenario adopts this plan if it is the user's first. The
                 store URL stays scenario-free — modal-form.js posts the form's own
                 body, so the field rides along; update() never reads it. --}}
            @if ($scenario)
                <input type="hidden" name="scenario_id" value="{{ $scenario->id }}">
            @endif
            <div class="modal-header">
                <h5 class="modal-title" id="planModalTitle">New Plan</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="mb-3">
                    <label class="form-label fw-bold" for="planName">Name</label>
                    <input type="text" class="form-control" id="planName" name="name" maxlength="60"
                           placeholder="e.g. Current coverage" required>
                </div>
                <div class="mb-3">
                    <label class="form-label fw-bold" for="planNote">Note</label>
                    <textarea class="form-control" id="planNote" name="note" rows="3" maxlength="2000"></textarea>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary">Save</button>
            </div>
        </form>
    </div>
</div>

{{-- Policy create/edit modal --}}
<div class="modal fade" id="policyModal" tabindex="-1" aria-hidden="true" data-bs-backdrop="static">
    <div class="modal-dialog modal-dialog-centered">
        <form class="modal-content" method="post" data-modal-form autocomplete="off" id="policyForm">
            @csrf
            <input type="hidden" name="_method" id="policyMethod" value="POST">
            <div class="modal-header">
                <h5 class="modal-title" id="policyModalTitle">Add Policy</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="mb-3">
                    <label class="form-label fw-bold" for="policyName">Policy / carrier</label>
                    <input type="text" class="form-control" id="policyName" name="name" maxlength="60" required>
                </div>
                @include('insurance.partials._insured-picker', [
                    'id' => 'policyInsured',
                    'label' => 'Insured',
                ])
                <div class="mb-3">
                    <label class="form-label fw-bold" for="policyType">Policy type</label>
                    <select class="form-select" id="policyType" name="type">
                        @foreach (\App\Enums\InsurancePolicyType::cases() as $type)
                            <option value="{{ $type->value }}">{{ $type->label() }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="mb-3">
                    <label class="form-label fw-bold" for="policyCoverage"><span id="policyCoverageLabel">Coverage amount</span></label>
                    <div class="input-group"><span class="input-group-text">$</span>
                        <input type="text" inputmode="decimal" class="form-control money-input" id="policyCoverage" name="coverage_amount" required></div>
                    <div class="form-text d-none" id="policyCoverageHint">
                        Whole-life coverage is locked in by the carrier each year — re-enter the
                        policy's current amount annually and set the year it's from below.
                    </div>
                </div>
                <div class="row" id="policyWholeLifeFields">
                    <div class="col mb-3">
                        <label class="form-label fw-bold" for="policyAsOf">Coverage as of (year)</label>
                        <input type="number" class="form-control" id="policyAsOf" name="coverage_as_of_year" min="1900" max="2100">
                    </div>
                    <div class="col mb-3">
                        <label class="form-label fw-bold" for="policyIncrease">Expected annual increase</label>
                        <div class="input-group">
                            <input type="number" step="0.0001" min="0" max="100" class="form-control" id="policyIncrease" name="annual_increase_pct">
                            <span class="input-group-text">%</span>
                        </div>
                    </div>
                </div>
                <div class="row">
                    <div class="col mb-3">
                        <label class="form-label fw-bold" for="policyStart"><span id="policyStartLabel">Term starts</span></label>
                        <input type="number" class="form-control" id="policyStart" name="start_year" min="1900" max="2100" required>
                    </div>
                    <div class="col mb-3" id="policyEndField">
                        <label class="form-label fw-bold" for="policyEnd">Term ends</label>
                        <input type="number" class="form-control" id="policyEnd" name="end_year" min="1900" max="2100"
                               aria-describedby="policyEndHint">
                    </div>
                    <div class="col mb-3">
                        <label class="form-label fw-bold" for="policyPremium">Annual premium</label>
                        <div class="input-group"><span class="input-group-text">$</span>
                            <input type="text" inputmode="decimal" class="form-control money-input" id="policyPremium" name="annual_premium"></div>
                    </div>
                </div>
                <div class="form-text mt-n2 mb-3" id="policyEndHint">
                    Leave the end year blank for cover with no set end, such as group life through
                    work. It then counts for every year of the scenario; if it stops when you
                    retire, enter that year instead.
                </div>
                <div class="mb-3">
                    <label class="form-label fw-bold" for="policyNote">Note</label>
                    <textarea class="form-control" id="policyNote" name="note" rows="2" maxlength="2000"></textarea>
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
@include('insurance.partials._insured-picker-scripts')

const planStoreUrl = '{{ route('insurance.plans.store') }}';
document.getElementById('planModal')?.addEventListener('show.bs.modal', (e) => {
    const t = e.relatedTarget;
    const isEdit = t.dataset.mode === 'edit';
    document.getElementById('planModalTitle').textContent = isEdit ? 'Edit Plan' : 'New Plan';
    document.getElementById('planMethod').value = isEdit ? 'PUT' : 'POST';
    document.getElementById('planForm').action = isEdit ? `/insurance-policy-plans/${t.dataset.id}` : planStoreUrl;
    document.getElementById('planName').value = isEdit ? t.dataset.name : '';
    document.getElementById('planNote').value = isEdit ? t.dataset.note : '';
});

// Term policies have a fixed start–end window and level coverage; whole-life
// policies never end, and their coverage amount is a statement value locked
// in annually (entered with its year, projected forward by the increase rate).
function syncPolicyFields() {
    const wholeLife = document.getElementById('policyType').value === 'whole_life';
    document.getElementById('policyCoverageLabel').textContent =
        wholeLife ? 'Current coverage amount' : 'Coverage amount';
    document.getElementById('policyCoverageHint').classList.toggle('d-none', !wholeLife);
    document.getElementById('policyWholeLifeFields').classList.toggle('d-none', !wholeLife);
    document.getElementById('policyAsOf').required = wholeLife;
    document.getElementById('policyStartLabel').textContent = wholeLife ? 'Policy started' : 'Term starts';
    document.getElementById('policyEndField').classList.toggle('d-none', wholeLife);
    document.getElementById('policyEndHint').classList.toggle('d-none', wholeLife);
    // Optional for a term policy: blank is cover with no set end (group life
    // through work), which the controller stores as a null end year.
    document.getElementById('policyEnd').disabled = wholeLife;
}
document.getElementById('policyType')?.addEventListener('change', syncPolicyFields);

document.getElementById('policyModal')?.addEventListener('show.bs.modal', (e) => {
    const t = e.relatedTarget;
    const isEdit = t.dataset.mode === 'edit';
    document.getElementById('policyModalTitle').textContent = isEdit ? 'Edit Policy' : 'Add Policy';
    document.getElementById('policyMethod').value = isEdit ? 'PUT' : 'POST';
    document.getElementById('policyForm').action = isEdit
        ? `/insurance-policies/${t.dataset.id}`
        : `/insurance-policy-plans/${t.dataset.plan}/policies`;
    document.getElementById('policyName').value = isEdit ? t.dataset.name : '';
    document.getElementById('policyInsured').value = isEdit ? t.dataset.insured : '';
    document.getElementById('policyType').value = isEdit ? t.dataset.type : 'term';
    document.getElementById('policyCoverage').value = isEdit ? t.dataset.coverage : '';
    document.getElementById('policyStart').value = isEdit ? t.dataset.start : '{{ App\Support\UserClock::today()->year }}';
    document.getElementById('policyEnd').value = isEdit ? (t.dataset.end || '') : '{{ App\Support\UserClock::today()->year + 20 }}';
    document.getElementById('policyIncrease').value = isEdit ? t.dataset.increase : '';
    document.getElementById('policyAsOf').value = isEdit ? (t.dataset.asof || '{{ App\Support\UserClock::today()->year }}') : '{{ App\Support\UserClock::today()->year }}';
    document.getElementById('policyPremium').value = isEdit ? t.dataset.premium : '';
    document.getElementById('policyNote').value = isEdit ? t.dataset.note : '';
    syncPolicyFields();
});
</script>
@endpush
