@extends('layouts.app')

@section('title', 'Finuoso: Budget Report — Month in Review')

@section('main-class', 'container-fluid container-cards')

@section('content')
<x-year-nav :year="$year" :prev-year="$prevYear" :next-year="$nextYear" :max-year="$maxYear"
            :years="$navigableYears" route="reports.budget.month" title="Budget report" class="sticky-year-nav">
    @if ($year !== $calendarYear)
        <a href="{{ route('reports.budget.month', $calendarYear) }}" class="small text-decoration-none mt-1 d-inline-block d-print-none">
            Return to current year ({{ $calendarYear }})
        </a>
    @endif
</x-year-nav>

@php
    $ready = $review['state'] === 'ready';
    $month = $review['month'];
    $left = $review['left'];
    $in = \App\Enums\CashFlow::Income;
    $out = \App\Enums\CashFlow::Expense;
    $moved = \App\Enums\CashFlow::Transfer;
    $names = [1 => 'Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
    $full = [1 => 'January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
    $signed = fn (float $amount) => ($amount >= 0 ? '+' : '−').\Illuminate\Support\Number::currency(abs($amount));
    $leftTone = fn (float $amount) => $amount < 0 ? 'text-danger' : 'text-success';
    $tone = fn (\App\Enums\CashFlow $flow, float $diff) => match (true) {
        $flow === $moved || abs($diff) < 1 => '',
        ($diff > 0) === ($flow === $in) => 'text-success',
        default => 'text-danger',
    };
    // The months the recent average spans, oldest first.
    $recentLabel = collect($review['trailing'])->reverse()
        ->map(fn (array $at) => $names[$at[1]].($at[0] === $year ? '' : ' '.$at[0]))->join(', ', ' and ');
@endphp

<div class="d-flex flex-wrap justify-content-end align-items-center gap-2 mt-3 mb-2">
    @if ($ready)
        {{-- The budget review walk-through starts from the month on screen. --}}
        <a class="btn btn-sm btn-primary d-print-none"
           href="{{ route('reports.budget.walkthrough', ['year' => $year, 'month' => $month]) }}">Walk through {{ $full[$month] }}</a>
        <button type="button" class="btn btn-sm btn-outline-secondary d-print-none"
                data-bs-toggle="modal" data-bs-target="#exportReportModal">Export</button>
    @endif
    @include('reports.partials.report-select', ['current' => \App\Enums\BudgetReport::Month])
</div>

@if ($review['state'] === 'empty')
    <div class="alert alert-info text-center mt-4">
        There are no categories yet. Set them up on the
        <a href="{{ route('budget.index', ['year' => $year]) }}" class="alert-link">Budget Planning page</a>.
    </div>
@elseif ($review['state'] === 'untracked')
    <div class="alert alert-info text-center mt-4">
        Nothing is tracked for {{ $year }} yet. Enter a month on the
        <a href="{{ route('tracking.index', ['year' => $year]) }}" class="alert-link">Tracking worksheet</a>
        and it can be reviewed here.
    </div>
@else
    {{-- Every month of the year, so the strip never changes shape; a month with
         nothing tracked is shown and cannot be chosen. --}}
    <nav class="d-flex flex-wrap gap-1 mb-3 d-print-none" aria-label="Month">
        @foreach ($names as $number => $name)
            @if (in_array($number, $review['trackedMonths'], true))
                <a href="{{ route('reports.budget.month', ['year' => $year, 'month' => $number]) }}"
                   @class(['btn btn-sm', 'btn-primary' => $number === $month, 'btn-outline-secondary' => $number !== $month])
                   @if ($number === $month) aria-current="true" @endif>{{ $name }}</a>
            @else
                <span class="btn btn-sm btn-outline-secondary disabled" aria-disabled="true">{{ $name }}</span>
            @endif
        @endforeach
    </nav>

    <h2 class="h4">Month in Review — {{ $full[$month] }} {{ $year }}</h2>
    <p class="text-muted small">
        {{ $full[$month] }} beside three things it can be measured against: a twelfth of the year's budget,
        the months just before it, and the same month last year. <em>Left over</em> is money in, less money
        out, less transfers.
    </p>

    @include('reports.partials.month-missing', ['report' => $review, 'month' => $full[$month]])

    <div class="row g-3 mb-4">
        <div class="col-md-4">
            <div class="card h-100">
                <div class="card-body text-center">
                    <div class="text-secondary small">Left over in {{ $full[$month] }}</div>
                    <div class="fs-3 fw-semibold {{ $leftTone($left['actual']) }}"><x-money :amount="$left['actual']" /></div>
                    <div class="small text-secondary">
                        <x-money :amount="$review['totals']['actual'][$in->value]" /> in,
                        <x-money :amount="$review['totals']['actual'][$out->value]" /> out
                    </div>
                </div>
            </div>
        </div>
        <div class="col-md-4">
            <div class="card h-100">
                <div class="card-body text-center">
                    <div class="text-secondary small">Against a twelfth of the budget</div>
                    @if ($review['budgeted'])
                        <div class="fs-3 fw-semibold {{ $leftTone($left['actual'] - $left['budget']) }}">{{ $signed($left['actual'] - $left['budget']) }}</div>
                        <div class="small text-secondary">the budget leaves <x-money :amount="$left['budget']" /> a month</div>
                    @else
                        <div class="fs-3 fw-semibold text-muted">&mdash;</div>
                        <div class="small text-secondary">{{ $year }} has no budget to compare with</div>
                    @endif
                </div>
            </div>
        </div>
        <div class="col-md-4">
            <div class="card h-100">
                <div class="card-body text-center">
                    @if ($left['last_year'] !== null)
                        <div class="text-secondary small">Against {{ $full[$month] }} {{ $year - 1 }}</div>
                        <div class="fs-3 fw-semibold {{ $leftTone($left['actual'] - $left['last_year']) }}">{{ $signed($left['actual'] - $left['last_year']) }}</div>
                        <div class="small text-secondary">which left <x-money :amount="$left['last_year']" /></div>
                    @elseif ($left['recent'] !== null)
                        <div class="text-secondary small">Against recent months</div>
                        <div class="fs-3 fw-semibold {{ $leftTone($left['actual'] - $left['recent']) }}">{{ $signed($left['actual'] - $left['recent']) }}</div>
                        <div class="small text-secondary">{{ $recentLabel }} left <x-money :amount="$left['recent']" /> on average</div>
                    @else
                        <div class="text-secondary small">Against earlier months</div>
                        <div class="fs-3 fw-semibold text-muted">&mdash;</div>
                        <div class="small text-secondary">this is the first month tracked</div>
                    @endif
                </div>
            </div>
        </div>
    </div>

    <div class="row g-3 mb-4">
        <div class="col-lg-6">
            <div class="card h-100">
                <div class="card-header">Furthest over a twelfth of budget</div>
                @if ($review['overBudget']->isEmpty())
                    <div class="card-body">
                        <p class="text-secondary text-center my-4 mb-0">No budgeted spending line ran past its share this month.</p>
                    </div>
                @else
                    <ul class="list-group list-group-flush">
                        @foreach ($review['overBudget'] as $row)
                            <li class="list-group-item d-flex justify-content-between align-items-center gap-2">
                                <span>
                                    <a href="{{ route('reports.budget.category', ['year' => $year, 'category' => $row->category_id]) }}">{{ $row->name }}</a>
                                    <span class="text-secondary small">(<x-money :amount="$row->actual" /> against <x-money :amount="$row->budget" />)</span>
                                </span>
                                <span class="fw-semibold text-nowrap text-danger">{{ $signed($row->vs_budget) }}</span>
                            </li>
                        @endforeach
                    </ul>
                    <div class="card-footer small text-secondary">
                        A bill that comes a few times a year is over in the month it lands and under in the rest.
                        <a href="{{ route('reports.budget.seasonality', $year) }}">Seasonality</a> shows which lines those are.
                    </div>
                @endif
            </div>
        </div>
        <div class="col-lg-6">
            <div class="card h-100">
                <div class="card-header">Unlike recent months</div>
                @if ($review['trailing'] === [])
                    <div class="card-body">
                        <p class="text-secondary text-center my-4 mb-0">There is no earlier tracked month to compare with yet.</p>
                    </div>
                @elseif ($review['unusual']->isEmpty())
                    <div class="card-body">
                        <p class="text-secondary text-center my-4 mb-0">Every spending line came in near its recent level.</p>
                    </div>
                @else
                    <ul class="list-group list-group-flush">
                        @foreach ($review['unusual'] as $row)
                            <li class="list-group-item d-flex justify-content-between align-items-center gap-2">
                                <span>
                                    <a href="{{ route('reports.budget.category', ['year' => $year, 'category' => $row->category_id]) }}">{{ $row->name }}</a>
                                    <span class="text-secondary small">(<x-money :amount="$row->actual" /> · usually <x-money :amount="$row->recent" />)</span>
                                </span>
                                <span class="fw-semibold text-nowrap {{ $tone($out, $row->vs_recent) }}">{{ $signed($row->vs_recent) }}</span>
                            </li>
                        @endforeach
                    </ul>
                    <div class="card-footer small text-secondary">
                        Against the average of {{ $recentLabel }}, up or down.
                    </div>
                @endif
            </div>
        </div>
    </div>

    <div class="table-responsive text-nowrap mb-4">
        <table class="table table-sm table-bordered table-hover align-middle report-table">
            <thead>
                <tr>
                    <th scope="col" class="sticky-col">Category</th>
                    <th scope="col" class="text-end table-secondary">{{ $names[$month] }}</th>
                    <th scope="col" class="text-end">Budget ÷ 12</th>
                    <th scope="col" class="text-end">Difference</th>
                    <th scope="col" class="text-end">Recent average</th>
                    <th scope="col" class="text-end">{{ $names[$month] }} {{ $year - 1 }}</th>
                </tr>
            </thead>
            <tbody>
            @foreach ([$in, $out, $moved] as $flow)
                @continue(! isset($review['sections'][$flow->value]))
                <tr>
                    <td colspan="6" class="text-center"><h4 class="my-1 section-heading">{{ $flow->sectionHeading() }}</h4></td>
                </tr>
                @foreach ($review['sections'][$flow->value] as $row)
                    <tr>
                        <td class="sticky-col">
                            {{-- Each line drills into its own month-by-month page, as Where to Focus's do. --}}
                            <a href="{{ route('reports.budget.category', ['year' => $year, 'category' => $row->category_id]) }}">{{ $row->name }}</a>
                            <div class="small text-secondary">{{ $row->group_name }}</div>
                        </td>
                        <td class="text-end fw-semibold">
                            @if ($row->entered)<x-money :amount="$row->actual" />@elseif ($row->missing)<span class="text-muted">Not entered</span>@else<span class="text-muted">&mdash;</span>@endif
                        </td>
                        <td class="text-end">@if ($row->budget > 0)<x-money :amount="$row->budget" />@else<span class="text-muted">&mdash;</span>@endif</td>
                        <td class="text-end {{ $row->vs_budget === null ? 'text-muted' : $tone($flow, $row->vs_budget) }}">
                            {{ $row->vs_budget === null ? '—' : (abs($row->vs_budget) < 1 ? 'on plan' : $signed($row->vs_budget)) }}
                        </td>
                        <td class="text-end">@if ($row->recent !== null)<x-money :amount="$row->recent" />@else<span class="text-muted">&mdash;</span>@endif</td>
                        <td class="text-end">@if ($row->last_year !== null)<x-money :amount="$row->last_year" />@else<span class="text-muted">&mdash;</span>@endif</td>
                    </tr>
                @endforeach
                <tr class="table-secondary fw-bold">
                    <td class="sticky-col">{{ $flow->totalLabel() }}</td>
                    <td class="text-end"><x-money :amount="$review['totals']['actual'][$flow->value]" /></td>
                    <td class="text-end"><x-money :amount="$review['totals']['budget'][$flow->value]" /></td>
                    <td class="text-end">{{ $review['budgeted'] ? $signed($review['totals']['actual'][$flow->value] - $review['totals']['budget'][$flow->value]) : '' }}</td>
                    <td class="text-end">@if ($review['trailing'] !== [])<x-money :amount="$review['totals']['recent'][$flow->value]" />@endif</td>
                    <td class="text-end">@if ($review['hasLastYear'])<x-money :amount="$review['totals']['last_year'][$flow->value]" />@endif</td>
                </tr>
            @endforeach
            </tbody>
            <tfoot>
                <tr class="table-primary fw-bold">
                    <td class="sticky-col">Left over</td>
                    <td class="text-end"><x-money :amount="$left['actual']" /></td>
                    <td class="text-end"><x-money :amount="$left['budget']" /></td>
                    <td class="text-end">{{ $review['budgeted'] ? $signed($left['actual'] - $left['budget']) : '' }}</td>
                    <td class="text-end">@if ($left['recent'] !== null)<x-money :amount="$left['recent']" />@endif</td>
                    <td class="text-end">@if ($left['last_year'] !== null)<x-money :amount="$left['last_year']" />@endif</td>
                </tr>
            </tfoot>
        </table>
    </div>
    <p class="small text-secondary mb-4">
        @if ($review['trailing'] !== [])
            <em>Recent average</em> is {{ $recentLabel }} — the {{ count($review['trailing']) === 1 ? 'tracked month' : count($review['trailing']).' tracked months' }} before this one.
        @endif
        Month-by-month figures are on the
        <a href="{{ route('tracking.index', ['year' => $year, 'month' => $month]) }}">Tracking worksheet</a>.
    </p>

    @include('reports.partials.export-modal', [
        'exportTitle' => "Export {$full[$month]} {$year} in Review",
        'exportUrl' => route('reports.budget.export', ['year' => $year, 'report' => \App\Enums\BudgetReport::Month->value, 'month' => $month]),
        'pdfBlurb' => 'The page as you see it.',
        'csvBlurb' => 'Every line of the month with its three comparisons.',
    ])
@endif
@include('reports.partials.year-arrows', ['report' => \App\Enums\BudgetReport::Month])
@endsection
