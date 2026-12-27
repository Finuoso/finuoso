@extends('layouts.app')

@section('title', 'Finuoso: Health Care Estimate')

@section('main-class', 'container-fluid container-cards')

@section('content')
@include('health-insurance.partials._header')

<x-flash-errors />

{{-- The care tab both takes the estimate and shows what it costs: the strip
     below repaints from the server after every count saved, so the effect of a
     change is in view while it is made. --}}
@if ($result->isEmpty())
    <div class="alert alert-info">
        Add the plans on offer on the <a href="{{ route('health-insurance.plans', $comparison) }}">Plans</a> tab to see what this
        care would cost under each.
    </div>
@else
    <div class="card mb-4">
        <div class="card-header">What this care costs under each plan</div>
        <div class="card-body">
            @include('health-insurance.partials._results-table', ['result' => $result, 'compact' => true])
        </div>
    </div>
@endif

<div class="card mb-4">
    <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
        <span>Who is covered</span>
        <button type="button" class="btn btn-sm btn-primary" data-bs-toggle="modal" data-bs-target="#healthMemberModal"
                data-mode="new">Add Person</button>
    </div>
    <div class="card-body">
        @if ($comparison->members->isEmpty())
            <p class="text-muted">Add each person the plan would cover. Two or more on one plan puts it on its family figures.</p>
            {{-- Either the household is known and one press lists it, or it is asked for here. --}}
            @php($situation = \App\Models\Situation::current())
            @if ($situation->hasPartner() !== null && $situation->child_birth_years !== null)
                @php($household = \App\Http\Controllers\HealthMemberController::householdOf($situation, $comparison->plan_year))
                <form method="post" action="{{ route('health-insurance.members.household', $comparison) }}">
                    @csrf
                    <button type="submit" class="btn btn-sm btn-outline-primary">{{ count($household) === 1 ? 'Add yourself' : 'Add your household of '.count($household) }}</button>
                </form>
            @else
                <x-situation-ask id="askHousehold" class="mb-0" title="Your household"
                    :facts="[\App\Situation\SituationFact::Partner, \App\Situation\SituationFact::Children]">
                    Say who is in your household and they can all be added at once.
                </x-situation-ask>
            @endif
        @else
            <ul class="list-unstyled mb-0 d-flex flex-wrap gap-2">
                @foreach ($comparison->members as $member)
                    <li class="border rounded px-2 py-1 d-flex align-items-center gap-2">
                        <span>{{ $member->name }} <span class="small text-muted">{{ Str::lower($member->role->label()) }}</span></span>
                        <button type="button" class="btn btn-sm btn-link p-0" data-bs-toggle="modal"
                                data-bs-target="#healthMemberModal" data-mode="edit" data-id="{{ $member->id }}"
                                data-name="{{ $member->name }}" data-role="{{ $member->role->value }}" aria-label="Edit {{ $member->name }}"><x-icon-pencil /></button>
                        <form class="d-inline" method="post" action="{{ route('health-insurance.members.destroy', $member) }}"
                              data-confirm="Remove {{ $member->isYou() ? 'yourself' : $member->name }}{{ $member->needs->isEmpty() ? '' : ' and '.($member->isYou() ? 'your' : 'their').' '.$member->needs->count().' '.Str::plural('care need', $member->needs->count()) }}?">
                            @csrf @method('DELETE')
                            <button type="submit" class="btn btn-sm btn-link p-0 text-danger" aria-label="Remove {{ $member->name }}"><x-icon-trash /></button>
                        </form>
                    </li>
                @endforeach
            </ul>
            <p class="small text-muted mt-2 mb-0">
                {{ $comparison->members->count() >= 2
                    ? 'Family coverage: a plan with two or more people on it is costed on its family deductible and maximum. To compare splitting people across plans, add a coverage option on the Plans tab.'
                    : 'Self-only coverage: every plan is costed on its per-person figures.' }}
            </p>
        @endif
    </div>
</div>

@if ($comparison->members->isNotEmpty())
    <div class="card mb-4">
        {{-- The title yields (toolbar-shrink), so on a phone it wraps beside the
             bare ? rather than pushing the ? onto a row of its own. --}}
        <div class="card-header section-head">
            <span class="toolbar-shrink">The care you expect next year</span>
            <x-help-link key="health-insurance-care-estimate" label="How to estimate" collapse="sm" class="small p-0" />
        </div>
        <div class="card-body">
            <p class="small text-muted">
                For each kind of care, its <strong>billed cost</strong> &mdash; what the provider charges your insurer, not your copay &mdash; and
                how many times it happens in a <strong>Low</strong>, a <strong>Medium</strong> and a <strong>High</strong> year. Counts save as you type.
            </p>
            <x-grid-zoom />
            <div class="table-responsive text-nowrap zoomable-grid sticky-head">
                <table class="table table-sm align-middle health-care-grid mb-0" id="healthCareGrid">
                    <thead>
                        <tr>
                            <th scope="col" class="sticky-col">Care</th>
                            <th scope="col">Kind</th>
                            <th scope="col" class="text-end">Billed each</th>
                            <th scope="col" class="text-end">Low</th>
                            <th scope="col" class="text-end">Medium</th>
                            <th scope="col" class="text-end">High</th>
                            {{-- Relative, so the absolutely positioned hidden label is
                                 clipped by the scroller instead of widening the page. --}}
                            <th scope="col" class="position-relative"><span class="visually-hidden">Actions</span></th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($comparison->members as $member)
                            <tr class="table-light">
                                <td colspan="7" class="fw-bold">
                                    <span class="section-heading">
                                        {{ $member->name }}
                                        <button type="button" class="btn btn-sm btn-link py-0" data-bs-toggle="modal"
                                                data-bs-target="#healthNeedModal" data-member="{{ $member->id }}">+ Add care</button>
                                    </span>
                                </td>
                            </tr>
                            @forelse ($member->needs as $need)
                                <tr>
                                    <td class="sticky-col">
                                        <button type="button" class="btn btn-link p-0 text-start text-reset" data-bs-toggle="modal"
                                                data-bs-target="#healthNeedModal" id="editHealthNeed{{ $need->id }}"
                                                data-need="{{ json_encode([
                                                    'id' => $need->id,
                                                    'service' => $need->service->value,
                                                    'prices' => $need->prices->mapWithKeys(fn ($p) => [$p->plan_id => (float) $p->unit_cost]),
                                                ] + $need->only(['member_id', 'name', 'unit_cost', 'low_count', 'medium_count', 'high_count', 'note'])) }}">{{ $need->name }}</button>
                                        <x-note-badge :note="$need->note" edit="#editHealthNeed{{ $need->id }}" :label="'note for '.$need->name" />
                                        @if ($need->prices->isNotEmpty())
                                            <span class="small text-muted" title="Priced differently under some plans">*</span>
                                        @endif
                                    </td>
                                    <td class="small text-muted">{{ $need->service->label() }}</td>
                                    <td class="text-end"><x-money :amount="$need->unit_cost" /></td>
                                    @foreach (\App\Enums\HealthUsageLevel::cases() as $level)
                                        <td class="text-end">
                                            <input type="text" inputmode="numeric" class="form-control form-control-sm count-input d-inline-block"
                                                   value="{{ $need->countFor($level) }}"
                                                   aria-label="{{ $need->name }}, {{ $member->name }}: times in a {{ strtolower($level->label()) }} year"
                                                   data-count-field="{{ $level->countColumn() }}"
                                                   data-count-url="{{ route('health-insurance.needs.counts', $need) }}">
                                        </td>
                                    @endforeach
                                    <td class="text-end">
                                        <form class="d-inline" method="post" action="{{ route('health-insurance.needs.destroy', $need) }}"
                                              data-confirm="Remove {{ $need->name }} for {{ $member->name }}?">
                                            @csrf @method('DELETE')
                                            <button type="submit" class="btn btn-sm btn-link p-0 text-danger" aria-label="Remove {{ $need->name }}"><x-icon-trash /></button>
                                        </form>
                                    </td>
                                </tr>
                            @empty
                                <tr>
                                    <td class="sticky-col text-muted small">Nothing yet</td>
                                    <td colspan="6"></td>
                                </tr>
                            @endforelse
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    </div>
@endif

@include('health-insurance.partials._scenarios-card')

@include('health-insurance.partials._people-chart')

@include('health-insurance.partials._tracked-spend')

@include('health-insurance.partials._member-modal')
@include('health-insurance.partials._need-modal')
@include('health-insurance.partials._scenario-modal')
@endsection
