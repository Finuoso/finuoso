@extends('layouts.app')

@section('title', 'Finuoso: Budget Report — Next-Year Planner')

{{-- A table of up to nine columns sharing the page with three cards: the
     wide-grid rule's .container-cards case, as on the Summary report. --}}
@section('main-class', 'container-fluid container-cards')

@section('content')
<x-year-nav :year="$year" :prev-year="$prevYear" :next-year="$nextYear" :max-year="$maxYear"
            :years="$navigableYears" route="reports.budget.planner" title="Budget report" class="sticky-year-nav">
    @if ($year !== $calendarYear)
        <a href="{{ route('reports.budget.planner', $calendarYear) }}" class="small text-decoration-none mt-1 d-inline-block d-print-none">
            Return to current year ({{ $calendarYear }})
        </a>
    @endif
</x-year-nav>

@php
    $ready = $plan['state'] === 'ready';
    $planYear = $plan['planYear'];
    $currentLabel = $plan['complete'] ? 'Actual' : 'Projected';
    $showLast = $plan['lastYearTracked'];
    $showAverage = count($plan['historyYears']) >= 2;
    $showNext = $plan['hasNextBudget'];
    // Where "open this line's items" goes: next year's budget once it exists,
    // since that is the one being planned, and this year's until then.
    $itemizeYear = $showNext ? $planYear : $year;
    $colCount = 5 + ($showLast ? 2 : 0) + ($showAverage ? 1 : 0) + ($showNext ? 1 : 0);
    $money0 = fn ($amount) => \Illuminate\Support\Number::currency((float) $amount, precision: 0);
@endphp

<div class="d-flex flex-wrap justify-content-end align-items-center gap-2 mt-3 mb-2">
    {{-- The report is read-only by rule; this is the door to the one place that
         writes from it — the guided form of Manage Budgets' Add — offered only
         while the year it plans has no budget, or holds only the first-run setup's
         placeholders (the placeholder rule), the cases the wizard takes. --}}
    @if ($ready && $plan['canPlanNext'] && $planYear <= $maxYear)
        <a class="btn btn-sm btn-primary d-print-none" href="{{ route('budget.plan.start', $planYear) }}">Plan {{ $planYear }} step by step</a>
    @endif
    @if ($ready)
        <button type="button" class="btn btn-sm btn-outline-secondary d-print-none"
                data-bs-toggle="modal" data-bs-target="#exportReportModal">Export</button>
    @endif
    @include('reports.partials.report-select', ['current' => \App\Enums\BudgetReport::Planner])
</div>

@if (! $ready)
    <div class="alert alert-info text-center mt-4">
        There are no categories to plan yet. Set them up on the
        <a href="{{ route('budget.index', ['year' => $year]) }}" class="alert-link">Budget Planning page</a>.
    </div>
@else
    <h2 class="h4">Next-Year Planner — {{ $planYear }}</h2>
    <p class="text-muted small">
        What each line's own history suggests for {{ $planYear }}, read from {{ $year }}.
        @if ($plan['missingMonths'] !== [])
            {{ $year }} is complete, but its figures cover only the {{ $plan['trackedMonths'] }} tracked
            {{ Str::plural('month', $plan['trackedMonths']) }}.
        @elseif ($plan['complete'] && $plan['trackedMonths'] > 0)
            {{ $year }} is complete, so its figures are what was tracked.
        @elseif ($plan['trackedMonths'] === 12)
            {{ $year }} is not over yet. All 12 months have entries, so its figures are what is tracked so far.
        @elseif ($plan['currentUsable'])
            {{ $year }} figures are projected to year end from {{ $plan['trackedMonths'] }} tracked
            {{ Str::plural('month', $plan['trackedMonths']) }}; the range under one is where the other
            ways of projecting it land.
        @elseif ($plan['hasHistory'])
            {{ $year }} has too little tracked to plan from yet, so suggestions lean on earlier years.
        @endif
        A suggestion is where a line now stands, not a forecast of where it is going; the Why column
        says which figure it is.
    </p>
    @include('reports.partials.open-year', ['open' => $plan['open']])
    @if ($plan['missingMonths'] !== [])
        @include('reports.partials.missing-months', ['year' => $year, 'missing' => $plan['missingMonths']])
    @endif
    @if ($plan['partialYears'] !== [])
        <p class="text-muted small">
            An earlier year counts only when all {{ \App\Services\BudgetPlannerReportService::HISTORY_MONTHS }}
            months are tracked, so these are left out:
            @foreach ($plan['partialYears'] as $partialYear => $months)
                {{ $partialYear }} ({{ $months }} {{ Str::plural('month', $months) }}){{ $loop->last ? '.' : ',' }}
            @endforeach
        </p>
    @endif

    @unless ($plan['hasHistory'] || $plan['missingMonths'] !== [])
        <div class="alert alert-info">
            {{ $plan['partialYears'] === [] ? 'Nothing is tracked yet' : 'No full year is tracked yet' }},
            so every suggestion below is the {{ $year }} budget carried forward.
            Suggestions get better with history —
            <a href="{{ route('backfill.index') }}" class="alert-link">add the years before you started</a>.
        </div>
    @endunless

    <div class="row g-3 mb-4">
        <div class="col-md-4">
            <div class="card h-100">
                <div class="card-body text-center">
                    <div class="text-secondary small">Left over in {{ $planYear }} under the suggestions</div>
                    <div class="fs-3 fw-semibold {{ $plan['remaining']['suggested']['tint'] }}">
                        <x-money :amount="$plan['remaining']['suggested']['amount']" />
                    </div>
                    <div class="small text-secondary">
                        <x-money :amount="$plan['remaining']['suggested']['amount'] / 12" /> a month
                    </div>
                </div>
            </div>
        </div>
        <div class="col-md-4">
            <div class="card h-100">
                <div class="card-body text-center">
                    @if ($showNext)
                        <div class="text-secondary small">Left over in the {{ $planYear }} budget as written</div>
                        <div class="fs-3 fw-semibold {{ $plan['remaining']['next_budget']['tint'] }}">
                            <x-money :amount="$plan['remaining']['next_budget']['amount']" />
                        </div>
                    @else
                        <div class="text-secondary small">Left over in the {{ $year }} budget, for comparison</div>
                        <div class="fs-3 fw-semibold {{ $plan['remaining']['budget']['tint'] }}">
                            @if ($plan['remaining']['budget']['tint'] === \App\Support\BudgetRemaining::NONE)
                                &mdash;
                            @else
                                <x-money :amount="$plan['remaining']['budget']['amount']" />
                            @endif
                        </div>
                    @endif
                    <div class="small text-secondary">in, less out, less transfers</div>
                </div>
            </div>
        </div>
        <div class="col-md-4">
            <div class="card h-100">
                <div class="card-body text-center">
                    <div class="text-secondary small">Lines worth a second look</div>
                    <div class="fs-3 fw-semibold">{{ $plan['attentionCount'] }}</div>
                    <div class="small text-secondary">marked in the Why column</div>
                </div>
            </div>
        </div>
    </div>

    <div class="table-responsive text-nowrap mb-2">
        <table class="table table-sm table-bordered table-hover align-middle report-table planner-table">
            <thead>
                <tr>
                    <th scope="col" class="sticky-col">Category</th>
                    <th scope="col" class="text-end">{{ $year }} Budget</th>
                    <th scope="col" class="text-end">{{ $year }} {{ $currentLabel }}</th>
                    @if ($showLast)
                        <th scope="col" class="text-end">{{ $year - 1 }} Actual</th>
                        <th scope="col" class="text-end">Change</th>
                    @endif
                    @if ($showAverage)
                        <th scope="col" class="text-end">Average</th>
                    @endif
                    <th scope="col" class="text-end table-secondary">Suggested {{ $planYear }}</th>
                    <th scope="col">Why</th>
                    @if ($showNext)
                        <th scope="col" class="text-end table-secondary">{{ $planYear }} Budget</th>
                    @endif
                </tr>
            </thead>
            <tbody>
            @foreach ([\App\Enums\CashFlow::Income, \App\Enums\CashFlow::Expense, \App\Enums\CashFlow::Transfer] as $flow)
                @continue(! isset($plan['sections'][$flow->value]))
                <tr>
                    <td colspan="{{ $colCount }}" class="text-center"><h4 class="my-1 section-heading">{{ $flow->sectionHeading() }}</h4></td>
                </tr>
                @foreach ($plan['sections'][$flow->value] as $groupName => $group)
                    @foreach ($group as $row)
                        <tr>
                            <td class="sticky-col">
                                {{ $row->name }}
                                <div class="small text-secondary">{{ $groupName }}</div>
                            </td>
                            <td class="text-end"><x-money :amount="$row->annual_budget" /></td>
                            <td class="text-end">
                                @if ($row->current === null)
                                    <span class="text-muted">&mdash;</span>
                                @else
                                    <x-money :amount="$row->current" />
                                    {{-- Where the other ways of projecting the line land;
                                         the Year-End Forecast prints the same spread. --}}
                                    @if (! $plan['complete'] && $row->current_low !== null && abs($row->current_high - $row->current_low) >= 1)
                                        <div class="small text-secondary planner-spread">{{ $money0($row->current_low) }} – {{ $money0($row->current_high) }}</div>
                                    @endif
                                @endif
                            </td>
                            @if ($showLast)
                                <td class="text-end">
                                    @if ($row->last === null)
                                        <span class="text-muted">&mdash;</span>
                                    @else
                                        <x-money :amount="$row->last" />
                                    @endif
                                </td>
                                <td class="text-end">
                                    @if ($row->trend === null)
                                        <span class="text-muted">&mdash;</span>
                                    @elseif ($row->trend['direction'] === 'flat')
                                        <span class="text-secondary">flat</span>
                                    @else
                                        {{-- Up is the costly direction for spending and the welcome
                                             one for money coming in; a transfer is neither. --}}
                                        @php
                                            $up = $row->trend['direction'] === 'up';
                                            $tone = match ($flow) {
                                                \App\Enums\CashFlow::Expense => $up ? 'text-danger' : 'text-success',
                                                \App\Enums\CashFlow::Income => $up ? 'text-success' : 'text-danger',
                                                default => '',
                                            };
                                        @endphp
                                        <span class="{{ $tone }}">{{ $up ? '▲' : '▼' }} {{ abs($row->trend['pct']) }}%</span>
                                    @endif
                                </td>
                            @endif
                            @if ($showAverage)
                                <td class="text-end">
                                    @if ($row->average === null)
                                        <span class="text-muted">&mdash;</span>
                                    @else
                                        <x-money :amount="$row->average" />
                                        <div class="small text-secondary">{{ $row->average_years }} years</div>
                                    @endif
                                </td>
                            @endif
                            <td class="text-end fw-semibold">
                                @if ($row->suggested === null)
                                    <span class="text-muted fw-normal">&mdash;</span>
                                @else
                                    {{ $money0($row->suggested) }}
                                    <div class="small text-secondary fw-normal">{{ $money0($row->suggested / 12) }} / mo</div>
                                @endif
                            </td>
                            <td class="text-wrap planner-why">
                                {{ $row->reason }}
                                @foreach ($row->flags as $flag)
                                    <span class="badge rounded-pill fw-normal {{ $flag['key'] === 'estimated' ? 'text-bg-light border' : 'text-bg-warning' }}">{{ $flag['label'] }}</span>
                                @endforeach
                                {{-- What a questioned line is made of. --}}
                                @include('reports.partials.category-makeup', [
                                    'items' => $row->items,
                                    'recurring' => $row->recurring,
                                    'categoryId' => $row->category_id,
                                ])
                            </td>
                            @if ($showNext)
                                <td class="text-end">
                                    <x-money :amount="$row->next_budget" />
                                    @if ($row->gap !== null && abs($row->gap) >= 1)
                                        <div class="small text-secondary">
                                            {{ $money0(abs($row->gap)) }} {{ $row->gap > 0 ? 'above' : 'below' }}
                                        </div>
                                    @endif
                                </td>
                            @endif
                        </tr>
                    @endforeach
                @endforeach
                @php($total = $plan['totals'][$flow->value])
                <tr class="table-secondary fw-bold">
                    <td class="sticky-col">{{ $flow->totalLabel() }}</td>
                    <td class="text-end"><x-money :amount="$total['budget']" /></td>
                    <td class="text-end"><x-money :amount="$total['current']" /></td>
                    @if ($showLast)
                        <td></td>
                        <td></td>
                    @endif
                    @if ($showAverage)
                        <td></td>
                    @endif
                    <td class="text-end">{{ $money0($total['suggested']) }}</td>
                    <td></td>
                    @if ($showNext)
                        <td class="text-end"><x-money :amount="$total['next_budget']" /></td>
                    @endif
                </tr>
            @endforeach
            </tbody>
            <tfoot>
                <tr class="table-primary fw-bold">
                    <td class="sticky-col">Budget Remaining</td>
                    <td class="text-end"><x-money :amount="$plan['remaining']['budget']['amount']" /></td>
                    <td></td>
                    @if ($showLast)
                        <td></td>
                        <td></td>
                    @endif
                    @if ($showAverage)
                        <td></td>
                    @endif
                    <td class="text-end">{{ $money0($plan['remaining']['suggested']['amount']) }}</td>
                    <td></td>
                    @if ($showNext)
                        <td class="text-end"><x-money :amount="$plan['remaining']['next_budget']['amount']" /></td>
                    @endif
                </tr>
            </tfoot>
        </table>
    </div>

    <div class="d-flex flex-wrap justify-content-between align-items-start gap-3 mb-4">
        <p class="text-muted small mb-0 planner-note">
            A suggestion is this year's {{ $plan['complete'] ? 'actual' : 'projected year end' }}, or the
            latest full year tracked where {{ $year }} has under
            {{ \App\Services\BudgetPlannerReportService::MIN_MONTHS }} months tracked. Where that year
            stands well apart from the others, it is their average instead. Nothing is written to your
            budget from this page.
        </p>
        <a href="{{ route('budget.index', ['year' => $planYear]) }}" class="btn btn-primary d-print-none">
            {{ $showNext ? "Open the {$planYear} budget" : "Start the {$planYear} budget" }}
        </a>
    </div>

    @include('reports.partials.export-modal', [
        'exportTitle' => "Export {$planYear} Planner",
        'exportUrl' => route('reports.budget.export', ['year' => $year, 'report' => \App\Enums\BudgetReport::Planner->value]),
        'pdfBlurb' => 'The page as you see it.',
        'csvBlurb' => 'Every line as a spreadsheet, with yearly amounts — a starting point to edit before typing next year in.',
    ])
@endif
@include('reports.partials.year-arrows', ['report' => \App\Enums\BudgetReport::Planner])
@endsection
