@extends('layouts.app')

@section('title', 'Finuoso: Payoff Plans')

@section('main-class', 'container-fluid container-cards')

@section('content')
@include('debts.partials._header')

@include('enactment.partials._summary-card', ['items' => $followUps])

{{--
    One card per plan, over a one-line summary of the current course.

    The baseline is still not synthesized into the plan list — that list stays a
    list of real rows, the no-coverage-baseline rule applied to debt — but it is
    no longer a *card* here. It was one for a release, rendering the same
    $comparison['baseline'] the Overview's own card already showed, with the
    same _capacity-warning under it, and hosting the settings form as well. That
    put the outcome on one tab and the input that moves it on another; the
    give-away was that updateSettings already redirected to the Overview, so
    Recalculate threw you off this page anyway. Both now live there together and
    this keeps the yardstick as a sentence.

    Nothing on this page marks one row as chosen. A plan is a proposal until it
    is applied, and once applied its moves are in the debts and its settings
    are the current course, so there is nothing left for a pointer to say.
--}}
@php($baseline = $comparison['baseline'] ?? null)

<div class="section-head mb-3">
    <h2 class="h5 mb-0">Payoff plans</h2>
    <span class="d-flex gap-1">
        <a href="{{ route('debt-advisor.analyzer') }}" class="btn btn-sm btn-outline-primary">Analyze an offer</a>
        <button type="button" class="btn btn-sm btn-primary" data-bs-toggle="modal"
                data-bs-target="#debtPlanModal" data-mode="new">Add Plan</button>
    </span>
</div>

{{--
    The yardstick, as one line rather than as a second copy of the Overview's
    card. Every plan below is measured against this, so the page still has to
    say what it is — but the figures and the settings that produce them now live
    in one place, on the Overview, and this links there rather than repeating it.
--}}
@if ($baseline)
    <p class="text-muted small mb-3" id="courseSummary">
        <strong>Current course:</strong>
        @if ($baseline['never_pays_off'])
            never paid off at this payment
        @else
            <x-debt-free-label :held="$baseline['held_balance']" :kept="$baseline['leaves_loans']" owed lower /> {{ $baseline['debt_free_date'] }},
            <x-money :amount="$baseline['total_cost']" /> total,
            <x-money :amount="$baseline['monthly_total'] + $baseline['kept_monthly']" />/mo
        @endif
        — <a href="{{ route('debt-advisor') }}">change it on the Overview</a>.
    </p>
@endif

{{-- Named plans --}}
@forelse ($comparison['plans'] ?? [] as $row)
    @php($plan = $plans->firstWhere('id', $row['plan_id']))
    @php($preview = $applyPreviews[$plan->id] ?? null)
    <div class="card card-subordinate mb-3">
        <div class="card-header d-flex justify-content-between align-items-center">
            <span>
                <strong>{{ $row['name'] }}</strong>
                @if ($plan->applied_at)
                    <span class="badge text-bg-secondary ms-1">Applied {{ App\Support\UserClock::local($plan->applied_at)->format('M j, Y') }}</span>
                @endif
            </span>
            <span class="d-flex gap-1">
                @if ($preview && ! $preview['empty'])
                    <button type="button" class="btn btn-sm btn-outline-primary" data-bs-toggle="modal"
                            data-bs-target="#applyModal{{ $plan->id }}">
                        <span class="d-none d-md-inline">Apply to my debts</span>
                        <span class="d-md-none">Apply</span>
                    </button>
                @endif
                <button type="button" class="btn btn-sm btn-outline-secondary"
                        data-bs-toggle="modal" data-bs-target="#debtPlanModal" data-mode="edit"
                        data-id="{{ $plan->id }}"
                        data-name="{{ $plan->name }}"
                        data-pool="{{ $plan->monthly_pool === null ? '' : (float) $plan->monthly_pool }}"
                        data-rollover-to="{{ $plan->scope()->value }}"
                        data-note="{{ $plan->note }}"
                        aria-label="Edit {{ $plan->name }}" title="Edit"
                ><span class="d-none d-md-inline">Edit</span><x-icon-pencil class="d-md-none" /></button>
                <form method="post" action="{{ route('debt-plans.destroy', $plan) }}"
                      data-confirm="Remove this plan?">
                    @csrf @method('DELETE')
                    <button type="submit" class="btn btn-sm btn-outline-danger"
                            aria-label="Remove {{ $plan->name }}" title="Remove"
                    ><span class="d-none d-md-inline">Remove</span><x-icon-trash class="d-md-none" /></button>
                </form>
            </span>
        </div>
        <div class="card-body">
            @if ($plan->note)
                <p class="text-muted">{{ $plan->note }}</p>
            @endif

            @if ($plan->applied_at)
                {{-- An applied plan stays live and editable rather than being
                     archived, which is the deliberate choice. The cost is that
                     its moves are now in the debts *and* still in this plan, so
                     the row below projects them a second time. Say so. --}}
                <p class="small text-warning-emphasis">These moves are already part of your debts.
                    Until this plan's actions are removed, the figures below apply them again on top.</p>
            @endif

            @include('debts.partials._plan-stats', ['row' => $row])
            <p class="small text-muted mt-2 mb-0">Roll finished payments into:
                {{ $plan->scope()->labelAt((float) $plan->min_cascade_apr) }}</p>
            @include('debts.partials._capacity-warning', [
                'capacity' => $capacity,
                'monthly' => $row['monthly_total'],
                'subject' => $row['name'],
            ])

            <div class="section-head mt-3 mb-2">
                <h6 class="mb-0">What this plan does</h6>
                <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-toggle="modal"
                        data-bs-target="#actionModal" data-plan="{{ $plan->id }}">Add action</button>
            </div>
            @if ($plan->actions->isEmpty())
                <p class="text-muted small mb-0">Nothing yet — this plan is the current course under a
                    different strategy or payment. Add a balance transfer or a lump sum to model a change.</p>
            @else
                <ul class="list-group list-group-flush">
                    @foreach ($plan->actions as $action)
                        <li class="list-group-item d-flex justify-content-between align-items-center px-0">
                            @php($told = $narration[$plan->id][$action->id] ?? null)
                            <span>
                                {{ $told['summary'] ?? 'Unknown action' }}
                                @if ($told['payments'] ?? null)
                                    <div class="small text-body-secondary">{{ $told['payments']->sentence() }}
                                        @if ($plan->effectivePool($settings) !== null)
                                            Anything above the minimums in the plan&rsquo;s <x-money :amount="$row['monthly_total']" /> a month follows its payoff order.
                                        @endif
                                    </div>
                                @endif
                                @foreach ($told['notices'] ?? [] as $notice)
                                    <div class="small text-warning-emphasis">{{ $notice }}</div>
                                @endforeach
                                @if ($action->note)
                                    <div class="small text-muted">{{ $action->note }}</div>
                                @endif
                            </span>
                            <span class="d-flex gap-1">
                                {{-- The update endpoint predated this button by a release: the
                                     modal simply had no edit branch, so changing an action meant
                                     deleting and retyping it. --}}
                                <button type="button" class="btn btn-sm btn-outline-secondary"
                                        data-bs-toggle="modal" data-bs-target="#actionModal"
                                        data-mode="edit" data-id="{{ $action->id }}"
                                        data-type="{{ $action->type }}"
                                        data-note="{{ $action->note }}"
                                        data-params="{{ json_encode($action->params ?? []) }}"
                                        aria-label="Edit action" title="Edit"
                                ><span class="d-none d-md-inline">Edit</span><x-icon-pencil class="d-md-none" /></button>
                                <form method="post" action="{{ route('debt-plan-actions.destroy', $action) }}"
                                      autocomplete="off"
                                      data-confirm="Remove this action?">
                                    @csrf @method('DELETE')
                                    <button type="submit" class="btn btn-sm btn-outline-danger"
                                            aria-label="Remove action" title="Remove"
                                    ><span class="d-none d-md-inline">Remove</span><x-icon-trash class="d-md-none" /></button>
                                </form>
                            </span>
                        </li>
                    @endforeach
                </ul>
            @endif
        </div>
    </div>

    @if ($preview && ! $preview['empty'])
        @include('debts.partials._apply-modal', ['plan' => $plan, 'preview' => $preview])
    @endif
@empty
    <div class="card mb-3">
        <div class="card-body text-center text-muted">
            No plans yet. Add one to compare a balance transfer, a bigger monthly payment or a different
            strategy against your current course.
        </div>
    </div>
@endforelse

@include('debts.partials._plan-modal', [
    'coursePool' => $baseline['monthly_total'] ?? null,
    'highRate' => $settings->highInterestApr(),
])
@include('debts.partials._action-modal')
@endsection
