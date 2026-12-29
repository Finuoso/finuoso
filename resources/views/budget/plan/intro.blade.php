@extends('layouts.app')

@section('title', 'Finuoso: Plan '.$plan->year)

@section('content')
{{-- The next-year budget wizard's first screen. Outside the planner's year
     navigation on purpose: the year being planned does not exist yet, so there
     is nothing for the year picker to hold. See the next-year wizard rule in
     docs/budget-planner-rules.md. --}}
<x-page-header title="Budget Planner" lead="Plan {{ $plan->year }} line by line, from what {{ $plan->basisYear() }} shows" />

@include('budget.plan._progress')

@php
    $report = $plan->report;
    $itemized = collect($plan->lines)->where('items', '>', 0)->count();
@endphp

<div class="card mb-4">
    <div class="card-header">Planning {{ $plan->year }}</div>
    <div class="card-body">
        <p>Each of the next screens takes one section of your budget. Every line shows its
            {{ $plan->startingLabel() }} and, where there is history to read, a suggestion for
            {{ $plan->year }} with a sentence saying which figure it is. Keep the budget, take the
            suggestion, or type your own.</p>

        @if ($plan->replacing)
            <p>{{ $plan->year }} holds the typical-month figures you entered at setup. This replaces them
                with the figures you choose here.</p>
        @endif

        @if ($report['missingMonths'] !== [])
            @include('reports.partials.missing-months', ['year' => $plan->basisYear(), 'missing' => $report['missingMonths']])
        @elseif (! $report['hasHistory'])
            <p>There is {{ $report['partialYears'] === [] ? 'no tracked history' : 'no full year of tracked history' }}
                to read yet, so there are no suggestions: each line
                starts from its {{ $plan->startingLabel() }}, and you can type over any of them.</p>
        @elseif ($report['complete'])
            <p>{{ $plan->basisYear() }} is finished, so its figures are what was actually spent and received.</p>
        @else
            <p>{{ $plan->basisYear() }} has {{ $report['trackedMonths'] }}
                {{ Str::plural('month', $report['trackedMonths']) }} tracked, so its year-end figures
                are projected from them.</p>
        @endif

        <p class="mb-3">Every line starts on its {{ $plan->startingLabel() }}, so pressing Next all the
            way through {{ $plan->replacing ? 'leaves '.$plan->year.' as setup wrote it' : 'makes the same budget a copy would' }}.
            @if ($itemized > 0)
                {{ $itemized }} {{ Str::plural('line', $itemized) }} built from items
                {{ $itemized === 1 ? 'is' : 'are' }} carried with {{ $itemized === 1 ? 'its' : 'their' }}
                items; change those on the planner afterwards.
            @endif
        </p>

        <div class="alert alert-secondary mb-0">
            <p class="mb-1"><strong>Nothing is saved until the end.</strong></p>
            <p class="mb-0 small">You can go back at any point, and leaving part-way through leaves
                {{ $plan->year }} {{ $plan->replacing ? 'with its starting figures' : 'without a budget' }}, exactly as it is now.</p>
        </div>
    </div>
    <div class="card-footer d-flex flex-wrap justify-content-between align-items-center gap-2">
        <a href="{{ route('reports.budget.planner', $plan->basisYear()) }}">See the Next-Year Planner report</a>
        <form method="POST" action="{{ route('budget.plan.step', $plan->year) }}">
            @csrf
            @include('wizards._next-step')
            @include('wizards._carry', ['fields' => $carry])
            <button type="submit" class="btn btn-primary">{{ $step->nextLabel() }}</button>
        </form>
    </div>
</div>
@endsection
