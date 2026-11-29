@extends('layouts.app')

@section('title', 'Finuoso: Review '.$walk->monthName().' '.$walk->year)

@section('content')
{{-- The budget review walk-through's first screen. Every later screen is one of
     the budget report's own reports, condensed, with a link to it in full; see
     App\BudgetPlanning\BudgetWalkthrough. --}}
@include('reports.walkthrough._frame')

@php
    $stops = [
        'month' => "how {$walk->monthName()} went: what was left over, and the lines that ran past their share or away from recent months",
        'focus' => "where {$walk->year} is running over its budget so far, and what each remaining month can carry",
        'planner' => 'what '.($walk->year).' suggests for '.($walk->year + 1).', and the lines worth a second look',
    ];
@endphp

<div class="card mb-4">
    <div class="card-header">Reviewing {{ $walk->monthName() }} {{ $walk->year }}</div>
    <div class="card-body">
        <p>A few screens, each taking one of the budget reports and keeping only what a review needs:</p>
        <ol>
            @foreach ($walk->steps->payloads() as $stop)
                <li>{{ ucfirst($stops[$stop->value]) }}.</li>
            @endforeach
        </ol>
        <p>The last screen sums up what to do about each. Every screen links to its report in full, and
            nothing here changes your budget or your tracking.</p>

        @if (count($walk->trackedMonths) > 1)
            <p class="small text-body-secondary mb-0">Reviewing a different month?
                @foreach (array_values(array_diff($walk->trackedMonths, [$walk->month])) as $number)
                    <a href="{{ route('reports.budget.walkthrough', ['year' => $walk->year, 'month' => $number]) }}">{{ Carbon\Carbon::create($walk->year, $number, 1)->format('M') }}</a>@if (! $loop->last) · @endif
                @endforeach
            </p>
        @endif
    </div>
</div>

@include('reports.walkthrough._nav')
@endsection
