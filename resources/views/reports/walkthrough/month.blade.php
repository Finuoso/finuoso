@extends('layouts.app')

@section('title', 'Finuoso: Review '.$walk->monthName().' '.$walk->year.' — the month')

@section('content')
{{-- Month in Review, condensed: the left-over figure against its yardsticks and
     the first few lines of each list. Every figure is the report's own
     (BudgetMonthReviewService), never recomputed here. --}}
@include('reports.walkthrough._frame')

@php
    $left = $report['left'];
    $in = \App\Enums\CashFlow::Income;
    $out = \App\Enums\CashFlow::Expense;
    $month = $walk->monthName();
    $signed = fn (float $amount) => ($amount >= 0 ? '+' : '−').\Illuminate\Support\Number::currency(abs($amount));
    $tone = fn (float $amount) => $amount < 0 ? 'text-danger' : 'text-success';
@endphp

<h2 class="h5 mb-3">How {{ $month }} went</h2>

@include('reports.partials.month-missing')

<div class="row g-3 mb-3">
    <div class="col-md-6">
        <div class="card h-100">
            <div class="card-body">
                <div class="text-secondary small">Left over in {{ $month }}</div>
                <div class="fs-4 fw-semibold {{ $tone($left['actual']) }}"><x-money :amount="$left['actual']" /></div>
                <div class="small text-secondary">
                    <x-money :amount="$report['totals']['actual'][$in->value]" /> in,
                    <x-money :amount="$report['totals']['actual'][$out->value]" /> out
                </div>
            </div>
        </div>
    </div>
    <div class="col-md-6">
        <div class="card h-100">
            <div class="card-body">
                @if ($report['budgeted'])
                    <div class="text-secondary small">Against a twelfth of the budget</div>
                    <div class="fs-4 fw-semibold {{ $tone($left['actual'] - $left['budget']) }}">{{ $signed($left['actual'] - $left['budget']) }}</div>
                    <div class="small text-secondary">the budget leaves <x-money :amount="$left['budget']" /> a month</div>
                @elseif ($left['last_year'] !== null)
                    <div class="text-secondary small">Against {{ $month }} {{ $walk->year - 1 }}</div>
                    <div class="fs-4 fw-semibold {{ $tone($left['actual'] - $left['last_year']) }}">{{ $signed($left['actual'] - $left['last_year']) }}</div>
                    <div class="small text-secondary">which left <x-money :amount="$left['last_year']" /></div>
                @else
                    <div class="text-secondary small">Against a budget</div>
                    <div class="fs-4 fw-semibold text-muted">&mdash;</div>
                    <div class="small text-secondary">{{ $walk->year }} has no budget to compare with</div>
                @endif
            </div>
        </div>
    </div>
</div>

<div class="row g-3 mb-3">
    <div class="col-lg-6">
        <div class="card h-100">
            <div class="card-header">Furthest over a twelfth of budget</div>
            @if ($report['overBudget']->isEmpty())
                <div class="card-body small text-secondary">No budgeted spending line ran past its share this month.</div>
            @else
                <ul class="list-group list-group-flush">
                    @foreach ($report['overBudget']->take(3) as $row)
                        <li class="list-group-item d-flex justify-content-between gap-2">
                            <span>{{ $row->name }}</span>
                            <span class="fw-semibold text-nowrap text-danger">{{ $signed($row->vs_budget) }}</span>
                        </li>
                    @endforeach
                </ul>
            @endif
        </div>
    </div>
    <div class="col-lg-6">
        <div class="card h-100">
            <div class="card-header">Unlike recent months</div>
            @if ($report['trailing'] === [])
                <div class="card-body small text-secondary">There is no earlier tracked month to compare with yet.</div>
            @elseif ($report['unusual']->isEmpty())
                <div class="card-body small text-secondary">Every spending line came in near its recent level.</div>
            @else
                <ul class="list-group list-group-flush">
                    @foreach ($report['unusual']->take(3) as $row)
                        <li class="list-group-item d-flex justify-content-between gap-2">
                            <span>{{ $row->name }} <span class="small text-secondary">· usually <x-money :amount="$row->recent" /></span></span>
                            <span class="fw-semibold text-nowrap">{{ $signed($row->vs_recent) }}</span>
                        </li>
                    @endforeach
                </ul>
            @endif
        </div>
    </div>
</div>

<p class="small mb-4">
    <a href="{{ route('reports.budget.month', ['year' => $walk->year, 'month' => $walk->month]) }}">Open {{ $month }} in Review in full</a>
    — every line, against the budget, recent months and {{ $month }} {{ $walk->year - 1 }}.
</p>

@include('reports.walkthrough._nav')
@endsection
