@extends('layouts.app')

@section('title', 'Finuoso: Review '.$walk->monthName().' '.$walk->year.' — what to do')

@section('content')
{{-- The walk-through's last screen: one thing to do about each stop, each a
     link to where it is done. Nothing is written by the walk-through itself;
     the only write it leads to is the next-year wizard's, behind its own
     review. Each sentence is built from the stop's own report. --}}
@include('reports.walkthrough._frame')

@php
    $month = $walk->monthName();
    $monthReport = $reports['month'] ?? null;
    $focusReport = $reports['focus'] ?? null;
    $planReport = $reports['planner'] ?? null;
    $planYear = $walk->year + 1;
    $topMonth = $monthReport['overBudget']->first();
    $topYear = $focusReport === null ? null : $focusReport['over']->first();
    $signed = fn (float $amount) => ($amount >= 0 ? '+' : '−').\Illuminate\Support\Number::currency(abs($amount));
@endphp

<h2 class="h5 mb-3">What to do about {{ $month }}</h2>

<ol class="list-group list-group-numbered mb-4">
    <li class="list-group-item">
        <span class="fw-semibold">The month.</span>
        @if ($topMonth !== null)
            {{ $topMonth->name }} ran furthest past its twelfth of the budget, {{ $signed($topMonth->vs_budget) }}.
            <a href="{{ route('reports.budget.category', ['year' => $walk->year, 'category' => $topMonth->category_id]) }}">See {{ $topMonth->name }} month by month</a>
            to tell a bill that lands once from a line that has grown.
        @else
            Every budgeted spending line stayed within its share. Nothing to act on.
        @endif
    </li>

    @if ($focusReport !== null)
        <li class="list-group-item">
            <span class="fw-semibold">The year so far.</span>
            @if ($topYear !== null)
                {{ $topYear->name }} holds the most of {{ $walk->year }}'s overage, <x-money :amount="$topYear->over" />.
                @if ($focusReport['inProgress'] && ! $topYear->budget_spent)
                    Keeping it to <x-money :amount="$topYear->to_land" /> a month lands it on budget.
                @elseif ($focusReport['inProgress'])
                    Its budget for the year is already spent.
                @endif
                <a href="{{ route('reports.budget.focus', $walk->year) }}">Where to Focus</a> lists the rest.
            @else
                Nothing is over budget for the year. Nothing to act on.
            @endif
        </li>
    @endif

    <li class="list-group-item">
        <span class="fw-semibold">Next year.</span>
        @if ($planReport['hasNextBudget'] && ! $planReport['canPlanNext'])
            {{ $planYear }} already has a budget.
            <a href="{{ route('reports.budget.planner', $walk->year) }}">The planner</a> puts it beside each suggestion.
        @elseif ($planYear <= \App\Support\YearParam::max())
            @if ($planReport['hasNextBudget'])
                {{ $planYear }} still holds the starting figures from setup.
            @else
                {{ $planYear }} has no budget yet.
            @endif
            Planning it step by step puts each suggestion beside its line,
            and nothing is saved until its own review.
            <div class="mt-2">
                <a class="btn btn-sm btn-primary" href="{{ route('budget.plan.start', $planYear) }}">Plan {{ $planYear }} step by step</a>
            </div>
        @else
            <a href="{{ route('reports.budget.planner', $walk->year) }}">The planner</a> has every suggestion for {{ $planYear }}.
        @endif
    </li>
</ol>

@include('reports.walkthrough._nav')
@endsection
