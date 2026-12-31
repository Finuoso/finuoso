@extends('layouts.app')

@section('title', 'Finuoso: Review '.$walk->monthName().' '.$walk->year.' — where to focus')

@section('content')
{{-- Where to Focus, condensed: the year's overage so far and the first few
     lines it is in. The report's own figures (BudgetFocusService). This stop is
     only in the sequence when the year has a budget. --}}
@include('reports.walkthrough._frame')

@php
    $over = $report['over'];
    $net = $report['totalOver'] - $report['totalUnder'];
@endphp

<h2 class="h5 mb-3">Where {{ $walk->year }} is running over</h2>

@if ($report['paycheckTax'] !== [])
    <p class="text-muted small">Leaves out tax taken from your pay ({{ implode(', ', $report['paycheckTax']) }}).</p>
@endif

@if ($report['state'] !== 'ready')
    <p>Nothing in {{ $walk->year }} can be measured against its budget yet.</p>
@elseif ($over->isEmpty())
    <div class="alert alert-success">Nothing is over budget for {{ $walk->year }}. Every budgeted line is at or under its share so far.</div>
@else
    <p>
        Over {{ $report['trackedMonths'] }} tracked {{ Str::plural('month', $report['trackedMonths']) }},
        spending is <strong class="text-danger"><x-money :amount="$report['totalOver']" /></strong> over budget across
        {{ $over->count() }} {{ Str::plural('line', $over->count()) }}.
        @if ($net > 0)
            Lines under budget make up some of it, leaving spending <x-money :amount="$net" /> over plan.
        @else
            Lines under budget elsewhere cover it, so spending is still <x-money :amount="abs($net)" /> under plan.
        @endif
    </p>

    <div class="card mb-3">
        <div class="card-header">The largest overages</div>
        <ul class="list-group list-group-flush">
            @foreach ($over->take(5) as $row)
                <li class="list-group-item">
                    <div class="d-flex justify-content-between gap-2">
                        <a href="{{ route('reports.budget.category', ['year' => $walk->year, 'category' => $row->category_id]) }}">{{ $row->name }}</a>
                        <span class="fw-semibold text-nowrap text-danger"><x-money :amount="$row->over" /></span>
                    </div>
                    @if ($report['inProgress'])
                        <div class="small text-secondary">
                            @if ($row->budget_spent)
                                The year's budget for this line is already spent.
                            @else
                                Each remaining month can carry <x-money :amount="$row->to_land" /> and still land on budget.
                            @endif
                        </div>
                    @endif
                </li>
            @endforeach
        </ul>
    </div>
@endif

@if ($report['unbudgeted']->isNotEmpty())
    <p class="small">
        <x-money :amount="$report['unbudgetedTotal']" /> was also spent on
        {{ $report['unbudgeted']->count() }} {{ Str::plural('line', $report['unbudgeted']->count()) }} with no {{ $walk->year }} budget,
        which nothing above counts.
    </p>
@endif

<p class="small mb-4">
    <a href="{{ route('reports.budget.focus', $walk->year) }}">Open Where to Focus in full</a>
    — every line over, its share and its pattern month by month.
</p>

@include('reports.walkthrough._nav')
@endsection
