@extends('layouts.app')

@section('title', 'Finuoso: Budget Report — Where to Focus')

@section('content')
{{-- The same sticky year band as the Summary report, pointed at this report's
     own route so moving between years stays on Where to Focus. --}}
<x-year-nav :year="$year" :prev-year="$prevYear" :next-year="$nextYear" :max-year="$maxYear"
            :years="$navigableYears" route="reports.budget.focus" title="Budget report" class="sticky-year-nav">
    @if ($year !== $calendarYear)
        <a href="{{ route('reports.budget.focus', $calendarYear) }}" class="small text-decoration-none mt-1 d-inline-block d-print-none">
            Return to current year ({{ $calendarYear }})
        </a>
    @endif
</x-year-nav>

@php
    $ready = $focus['state'] === 'ready';
    $tracked = $focus['trackedMonths'];
    $over = $focus['over'];
    $net = $focus['totalOver'] - $focus['totalUnder'];
@endphp

{{-- The selector renders in every state, the empty ones included: it is the way
     back to the Summary, and a reader who lands here on a year with nothing to
     show must not have to find the navbar to leave. Export only has something
     to export once there are figures. --}}
<div class="d-flex flex-wrap justify-content-end align-items-center gap-2 mt-3 mb-2">
    @if ($ready)
        <button type="button" class="btn btn-sm btn-outline-secondary d-print-none"
                data-bs-toggle="modal" data-bs-target="#exportReportModal">Export</button>
    @endif
    @include('reports.partials.report-select', ['current' => \App\Enums\BudgetReport::Focus])
</div>

@if ($focus['state'] === 'no-budget')
    <div class="alert alert-info text-center mt-4">
        No spending is budgeted for {{ $year }}, so there is nothing to be over. Set a budget on the
        <a href="{{ route('budget.index', ['year' => $year]) }}" class="alert-link">Budget Planning page</a>.
    </div>
@elseif ($focus['state'] === 'untracked')
    <div class="alert alert-info text-center mt-4">
        Nothing is tracked for {{ $year }} yet. Enter a month on the
        <a href="{{ route('tracking.index', ['year' => $year]) }}" class="alert-link">Tracking worksheet</a>
        and this report will show where it ran past the budget.
    </div>
@else
    <h2 class="h4">Where to Focus — {{ $year }}</h2>
    <p class="text-muted small">
        Spending over {{ $tracked }} tracked {{ Str::plural('month', $tracked) }}, measured against
        {{ $tracked }} {{ Str::plural('month', $tracked) }} of each line's budget. Lines are ranked by
        dollars over, so the top of the list is where a change moves the year the most.
    </p>
    @include('reports.partials.estimated-lines', ['estimated' => $focus['estimated']])
    @if ($focus['paycheckTax'] !== [])
        <p class="text-muted small">
            {{ Arr::join($focus['paycheckTax'], ', ', ' and ') }} {{ count($focus['paycheckTax']) === 1 ? 'is' : 'are' }}
            left out: tax taken from your pay is not spending you can cut back.
        </p>
    @endif

    @if ($over->isEmpty())
        <div class="alert alert-success text-center">
            Nothing is over budget for {{ $year }}. Every budgeted line is at or under its share so far.
        </div>
    @else
        <div class="row g-3 mb-4">
            <div class="col-md-4">
                <div class="card h-100">
                    <div class="card-body text-center">
                        <div class="text-secondary small">Over budget so far</div>
                        <div class="fs-3 fw-semibold text-danger"><x-money :amount="$focus['totalOver']" /></div>
                        <div class="small text-secondary">
                            across {{ $over->count() }} {{ Str::plural('category', $over->count()) }}
                        </div>
                    </div>
                </div>
            </div>
            <div class="col-md-4">
                <div class="card h-100">
                    <div class="card-body text-center">
                        <div class="text-secondary small">Where it is concentrated</div>
                        @if ($over->count() > \App\Services\BudgetFocusService::TOP)
                            <div class="fs-3 fw-semibold">{{ $focus['concentration']['pct'] }}%</div>
                            <div class="small text-secondary">
                                of it is in the top {{ $focus['concentration']['count'] }} categories
                            </div>
                        @else
                            <div class="fs-3 fw-semibold">{{ $over->count() }}</div>
                            <div class="small text-secondary">
                                {{ Str::plural('category', $over->count()) }} {{ $over->count() === 1 ? 'holds' : 'hold' }} all of it
                            </div>
                        @endif
                    </div>
                </div>
            </div>
            <div class="col-md-4">
                <div class="card h-100">
                    <div class="card-body text-center">
                        <div class="text-secondary small">Under budget elsewhere</div>
                        <div class="fs-3 fw-semibold text-success"><x-money :amount="$focus['totalUnder']" /></div>
                        <div class="small text-secondary">
                            @if ($net > 0)
                                leaving spending <x-money :amount="$net" /> over plan
                            @elseif ($net < 0)
                                so spending is still <x-money :amount="abs($net)" /> under plan
                            @else
                                which exactly covers it
                            @endif
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <div class="card mb-4">
            <div class="card-header">Where the overage is</div>
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0 focus-table">
                    <thead>
                        <tr>
                            <th scope="col">Category</th>
                            <th scope="col" class="text-end">Over by</th>
                            <th scope="col" class="d-none d-md-table-cell">Share</th>
                            <th scope="col" class="text-end d-none d-lg-table-cell">Spent / budget so far</th>
                            <th scope="col">Pattern</th>
                            @if ($focus['inProgress'])
                                <th scope="col" class="text-end d-none d-lg-table-cell">Projected year end</th>
                                <th scope="col" class="text-end d-none d-sm-table-cell">To land on budget</th>
                            @endif
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($over as $row)
                            <tr>
                                <td>
                                    {{-- Each line drills into its own month-by-month page. --}}
                                    <a href="{{ route('reports.budget.category', ['year' => $year, 'category' => $row->category_id]) }}">{{ $row->name }}</a>
                                    <div class="small text-secondary">{{ $row->group_name }}</div>
                                </td>
                                <td class="text-end fw-semibold text-danger text-nowrap"><x-money :amount="$row->over" /></td>
                                <td class="d-none d-md-table-cell">
                                    <div class="d-flex align-items-center gap-2">
                                        <div class="progress flex-grow-1" role="presentation">
                                            <div class="progress-bar bg-danger" style="width: {{ $row->share_pct }}%"></div>
                                        </div>
                                        <span class="small text-secondary text-nowrap">{{ $row->share_pct }}%</span>
                                    </div>
                                </td>
                                <td class="text-end text-nowrap d-none d-lg-table-cell">
                                    <x-money :amount="$row->actual" />
                                    <span class="text-secondary">/ <x-money :amount="$row->expected" /></span>
                                </td>
                                <td>
                                    @if ($row->pattern === null)
                                        <span class="text-muted">&mdash;</span>
                                    @else
                                        {{-- A phone keeps three columns — the line, the dollars
                                             and this — so the label must not wrap and the
                                             steady note waits for a wider screen. --}}
                                        <span class="text-nowrap">{{ match ($row->pattern) {
                                            'most' => 'Most months',
                                            'some' => 'Some months',
                                            'once' => 'One month',
                                        } }}</span>
                                        <div class="small text-secondary">
                                            <span class="text-nowrap">over in {{ $row->months_over }} of {{ $tracked }}</span>@if ($row->steady)<span class="d-none d-md-inline">, about the same each month</span>@endif
                                        </div>
                                    @endif
                                </td>
                                @if ($focus['inProgress'])
                                    <td class="text-end text-nowrap d-none d-lg-table-cell">
                                        <x-money :amount="$row->projected" />
                                        <div class="small text-secondary">budget <x-money :amount="$row->annual_budget" /></div>
                                    </td>
                                    <td class="text-end text-nowrap d-none d-sm-table-cell">
                                        @if ($row->budget_spent)
                                            <span class="text-danger">Year's budget spent</span>
                                        @else
                                            <x-money :amount="$row->to_land" /><span class="text-secondary"> / mo</span>
                                        @endif
                                    </td>
                                @endif
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <div class="card-footer small text-secondary">
                A month counts as over when it is above that month's budget: a twelfth of the year's, with
                your <a href="{{ route('bills.index') }}">bills</a> counted in the months they are due.
                @if ($focus['inProgress'])
                    <em>To land on budget</em> is what each remaining month can carry and still finish the
                    year on its budget.
                @endif
                Choose a line to see it month by month.
            </div>
        </div>
    @endif

    @if ($focus['unbudgeted']->isNotEmpty())
        <div class="card mb-4">
            <div class="card-header d-flex justify-content-between align-items-center gap-2">
                <span>Spent with no budget</span>
                <span class="fw-semibold"><x-money :amount="$focus['unbudgetedTotal']" /></span>
            </div>
            <ul class="list-group list-group-flush">
                @foreach ($focus['unbudgeted'] as $row)
                    <li class="list-group-item d-flex justify-content-between align-items-center gap-2">
                        <span>
                            <a href="{{ route('reports.budget.category', ['year' => $year, 'category' => $row->category_id]) }}">{{ $row->name }}</a>
                            <span class="small text-secondary">
                                {{ $row->group_name }} · {{ $row->months }} {{ Str::plural('month', $row->months) }}
                            </span>
                        </span>
                        <span class="text-nowrap"><x-money :amount="$row->actual" /></span>
                    </li>
                @endforeach
            </ul>
            <div class="card-footer small text-secondary">
                These have tracked spending and no {{ $year }} budget, so nothing above counts them. Give
                each a figure on the
                <a href="{{ route('budget.index', ['year' => $year]) }}">Budget Planning page</a>
                to bring them into the plan.
            </div>
        </div>
    @endif

    @include('reports.partials.export-modal', [
        'exportTitle' => "Export {$year} Where to Focus",
        'exportUrl' => route('reports.budget.export', ['year' => $year, 'report' => \App\Enums\BudgetReport::Focus->value]),
        'pdfBlurb' => 'The page as you see it.',
        'csvBlurb' => 'Every line on the page as a spreadsheet, including the columns a narrow screen hides.',
    ])
@endif
@include('reports.partials.year-arrows', ['report' => \App\Enums\BudgetReport::Focus])
@endsection
