@extends('layouts.app')

@section('title', 'Finuoso: Plan '.$plan->year.' — '.$flow->sectionHeading())

@section('content')
{{-- One cash-flow section per screen, grouped as the planner groups it. Lines
     on this screen render as real inputs; every other line rides along as hidden
     fields (wizards/_carry), so nothing chosen earlier is lost. The figures and
     each suggestion's sentence are the Next-Year Planner's own — never restated
     or recomputed here. --}}
<x-page-header title="Budget Planner" lead="Plan {{ $plan->year }} line by line, from what {{ $plan->basisYear() }} shows" />

@include('budget.plan._progress')

@php
    $basis = $plan->basisYear();
    $currentLabel = match (true) {
        $plan->report['missingMonths'] !== [] => 'tracked in '.$plan->report['trackedMonths'].' '.Str::plural('month', $plan->report['trackedMonths']),
        $plan->report['complete'] => 'actual',
        default => 'projected',
    };
@endphp

<form method="POST" action="{{ route('budget.plan.step', $plan->year) }}" data-budget-plan>
    @csrf
    @include('wizards._next-step')
    @include('wizards._carry', ['fields' => $carry])

    <div class="d-flex flex-wrap justify-content-between align-items-baseline gap-2 mb-3">
        <h2 class="h5 mb-0">{{ $flow->sectionHeading() }}</h2>
        {{-- Shortcuts for a whole section, each only ticking radios: nothing is
             written until Next, and a line can still be changed afterwards. Hidden
             until budget-plan.js shows them, since without it they would do
             nothing. A line with no suggestion, or one carried with its items, is
             left as it is. --}}
        @if (collect($lines)->contains(fn ($line) => $line['suggested'] !== null && $choices[$line['id']]['choice'] !== App\BudgetPlanning\PlanChoice::Items))
            <div class="btn-group btn-group-sm" role="group" aria-label="Choose for every line in this section" data-plan-all-group hidden>
                <button type="button" class="btn btn-outline-secondary" data-plan-all="suggested">Use every suggestion</button>
                <button type="button" class="btn btn-outline-secondary" data-plan-all="budget">Keep every {{ $plan->startingLabel() }}</button>
            </div>
        @endif
    </div>

    @foreach (collect($lines)->groupBy('group') as $group => $groupLines)
        <div class="card mb-3">
            @if ($group !== '')
                <div class="card-header fw-semibold">{{ $group }}</div>
            @endif
            <ul class="list-group list-group-flush">
                @foreach ($groupLines as $line)
                    @php
                        $id = $line['id'];
                        $chosen = $choices[$id]['choice'];
                        $field = "rows[{$id}]";
                    @endphp
                    <li class="list-group-item" data-plan-line>
                        <div class="d-flex flex-wrap align-items-baseline gap-2">
                            <span class="fw-semibold">{{ $line['name'] }}</span>
                            @foreach ($line['flags'] as $flag)
                                <span class="badge rounded-pill fw-normal {{ $flag['key'] === 'estimated' ? 'text-bg-light border' : 'text-bg-warning' }}">{{ $flag['label'] }}</span>
                            @endforeach
                        </div>
                        <div class="small text-body-secondary mb-2">
                            {{ Str::ucfirst($plan->startingLabel()) }} <x-money :amount="$line['budget']" />
                            {{-- Only once the basis year has tracking: with none, the planner's
                                 year-end figure is the budget handed back, and calling that
                                 "projected" would claim a measurement nothing made. --}}
                            @if ($line['current'] !== null && $plan->report['trackedMonths'] > 0)
                                · {{ $basis }} {{ $currentLabel }} <x-money :amount="$line['current']" />
                            @endif
                        </div>

                        @if ($chosen === App\BudgetPlanning\PlanChoice::Items)
                            <input type="hidden" name="{{ $field }}[choice]" value="items">
                            <p class="small mb-0">Carried with its {{ $line['items'].' '.Str::plural('item', $line['items']) }}, which come to
                                <x-money :amount="$line['budget']" />. Change the items on the planner afterwards.</p>
                        @else
                            <div class="form-check">
                                <input class="form-check-input" type="radio" name="{{ $field }}[choice]" value="budget"
                                       id="plan{{ $id }}budget" @checked($chosen === App\BudgetPlanning\PlanChoice::Budget)>
                                <label class="form-check-label" for="plan{{ $id }}budget">
                                    Keep the {{ $plan->startingLabel() }}, <x-money :amount="$line['budget']" />
                                </label>
                            </div>
                            @if ($line['suggested'] !== null)
                                <div class="form-check">
                                    <input class="form-check-input" type="radio" name="{{ $field }}[choice]" value="suggested"
                                           id="plan{{ $id }}suggested" @checked($chosen === App\BudgetPlanning\PlanChoice::Suggested)>
                                    <label class="form-check-label" for="plan{{ $id }}suggested">
                                        Use the suggestion, <x-money :amount="$line['suggested']" />
                                        <span class="d-block small text-body-secondary">{{ $line['reason'] }}</span>
                                    </label>
                                </div>
                            @endif
                            <div class="form-check d-flex flex-wrap align-items-center gap-2">
                                <input class="form-check-input" type="radio" name="{{ $field }}[choice]" value="own"
                                       id="plan{{ $id }}own" @checked($chosen === App\BudgetPlanning\PlanChoice::Own)>
                                <label class="form-check-label" for="plan{{ $id }}own">My own figure for the year</label>
                                <div class="input-group input-group-sm" style="max-width: 11rem">
                                    <span class="input-group-text">$</span>
                                    <input type="text" inputmode="decimal" class="form-control" name="{{ $field }}[amount]"
                                           aria-label="{{ $line['name'] }}: my own figure for {{ $plan->year }}"
                                           value="{{ $choices[$id]['amount'] }}" data-plan-own="plan{{ $id }}own">
                                </div>
                            </div>
                        @endif
                    </li>
                @endforeach
            </ul>
        </div>
    @endforeach

    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
        @include('wizards._back')
        <button type="submit" class="btn btn-primary">{{ $step->nextLabel() }}</button>
    </div>
</form>
@endsection
