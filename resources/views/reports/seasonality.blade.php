@extends('layouts.app')

@section('title', 'Finuoso: Budget Report — Seasonality')

@section('main-class', 'container-fluid container-cards')

@section('content')
<x-year-nav :year="$year" :prev-year="$prevYear" :next-year="$nextYear" :max-year="$maxYear"
            :years="$navigableYears" route="reports.budget.seasonality" title="Budget report" class="sticky-year-nav">
    @if ($year !== $calendarYear)
        <a href="{{ route('reports.budget.seasonality', $calendarYear) }}" class="small text-decoration-none mt-1 d-inline-block d-print-none">
            Return to current year ({{ $calendarYear }})
        </a>
    @endif
</x-year-nav>

@php
    $ready = $seasonality['state'] === 'ready';
    $years = $seasonality['years'];
    $coverage = $seasonality['coverage'];
    $out = \App\Enums\CashFlow::Expense;
    $names = [1 => 'Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
    $full = [1 => 'January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];
    $whole = fn (float $amount) => \Illuminate\Support\Number::currency(round($amount), precision: 0);
    // A cell is shaded by its share of the row's own heaviest month, so every
    // row shows its shape whatever its size.
    $shade = fn (float $amount, float $peak) => $peak > 0 && $amount > 0
        ? 'background-color: rgba(var(--bs-primary-rgb), '.round(0.06 + 0.44 * $amount / $peak, 2).')' : '';
    $versus = fn (float $amount, float $typical) => $typical > 0
        ? (($amount >= $typical ? '+' : '−').abs((int) round(($amount - $typical) / $typical * 100)).'% against a typical month') : '';
@endphp

<div class="d-flex flex-wrap justify-content-end align-items-center gap-2 mt-3 mb-2">
    @if ($ready)
        <button type="button" class="btn btn-sm btn-outline-secondary d-print-none"
                data-bs-toggle="modal" data-bs-target="#exportReportModal">Export</button>
    @endif
    @include('reports.partials.report-select', ['current' => \App\Enums\BudgetReport::Seasonality])
</div>

@if ($seasonality['state'] === 'empty')
    <div class="alert alert-info text-center mt-4">
        There are no categories yet. Set them up on the
        <a href="{{ route('budget.index', ['year' => $year]) }}" class="alert-link">Budget Planning page</a>.
    </div>
@elseif ($seasonality['state'] === 'untracked')
    <div class="alert alert-info text-center mt-4">
        Nothing is tracked up to {{ $year }} yet. Enter a month on the
        <a href="{{ route('tracking.index', ['year' => $year]) }}" class="alert-link">Tracking worksheet</a>
        and this report will show which months each line lands in.
    </div>
@else
    @php $spending = $seasonality['totals'][$out->value]; @endphp
    <h2 class="h4">Seasonality — {{ count($years) === 1 ? $years[0] : $years[0].'–'.end($years) }}</h2>
    <p class="text-muted small">
        Which months each line lands in. Every month is its average over the
        {{ count($years) === 1 ? 'one year' : count($years).' years' }} that tracked it. A budget is one figure for
        the year, spread evenly unless a <a href="{{ route('bills.index') }}">bill</a> says when it is due, so a line
        with a season can read as over in its heavy months without anything being wrong.
        @if (count($years) === 1)
            One year is a shape, not yet a pattern.
        @endif
    </p>

    <div class="row g-3 mb-4">
        <div class="col-md-4">
            <div class="card h-100">
                <div class="card-body text-center">
                    <div class="text-secondary small">Heaviest month</div>
                    @if ($seasonality['heaviest'])
                        <div class="fs-3 fw-semibold">{{ $full[$seasonality['heaviest']['month']] }}</div>
                        <div class="small text-secondary">
                            <x-money :amount="$seasonality['heaviest']['amount']" /> ·
                            {{ $versus($seasonality['heaviest']['amount'], $seasonality['typicalMonth']) }}
                        </div>
                    @else
                        <div class="fs-3 fw-semibold text-muted">&mdash;</div>
                        <div class="small text-secondary">no spending is tracked</div>
                    @endif
                </div>
            </div>
        </div>
        <div class="col-md-4">
            <div class="card h-100">
                <div class="card-body text-center">
                    <div class="text-secondary small">Lightest month</div>
                    @if ($seasonality['lightest'])
                        <div class="fs-3 fw-semibold">{{ $full[$seasonality['lightest']['month']] }}</div>
                        <div class="small text-secondary">
                            <x-money :amount="$seasonality['lightest']['amount']" /> ·
                            {{ $versus($seasonality['lightest']['amount'], $seasonality['typicalMonth']) }}
                        </div>
                    @else
                        <div class="fs-3 fw-semibold text-muted">&mdash;</div>
                        <div class="small text-secondary">needs a second tracked month</div>
                    @endif
                </div>
            </div>
        </div>
        <div class="col-md-4">
            <div class="card h-100">
                <div class="card-body text-center">
                    <div class="text-secondary small">Lines with a season</div>
                    <div class="fs-3 fw-semibold">{{ $seasonality['seasonalCount'] }}</div>
                    <div class="small text-secondary">
                        whose heaviest month is at least {{ (int) \App\Services\BudgetSeasonalityService::PEAK_RATIO }}× their average
                    </div>
                </div>
            </div>
        </div>
    </div>

    <div class="row g-3 mb-4">
        <div class="col-lg-6">
            <div class="card h-100">
                <div class="card-header">{{ $out->sectionHeading() }} by month</div>
                <ul class="list-group list-group-flush season-bars">
                    @foreach ($spending->months as $month => $amount)
                        <li class="list-group-item d-flex align-items-center gap-2 py-1">
                            <span class="season-month text-secondary small">{{ $names[$month] }}</span>
                            <div class="progress flex-grow-1" role="presentation">
                                <div class="progress-bar" style="width: {{ $spending->peak > 0 ? round($amount / $spending->peak * 100) : 0 }}%"></div>
                            </div>
                            <span class="season-amount text-end text-nowrap small"><x-money :amount="$amount" /></span>
                        </li>
                    @endforeach
                </ul>
                <div class="card-footer small text-secondary">
                    A typical month is <x-money :amount="$seasonality['typicalMonth']" />.
                    @if (count($coverage) < 12)
                        {{ 12 - count($coverage) }} {{ Str::plural('month', 12 - count($coverage)) }} of the year
                        {{ 12 - count($coverage) === 1 ? 'has' : 'have' }} never been tracked and {{ 12 - count($coverage) === 1 ? 'is' : 'are' }} left out.
                    @endif
                </div>
            </div>
        </div>
        <div class="col-lg-6">
            <div class="card h-100">
                <div class="card-header">Lines with a season</div>
                @if ($seasonality['seasonal']->isEmpty())
                    <div class="card-body">
                        <p class="text-secondary text-center my-4 mb-0">
                            @if (count($coverage) < 6)
                                A season needs at least six tracked months of the year to be called.
                            @else
                                Every line comes in at about the same level through the year.
                            @endif
                        </p>
                    </div>
                @else
                    <ul class="list-group list-group-flush">
                        @foreach ($seasonality['seasonal'] as $row)
                            <li class="list-group-item d-flex justify-content-between align-items-center gap-2">
                                <span>
                                    {{ $row->name }}
                                    <span class="text-secondary small">
                                        {{ $row->group_name }} · heavy in
                                        {{ collect($row->peak_months)->map(fn ($m) => $names[$m])->join(', ', ' and ') }}
                                    </span>
                                </span>
                                <span class="text-nowrap text-end">
                                    <span class="fw-semibold"><x-money :amount="$row->peak" /></span>
                                    <div class="small text-secondary">against <x-money :amount="$row->average" /> a month</div>
                                </span>
                            </li>
                        @endforeach
                    </ul>
                    <div class="card-footer small text-secondary">
                        Ranked by how far the heaviest month stands above the line's own average.
                        @if ($seasonality['seasonalCount'] > $seasonality['seasonal']->count())
                            {{ $seasonality['seasonalCount'] - $seasonality['seasonal']->count() }} more are marked in the table below.
                        @endif
                    </div>
                @endif
            </div>
        </div>
    </div>

    <div class="table-responsive text-nowrap mb-2">
        <table class="table table-sm table-bordered align-middle report-table season-table">
            <thead>
                <tr>
                    <th scope="col" class="sticky-col">Category</th>
                    @foreach ($coverage as $month => $count)
                        <th scope="col" class="text-end">{{ $names[$month] }}</th>
                    @endforeach
                    <th scope="col" class="text-end">A month</th>
                    <th scope="col" class="text-end">Budget ÷ 12</th>
                </tr>
            </thead>
            <tbody>
            @foreach (\App\Enums\CashFlow::cases() as $flow)
                @continue(! isset($seasonality['sections'][$flow->value]))
                <tr>
                    <td colspan="{{ count($coverage) + 3 }}" class="text-center"><h4 class="my-1 section-heading">{{ $flow->sectionHeading() }}</h4></td>
                </tr>
                @foreach ($seasonality['sections'][$flow->value] as $row)
                    <tr>
                        <td class="sticky-col">
                            {{ $row->name }}
                            <div class="small text-secondary">{{ $row->group_name }}@if ($row->seasonal) · seasonal @endif</div>
                        </td>
                        @foreach ($row->months as $month => $amount)
                            <td @class(['text-end', 'fw-semibold' => in_array($month, $row->peak_months, true), 'text-muted' => $amount == 0])
                                style="{{ $shade($amount, $row->peak) }}">{{ $amount == 0 ? '—' : $whole($amount) }}</td>
                        @endforeach
                        <td class="text-end">{{ $whole($row->average) }}</td>
                        <td class="text-end text-secondary">
                            @if ($row->monthly_budget > 0)
                                {{ $whole($row->monthly_budget) }}
                                @if ($row->months_over_budget)
                                    <div class="small">over in {{ $row->months_over_budget }}</div>
                                @endif
                            @else
                                &mdash;
                            @endif
                        </td>
                    </tr>
                @endforeach
                @php $total = $seasonality['totals'][$flow->value]; @endphp
                <tr class="table-secondary fw-bold">
                    <td class="sticky-col">{{ $flow->totalLabel() }}</td>
                    @foreach ($total->months as $amount)
                        <td class="text-end">{{ $whole($amount) }}</td>
                    @endforeach
                    <td class="text-end">{{ $whole($total->average) }}</td>
                    <td></td>
                </tr>
            @endforeach
            </tbody>
        </table>
    </div>
    <p class="small text-secondary mb-4">
        Whole dollars. Each row is shaded against its own heaviest month, so the shading shows the shape of
        a line and says nothing about its size. <em>Budget ÷ 12</em> is {{ $year }}'s, with the number of
        months that usually run past it — the months the
        <a href="{{ route('tracking.index', ['year' => $year]) }}">Tracking worksheet</a> will tint.
    </p>

    @include('reports.partials.export-modal', [
        'exportTitle' => 'Export Seasonality',
        'exportUrl' => route('reports.budget.export', ['year' => $year, 'report' => \App\Enums\BudgetReport::Seasonality->value]),
        'pdfBlurb' => 'The page as you see it.',
        'csvBlurb' => 'Every line by month as a spreadsheet, to the cent.',
    ])
@endif
@include('reports.partials.year-arrows', ['report' => \App\Enums\BudgetReport::Seasonality])
@endsection
