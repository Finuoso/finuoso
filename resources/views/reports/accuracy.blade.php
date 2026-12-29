@extends('layouts.app')

@section('title', 'Finuoso: Budget Report — Plan Accuracy')

@section('main-class', 'container-fluid container-cards')

@section('content')
<x-year-nav :year="$year" :prev-year="$prevYear" :next-year="$nextYear" :max-year="$maxYear"
            :years="$navigableYears" route="reports.budget.accuracy" title="Budget report" class="sticky-year-nav">
    @if ($year !== $calendarYear)
        <a href="{{ route('reports.budget.accuracy', $calendarYear) }}" class="small text-decoration-none mt-1 d-inline-block d-print-none">
            Return to current year ({{ $calendarYear }})
        </a>
    @endif
</x-year-nav>

@php
    $ready = $accuracy['state'] === 'ready';
    $years = $accuracy['years'];
    $in = \App\Enums\CashFlow::Income;
    $out = \App\Enums\CashFlow::Expense;
    $moved = \App\Enums\CashFlow::Transfer;
    $tolerance = (int) (\App\Services\BudgetAccuracyService::TOLERANCE * 100);
    // More coming in than planned is welcome and more going out is not; a
    // transfer either way is a choice, so it carries no color.
    $tone = fn (\App\Enums\CashFlow $flow, float $diff) => match (true) {
        $flow === $moved || abs($diff) < 1 => '',
        ($diff > 0) === ($flow === $in) => 'text-success',
        default => 'text-danger',
    };
    $signed = fn (float $amount) => ($amount >= 0 ? '+' : '−').\Illuminate\Support\Number::currency(abs($amount));
    $tendencies = ['over' => 'Over every year', 'under' => 'Under every year', 'on' => 'On plan', 'mixed' => 'Mixed'];
@endphp

<div class="d-flex flex-wrap justify-content-end align-items-center gap-2 mt-3 mb-2">
    @if ($ready)
        <button type="button" class="btn btn-sm btn-outline-secondary d-print-none"
                data-bs-toggle="modal" data-bs-target="#exportReportModal">Export</button>
    @endif
    @include('reports.partials.report-select', ['current' => \App\Enums\BudgetReport::Accuracy])
</div>

@if ($accuracy['state'] === 'empty')
    <div class="alert alert-info text-center mt-4">
        There are no categories yet. Set them up on the
        <a href="{{ route('budget.index', ['year' => $year]) }}" class="alert-link">Budget Planning page</a>.
    </div>
@elseif ($accuracy['state'] === 'no-history')
    <div class="alert alert-info text-center mt-4">
        No year up to {{ $year }} has both a budget and tracking, so there is no plan to check yet. This
        report fills in once a budgeted year has a month entered on the
        <a href="{{ route('tracking.index', ['year' => $year]) }}" class="alert-link">Tracking worksheet</a>.
    </div>
@else
    @php $latest = $accuracy['summaries'][end($years)]; @endphp
    <h2 class="h4">Plan Accuracy — {{ count($years) === 1 ? $years[0] : $years[0].'–'.end($years) }}</h2>
    <p class="text-muted small">
        How close each year's budget came to the year it was written for. Every year is measured over
        the months it tracked, against that many twelfths of its budget, so a part year is compared
        fairly. A line within {{ $tolerance }}% of its budget counts as on plan.
    </p>

    <div class="row g-3 mb-4">
        <div class="col-md-4">
            <div class="card h-100">
                <div class="card-body text-center">
                    <div class="text-secondary small">Typical miss per line, {{ $latest['year'] }}</div>
                    <div class="fs-3 fw-semibold">{{ $latest['typicalMiss'] === null ? '—' : $latest['typicalMiss'].'%' }}</div>
                    <div class="small text-secondary">how far spending lines landed from their budgets, over or under</div>
                </div>
            </div>
        </div>
        <div class="col-md-4">
            <div class="card h-100">
                <div class="card-body text-center">
                    <div class="text-secondary small">On plan, {{ $latest['year'] }}</div>
                    <div class="fs-3 fw-semibold">{{ $latest['onPlan'] }} of {{ $latest['lines'] }}</div>
                    <div class="small text-secondary">budgeted spending {{ Str::plural('line', $latest['lines']) }} within {{ $tolerance }}%</div>
                </div>
            </div>
        </div>
        <div class="col-md-4">
            <div class="card h-100">
                @php $leftDiff = $latest['leftActual'] - $latest['leftPlanned']; @endphp
                <div class="card-body text-center">
                    <div class="text-secondary small">Left over against the plan, {{ $latest['year'] }}</div>
                    <div class="fs-3 fw-semibold {{ $leftDiff < 0 ? 'text-danger' : 'text-success' }}">{{ $signed($leftDiff) }}</div>
                    <div class="small text-secondary">
                        planned <x-money :amount="$latest['leftPlanned']" /> and came to <x-money :amount="$latest['leftActual']" />
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="card mb-4">
        <div class="card-header">Year by year</div>
        <div class="table-responsive">
            <table class="table table-sm align-middle mb-0 text-nowrap">
                <thead>
                    <tr>
                        <th scope="col">Year</th>
                        <th scope="col" class="text-end d-none d-md-table-cell">{{ $out->totalLabel() }}, budget</th>
                        <th scope="col" class="text-end d-none d-md-table-cell">Actual</th>
                        <th scope="col" class="text-end">Off by</th>
                        <th scope="col" class="text-end">On plan</th>
                        <th scope="col" class="text-end">Typical miss</th>
                        <th scope="col" class="text-end d-none d-lg-table-cell">Left over, plan</th>
                        <th scope="col" class="text-end d-none d-sm-table-cell">Left over, actual</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach (array_reverse($accuracy['summaries']) as $summary)
                        @php $off = $summary['actual'][$out->value] - $summary['budget'][$out->value]; @endphp
                        <tr>
                            <td>
                                {{ $summary['year'] }}
                                <div class="small text-secondary">
                                    {{ $summary['trackedMonths'] }} {{ Str::plural('month', $summary['trackedMonths']) }}@if ($summary['estimated']), estimated months left out @endif
                                </div>
                            </td>
                            <td class="text-end d-none d-md-table-cell"><x-money :amount="$summary['budget'][$out->value]" /></td>
                            <td class="text-end d-none d-md-table-cell"><x-money :amount="$summary['actual'][$out->value]" /></td>
                            <td class="text-end {{ $tone($out, $off) }}">
                                {{ $signed($off) }}
                                @if ($summary['budget'][$out->value] > 0)
                                    <div class="small text-secondary">{{ (int) round($off / $summary['budget'][$out->value] * 100) }}%</div>
                                @endif
                            </td>
                            <td class="text-end">{{ $summary['onPlan'] }} of {{ $summary['lines'] }}</td>
                            <td class="text-end">{{ $summary['typicalMiss'] === null ? '—' : $summary['typicalMiss'].'%' }}</td>
                            <td class="text-end d-none d-lg-table-cell"><x-money :amount="$summary['leftPlanned']" /></td>
                            <td class="text-end d-none d-sm-table-cell {{ $summary['leftActual'] < 0 ? 'text-danger' : '' }}"><x-money :amount="$summary['leftActual']" /></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <div class="card-footer small text-secondary">
            <em>Off by</em> is the year's spending against its budget, where lines over and lines under cancel.
            <em>Typical miss</em> does not cancel: it is every spending line's distance from its budget, either
            way, as a share of those budgets. A year can land on its total with most lines wrong.
            @if (collect($accuracy['summaries'])->sum('unbudgeted') > 0)
                Spending on lines with no budget is in the totals and not in the line counts.
            @endif
        </div>
    </div>

    @if (count($years) > 1)
        <div class="row g-3 mb-4">
            @foreach (['over' => 'Over budget every year', 'under' => 'Under budget every year'] as $key => $title)
                <div class="col-lg-6">
                    <div class="card h-100">
                        <div class="card-header">{{ $title }}</div>
                        @if ($accuracy[$key]->isEmpty())
                            <div class="card-body">
                                <p class="text-secondary text-center my-4 mb-0">No line has been {{ $key }} in every budgeted year.</p>
                            </div>
                        @else
                            <ul class="list-group list-group-flush">
                                @foreach ($accuracy[$key] as $row)
                                    <li class="list-group-item d-flex justify-content-between align-items-center gap-2">
                                        <span>
                                            {{ $row->name }}
                                            <span class="text-secondary small">{{ $row->group_name }} · {{ $row->budgeted_years }} years</span>
                                        </span>
                                        <span class="fw-semibold text-nowrap {{ $tone($row->cash_flow, $row->average_miss) }}">
                                            {{ $signed($row->average_miss) }}<span class="text-secondary fw-normal small"> / yr</span>
                                        </span>
                                    </li>
                                @endforeach
                            </ul>
                            <div class="card-footer small text-secondary">
                                The average distance from budget across those years. A line that misses the same
                                way every year is a budget to change, more than a habit.
                                <a href="{{ route('reports.budget.planner', $year) }}">Next-Year Planner</a> suggests a figure.
                            </div>
                        @endif
                    </div>
                </div>
            @endforeach
        </div>
    @endif

    <div class="text-center mb-3">
        <button class="btn btn-sm btn-outline-secondary collapse-toggle collapsed d-print-none" type="button"
                data-bs-toggle="collapse" data-bs-target="#accuracyDetail"
                aria-expanded="false" aria-controls="accuracyDetail">
            <span class="when-collapsed">Show every line</span>
            <span class="when-expanded">Hide every line</span>
        </button>
    </div>

    <div class="collapse" id="accuracyDetail">
        <div class="table-responsive text-nowrap mb-4">
            <table class="table table-sm table-bordered table-hover align-middle report-table">
                <thead>
                    <tr>
                        <th scope="col" class="sticky-col">Category</th>
                        @foreach ($years as $y)
                            <th scope="col" class="text-end">{{ $y }}</th>
                        @endforeach
                        <th scope="col">Record</th>
                    </tr>
                </thead>
                <tbody>
                @foreach ([$in, $out, $moved] as $flow)
                    @continue(! isset($accuracy['sections'][$flow->value]))
                    <tr>
                        <td colspan="{{ count($years) + 2 }}" class="text-center"><h4 class="my-1 section-heading">{{ $flow->sectionHeading() }}</h4></td>
                    </tr>
                    @foreach ($accuracy['sections'][$flow->value] as $groupName => $group)
                        @foreach ($group['rows'] as $row)
                            <tr>
                                <td class="sticky-col">
                                    {{ $row->name }}
                                    <div class="small text-secondary">{{ $groupName }}</div>
                                </td>
                                @foreach ($years as $y)
                                    @include('reports.partials.accuracy-cell', ['cell' => $row->cells[$y]])
                                @endforeach
                                <td class="text-secondary">{{ $tendencies[$row->tendency] ?? '—' }}</td>
                            </tr>
                        @endforeach
                        <tr class="table-secondary fw-semibold">
                            <td class="sticky-col">{{ $groupName }}</td>
                            @foreach ($years as $y)
                                @include('reports.partials.accuracy-cell', ['cell' => $group['cells'][$y]])
                            @endforeach
                            <td></td>
                        </tr>
                    @endforeach
                @endforeach
                </tbody>
            </table>
        </div>
        <p class="small text-secondary">
            Each cell is actual less budget for the months that year tracked, and the same as a share of the
            budget. A dash is a year the line had neither.
        </p>
    </div>

    @include('reports.partials.export-modal', [
        'exportTitle' => 'Export Plan Accuracy',
        'exportUrl' => route('reports.budget.export', ['year' => $year, 'report' => \App\Enums\BudgetReport::Accuracy->value]),
        'pdfBlurb' => 'The page as you see it.',
        'csvBlurb' => 'Every line with its budget, actual and difference for each year.',
    ])
@endif
@include('reports.partials.year-arrows', ['report' => \App\Enums\BudgetReport::Accuracy])
@endsection
