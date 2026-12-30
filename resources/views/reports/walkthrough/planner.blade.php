@extends('layouts.app')

@section('title', 'Finuoso: Review '.$walk->monthName().' '.$walk->year.' — next year')

@section('content')
{{-- The Next-Year Planner, condensed: what the suggestions leave over and the
     lines the planner flags as worth a second look, each with its suggestion
     and the sentence saying which figure it is. The report's own figures
     (BudgetPlannerReportService); the walk-through writes nothing, and the
     next-year wizard is where a suggestion is taken. --}}
@include('reports.walkthrough._frame')

@php
    $planYear = $report['planYear'];
    $rows = collect($report['sections'])->flatten(2);
    $questioned = $rows->filter(fn ($row) => array_intersect(
        array_column($row->flags, 'key'),
        \App\Services\BudgetPlannerReportService::ATTENTION_FLAGS,
    ) !== []);
    $suggestedLeft = $report['remaining']['suggested'];
@endphp

<h2 class="h5 mb-3">What {{ $walk->year }} says about {{ $planYear }}</h2>

@if ($report['missingMonths'] !== [])
    @include('reports.partials.missing-months', ['year' => $walk->year, 'missing' => $report['missingMonths']])
@endif

@if (! $report['hasHistory'] && $report['missingMonths'] === [])
    <p>{{ $walk->year }} has too few tracked months to suggest anything for {{ $planYear }} yet. The planner
        starts suggesting once {{ \App\Services\BudgetPlannerReportService::MIN_MONTHS }} months are tracked,
        or once an earlier year has all 12.</p>
@elseif ($report['hasHistory'])
    <p>
        Taken as they stand, the planner's suggestions for {{ $planYear }} leave
        <strong class="{{ $suggestedLeft['amount'] < 0 ? 'text-danger' : '' }}"><x-money :amount="$suggestedLeft['amount']" /></strong>
        over in the year: money in, less money out, less transfers.
        {{ match (true) {
            $report['missingMonths'] !== [] => "They read earlier full years, or the {$walk->year} budget where a line has none.",
            $report['complete'] => "They read {$walk->year} as it ended.",
            default => "They read {$walk->year}'s year end as projected from {$report['trackedMonths']} tracked ".Str::plural('month', $report['trackedMonths']).'.',
        } }}
    </p>

    @if ($questioned->isEmpty())
        <p>No line is flagged as worth a second look.</p>
    @else
        <div class="card mb-3">
            <div class="card-header">Worth a second look ({{ $questioned->count() }})</div>
            <ul class="list-group list-group-flush">
                @foreach ($questioned->take(5) as $row)
                    <li class="list-group-item">
                        <div class="d-flex flex-wrap justify-content-between gap-2">
                            <span>
                                <span class="fw-semibold">{{ $row->name }}</span>
                                @foreach ($row->flags as $flag)
                                    @continue(! in_array($flag['key'], \App\Services\BudgetPlannerReportService::ATTENTION_FLAGS, true))
                                    <span class="badge rounded-pill text-bg-warning fw-normal">{{ $flag['label'] }}</span>
                                @endforeach
                            </span>
                            @if ($row->suggested !== null)
                                <span class="text-nowrap"><x-money :amount="$row->annual_budget" /> → <span class="fw-semibold"><x-money :amount="$row->suggested" /></span></span>
                            @endif
                        </div>
                        <div class="small text-secondary">{{ $row->reason }}</div>
                    </li>
                @endforeach
            </ul>
        </div>
    @endif
@endif

<p class="small mb-4">
    <a href="{{ route('reports.budget.planner', $walk->year) }}">Open the Next-Year Planner in full</a>
    — every line with its history, its suggestion and why.
</p>

@include('reports.walkthrough._nav')
@endsection
