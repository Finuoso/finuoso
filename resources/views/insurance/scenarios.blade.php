@extends('layouts.app')

@section('title', 'Finuoso: Insurance Scenarios')

@section('content')
{{-- The same header the three tabs open with. This screen is part of the same
     surface — it is reached from the switcher and every card links back into a
     tab — so it says what they say rather than restating the premise in the
     bluntest possible terms every time the list is opened. --}}
<x-page-header
    title="Life Insurance Planner"
    lead="Estimate how much coverage your family needs to stay financially secure" />

<x-flash-errors />
<x-guidance-arrival :arrival="$arrival" />

{{-- The manage screen for scenarios, reached from the switcher's last item the
     way the ledger reaches Manage Accounts. Creating, renaming and removing a
     scenario all live here and nowhere else, which is what keeps the three
     planner tabs about the scenario rather than about the list of them.

     Stats only, no charts: the point of the list is comparing scenarios at a
     glance, and a scenario's own Overview tab is one click away for the detail.

     No outer card: the per-scenario cards below are the list, the debt
     advisor's Payoff plans arrangement applied here. A boundary card around a
     list whose rows are themselves cards doubled the chrome without marking a
     real section edge — the page title already says what the list is. --}}
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <h2 class="h5 mb-0">Scenarios</h2>
    <button type="button" class="btn btn-sm btn-primary" data-bs-toggle="modal" data-bs-target="#scenarioModal"
            data-mode="new">Add Scenario</button>
</div>

@forelse ($rows as $row)
    @php($scenario = $row['scenario'])
    @php($summary = $row['summary'])
    <div class="card card-subordinate mb-3">
        <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
            <span>
                <a href="{{ route('life-insurance.index', $scenario) }}">{{ $scenario->name }}</a>
                <x-note-badge :note="$scenario->note"
                              edit="#editScenario{{ $scenario->id }}"
                              :label="'note for '.$scenario->name" />
                <span class="text-muted small d-block d-sm-inline ms-sm-1">
                    @if ($scenario->insured)
                        {{ $scenario->insured->name }}
                    @else
                        <span class="text-warning">No insured assigned</span>
                    @endif
                    &middot; {{ $scenario->start_year }}&ndash;{{ $scenario->end_year }}
                    &middot; {{ $summary['active_plan_name'] ?? 'No coverage' }}
                </span>
            </span>
            <span class="d-flex flex-wrap align-items-center gap-2">
                {{-- id so the scenario's note popover can hand off here. --}}
                <button type="button" class="btn btn-sm btn-outline-primary" data-bs-toggle="modal"
                        id="editScenario{{ $scenario->id }}"
                        data-bs-target="#scenarioModal"
                        data-mode="edit"
                        data-id="{{ $scenario->id }}"
                        data-name="{{ $scenario->name }}"
                        data-insured="{{ $scenario->insured_id }}"
                        data-start="{{ $scenario->start_year }}"
                        data-end="{{ $scenario->end_year }}"
                        data-payout-return="{{ (float) $scenario->payout_return_pct }}"
                        @if ($arrival?->opens($scenario->id, 'insured'))
                            data-guidance-arrival="insured"
                        @endif
                        data-note="{{ $scenario->note }}">Edit</button>
                <form class="d-inline" method="post" action="{{ route('insurance.scenarios.destroy', $scenario) }}"
                      data-confirm="Remove this scenario and all of its line items? Its policies stay in their plans.">
                    @csrf @method('DELETE')
                    <button type="submit" class="btn btn-sm btn-outline-danger">Remove</button>
                </form>
            </span>
        </div>
        <div class="card-body">
            @include('insurance.partials._scenario-stats', ['summary' => $summary])
        </div>
    </div>
@empty
    <p class="text-muted text-center my-3 mb-0">
        Create a scenario (e.g. &ldquo;Primary Earner Protection&rdquo;) to run a needs analysis.
    </p>
@endforelse

@include('insurance.partials._scenario-modal')
@endsection

@push('scripts')
<script type="module" @cspNonce>
@include('insurance.partials._insured-picker-scripts')
@include('insurance.partials._scenario-modal-scripts')
</script>
@endpush
