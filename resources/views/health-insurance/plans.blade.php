@extends('layouts.app')

@section('title', 'Finuoso: Health Insurance Plans')

@section('main-class', 'container-fluid container-cards')

@section('content')
@include('health-insurance.partials._header')

<x-flash-errors />

{{-- One card per plan: the headline terms, then only the benefit rows that
     differ from the default (deductible, then the plan's coinsurance), so two
     plans read as their differences. Every figure comes from the plan's Summary
     of Benefits and Coverage, entered once in the modal below. --}}
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <h2 class="h5 mb-0">Plans on offer <x-help-link key="health-insurance-plan-terms" label="Reading a plan's terms" collapse="sm" class="small" /></h2>
    <button type="button" class="btn btn-sm btn-primary" data-bs-toggle="modal" data-bs-target="#healthPlanModal"
            data-mode="new">Add Plan</button>
</div>

@forelse ($comparison->plans as $plan)
    @php($benefits = $plan->costShares())
    <div class="card card-subordinate mb-3">
        <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
            <span>
                {{ $plan->name }}
                <span class="text-muted small">{{ Str::contains($plan->name, $plan->plan_type->label(), true) ? '' : $plan->plan_type->label() }}@if ($plan->hsa_eligible) &middot; HSA-eligible @endif</span>
                <x-note-badge :note="$plan->note" edit="#editHealthPlan{{ $plan->id }}" :label="'note for '.$plan->name" />
            </span>
            <span class="d-flex flex-wrap align-items-center gap-2">
                <button type="button" class="btn btn-sm btn-outline-primary" data-bs-toggle="modal"
                        id="editHealthPlan{{ $plan->id }}" data-bs-target="#healthPlanModal" data-mode="edit"
                        data-plan="{{ json_encode(['id' => $plan->id, 'benefits' => $benefits->toArray()] + $plan->only([
                            'name', 'premium_per_period', 'premium_employee_spouse', 'premium_employee_children', 'premium_family',
                            'spousal_surcharge_per_period', 'sponsor_member_id', 'premium_pre_tax', 'hsa_eligible',
                            'deductible_individual', 'deductible_family', 'deductible_embedded', 'deductible_embedded_individual',
                            'oop_max_individual', 'oop_max_family', 'coinsurance_pct',
                            'oon_deductible_individual', 'oon_deductible_family', 'oon_oop_max_individual',
                            'oon_oop_max_family', 'oon_coinsurance_pct', 'hsa_employee', 'hsa_employer',
                            'hsa_via_payroll', 'fsa_election', 'fsa_employer', 'fsa_carryover', 'hra_amount', 'note',
                        ]) + ['plan_type' => $plan->plan_type->value, 'fsa_kind' => $plan->fsa_kind->value, 'premium_period' => $plan->premium_period->value]) }}">Edit</button>
                <form class="d-inline" method="post" action="{{ route('health-insurance.plans.duplicate', $plan) }}">
                    @csrf
                    <button type="submit" class="btn btn-sm btn-outline-secondary">Duplicate</button>
                </form>
                <form class="d-inline" method="post" action="{{ route('health-insurance.plans.destroy', $plan) }}"
                      data-confirm="Remove {{ $plan->name }} from this comparison?">
                    @csrf @method('DELETE')
                    <button type="submit" class="btn btn-sm btn-outline-danger">Remove</button>
                </form>
            </span>
        </div>
        <div class="card-body">
            <div class="row g-3">
                <div class="col-md-5">
                    <dl class="row small mb-0">
                        @if ($sponsor = $comparison->members->firstWhere('id', $plan->sponsor_member_id))
                            <dt class="col-7 fw-normal text-muted">Offered through</dt>
                            <dd class="col-5 text-end mb-1">{{ Str::ucfirst($sponsor->possessive()) }} employer</dd>
                        @endif
                        @if ($plan->hasPremiumTiers())
                            @foreach (\App\Enums\HealthCoverageTier::cases() as $tier)
                                <dt class="col-7 fw-normal text-muted">Premium {{ $plan->premium_period->phrase() }}, {{ Str::lower($tier->label()) }}</dt>
                                <dd class="col-5 text-end mb-1"><x-money :amount="$tier->premiumFor($plan)" />@unless ($plan->premium_pre_tax) <span class="text-muted">after tax</span>@endunless</dd>
                            @endforeach
                        @else
                            <dt class="col-7 fw-normal text-muted">Premium {{ $plan->premium_period->phrase() }}</dt>
                            <dd class="col-5 text-end mb-1"><x-money :amount="$plan->premium_per_period" />@unless ($plan->premium_pre_tax) <span class="text-muted">after tax</span>@endunless</dd>
                        @endif
                        @if ((float) $plan->spousal_surcharge_per_period > 0)
                            <dt class="col-7 fw-normal text-muted">Spousal surcharge {{ $plan->premium_period->phrase() }}</dt>
                            <dd class="col-5 text-end mb-1"><x-money :amount="$plan->spousal_surcharge_per_period" /></dd>
                        @endif
                        <dt class="col-7 fw-normal text-muted">Deductible (person / family)</dt>
                        <dd class="col-5 text-end mb-1"><x-money :amount="$plan->deductible_individual" :precision="0" /> / <x-money :amount="$plan->deductible_family" :precision="0" /></dd>
                        <dt class="col-7 fw-normal text-muted">Family deductible</dt>
                        <dd class="col-5 text-end mb-1">
                            {{ $plan->deductible_embedded ? 'Embedded' : 'Aggregate' }}
                            @if ($plan->deductible_embedded && $plan->deductible_embedded_individual !== null)
                                at <x-money :amount="$plan->deductible_embedded_individual" :precision="0" /> each
                            @endif
                        </dd>
                        <dt class="col-7 fw-normal text-muted">Out-of-pocket max (person / family)</dt>
                        <dd class="col-5 text-end mb-1"><x-money :amount="$plan->oop_max_individual" :precision="0" /> / <x-money :amount="$plan->oop_max_family" :precision="0" /></dd>
                        <dt class="col-7 fw-normal text-muted">Coinsurance after the deductible</dt>
                        <dd class="col-5 text-end mb-1">{{ (float) $plan->coinsurance_pct }}%</dd>
                        @if ($plan->hsa_eligible && $plan->hasHsa())
                            <dt class="col-7 fw-normal text-muted">HSA (you / employer)</dt>
                            <dd class="col-5 text-end mb-1"><x-money :amount="$plan->hsa_employee" :precision="0" /> / <x-money :amount="$plan->hsa_employer" :precision="0" /></dd>
                        @endif
                        @if ($plan->hasFsa())
                            <dt class="col-7 fw-normal text-muted">{{ $plan->fsa_kind->label() }}</dt>
                            <dd class="col-5 text-end mb-1"><x-money :amount="$plan->fsa_election" :precision="0" />@if ((float) $plan->fsa_employer > 0) + <x-money :amount="$plan->fsa_employer" :precision="0" /> employer @endif</dd>
                        @endif
                        @if ((float) $plan->hra_amount > 0)
                            <dt class="col-7 fw-normal text-muted">HRA</dt>
                            <dd class="col-5 text-end mb-1"><x-money :amount="$plan->hra_amount" :precision="0" /></dd>
                        @endif
                    </dl>
                </div>
                <div class="col-md-7">
                    @php($exceptions = $benefits->exceptions())
                    @if ($exceptions === [])
                        <p class="small text-muted mb-0">
                            Every service: {{ $plan->deductible_individual > 0 ? 'deductible, then ' : '' }}{{ (float) $plan->coinsurance_pct > 0 ? (float) $plan->coinsurance_pct.'% coinsurance' : 'covered in full' }};
                            preventive care free.
                        </p>
                    @else
                        <table class="table table-sm small mb-1">
                            <tbody>
                                @foreach ($exceptions as $service => $share)
                                    <tr>
                                        <th scope="row" class="fw-normal text-muted">{{ \App\Enums\HealthService::from($service)->label() }}</th>
                                        <td class="text-end">{{ $share->describe((float) $plan->coinsurance_pct) }}</td>
                                    </tr>
                                @endforeach
                            </tbody>
                        </table>
                        <p class="small text-muted mb-0">Everything else: deductible, then {{ (float) $plan->coinsurance_pct > 0 ? (float) $plan->coinsurance_pct.'%' : 'covered in full' }}; preventive care free.</p>
                    @endif
                </div>
            </div>
            @foreach ($result->warnings[$plan->id] ?? [] as $warning)
                <div class="alert alert-warning small py-2 mt-3 mb-0">{{ $warning->message }}</div>
            @endforeach
        </div>
    </div>
@empty
    <p class="text-muted text-center my-3 mb-0">
        Add each plan on offer from its Summary of Benefits and Coverage &mdash; the standard form every insurer provides at open enrollment.
    </p>
@endforelse

{{-- Mixes of plans: who is on which, costed beside every plan taken by
     everyone. Only offered once there is a choice to make — two plans and two
     people. See the coverage-option rule in docs/health-insurance-rules.md. --}}
@php($canMix = $comparison->plans->count() >= 2 && $comparison->members->count() >= 2)
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mt-4 mb-3">
    <h2 class="h5 mb-0">Coverage options</h2>
    @if ($canMix)
        <button type="button" class="btn btn-sm btn-primary" data-bs-toggle="modal" data-bs-target="#healthOptionModal"
                data-mode="new">Add Option</button>
    @endif
</div>
@if (! $canMix)
    <p class="text-muted mb-0">
        Every plan above is compared with everyone on it. With two plans and two people &mdash; say, each spouse's employer
        plan &mdash; you can also compare mixes here: each of you on your own plan, or the children on one and you on the other.
    </p>
@elseif ($comparison->coverageOptions->isEmpty())
    <p class="text-muted mb-0">
        Every plan above is already compared with everyone on it. Add an option to compare a mix &mdash; each of you on your own
        employer's plan, say, or the children on one plan and you on the other.
    </p>
@else
    @foreach ($comparison->coverageOptions as $option)
        @php($choice = $result->choices[-$option->id])
        <div class="card card-subordinate mb-3">
            <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
                <span>
                    {{ $option->name }}
                    <x-note-badge :note="$option->note" edit="#editHealthOption{{ $option->id }}" :label="'note for '.$option->name" />
                </span>
                <span class="d-flex flex-wrap align-items-center gap-2">
                    <button type="button" class="btn btn-sm btn-outline-primary" data-bs-toggle="modal"
                            id="editHealthOption{{ $option->id }}" data-bs-target="#healthOptionModal" data-mode="edit"
                            data-option="{{ json_encode([
                                'id' => $option->id, 'name' => $option->name, 'note' => $option->note,
                                'plans' => $option->assignments->mapWithKeys(fn ($a) => [$a->member_id => $a->plan_id]),
                            ]) }}">Edit</button>
                    <form class="d-inline" method="post" action="{{ route('health-insurance.options.destroy', $option) }}"
                          data-confirm="Remove the {{ $option->name }} option?">
                        @csrf @method('DELETE')
                        <button type="submit" class="btn btn-sm btn-outline-danger">Remove</button>
                    </form>
                </span>
            </div>
            <div class="card-body">
                <ul class="list-unstyled small mb-0">
                    @foreach ($choice->enrollments as $enrollment)
                        <li>{{ $enrollment->describe() }}</li>
                    @endforeach
                </ul>
                @foreach ($choice->problems as $problem)
                    <div class="alert alert-warning small py-2 mt-2 mb-0">{{ $problem }}</div>
                @endforeach
            </div>
        </div>
    @endforeach
@endif

@include('health-insurance.partials._plan-modal')
@include('health-insurance.partials._option-modal')
@endsection
