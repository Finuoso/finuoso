@extends('layouts.app')

@section('title', 'Finuoso: Budget Report — Year-End Forecast')

@section('main-class', 'container-fluid container-cards')

@section('content')
<x-year-nav :year="$year" :prev-year="$prevYear" :next-year="$nextYear" :max-year="$maxYear"
            :years="$navigableYears" route="reports.budget.forecast" title="Budget report" class="sticky-year-nav">
    @if ($year !== $calendarYear)
        <a href="{{ route('reports.budget.forecast', $calendarYear) }}" class="small text-decoration-none mt-1 d-inline-block d-print-none">
            Return to current year ({{ $calendarYear }})
        </a>
    @endif
</x-year-nav>

@php
    $ready = $forecast['state'] === 'ready';
    $complete = $forecast['complete'];
    $left = $forecast['left'];
    $tracked = $forecast['trackedMonths'];
    $endLabel = $complete ? 'Actual' : 'Projected';
    $in = \App\Enums\CashFlow::Income;
    $out = \App\Enums\CashFlow::Expense;
    $moved = \App\Enums\CashFlow::Transfer;
    // Left over reads green above zero and red below it; the planner's amber
    // band is about a budget being nearly spent and says nothing here.
    $tone = fn (float $amount) => $amount < 0 ? 'text-danger' : 'text-success';
@endphp

<div class="d-flex flex-wrap justify-content-end align-items-center gap-2 mt-3 mb-2">
    @if ($ready)
        <button type="button" class="btn btn-sm btn-outline-secondary d-print-none"
                data-bs-toggle="modal" data-bs-target="#exportReportModal">Export</button>
    @endif
    @include('reports.partials.report-select', ['current' => \App\Enums\BudgetReport::Forecast])
</div>

@if ($forecast['state'] === 'empty')
    <div class="alert alert-info text-center mt-4">
        There are no categories to forecast yet. Set them up on the
        <a href="{{ route('budget.index', ['year' => $year]) }}" class="alert-link">Budget Planning page</a>.
    </div>
@elseif ($forecast['state'] === 'not-started')
    <div class="alert alert-info text-center mt-4">
        {{ $year }} has not started, so there is nothing to forecast from yet. Its budget is on the
        <a href="{{ route('budget.index', ['year' => $year]) }}" class="alert-link">Budget Planning page</a>.
    </div>
@elseif ($forecast['state'] === 'untracked')
    <div class="alert alert-info text-center mt-4">
        Nothing is tracked for {{ $year }} yet. Enter a month on the
        <a href="{{ route('tracking.index', ['year' => $year]) }}" class="alert-link">Tracking worksheet</a>
        and this report will show where the year is heading.
    </div>
@else
    <h2 class="h4">Year-End Forecast — {{ $year }}</h2>
    <p class="text-muted small">
        @if ($complete)
            {{ $year }} is complete, so this is how it ended rather than a forecast.
        @elseif ($tracked === 12)
            {{ $year }} is not over yet. All 12 months have entries, so these figures are what is tracked so far.
        @else
            Where {{ $year }} is heading, from {{ $tracked }} tracked {{ Str::plural('month', $tracked) }}.
        @endif
        <em>Left over</em> is money in, less money out, less transfers — what the year ends with that no
        line has claimed.
    </p>
    @include('reports.partials.open-year', ['open' => $forecast['open']])
    @include('reports.partials.estimated-lines', ['estimated' => $forecast['estimated']])

    <div class="row g-3 mb-4">
        <div class="col-md-4">
            <div class="card h-100">
                <div class="card-body text-center">
                    <div class="text-secondary small">{{ $complete ? 'Left over at year end' : 'Projected left over at year end' }}</div>
                    <div class="fs-3 fw-semibold {{ $tone($left['expected']) }}"><x-money :amount="$left['expected']" /></div>
                    <div class="small text-secondary">
                        @if (! $complete && abs($left['high'] - $left['low']) >= 1)
                            somewhere between <x-money :amount="$left['low']" /> and <x-money :amount="$left['high']" />
                        @else
                            <x-money :amount="$left['expected'] / 12" /> a month
                        @endif
                    </div>
                </div>
            </div>
        </div>
        <div class="col-md-4">
            <div class="card h-100">
                <div class="card-body text-center">
                    <div class="text-secondary small">Against the budget</div>
                    @if ($forecast['budgeted'])
                        <div class="fs-3 fw-semibold {{ $tone($left['versusPlan']) }}">
                            {{ $left['versusPlan'] >= 0 ? '+' : '−' }}<x-money :amount="abs($left['versusPlan'])" />
                        </div>
                        <div class="small text-secondary">the budget leaves <x-money :amount="$left['planned']" /></div>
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
                    <div class="text-secondary small">Left over so far</div>
                    <div class="fs-3 fw-semibold {{ $tone($left['soFar']) }}"><x-money :amount="$left['soFar']" /></div>
                    <div class="small text-secondary">through {{ $tracked }} tracked {{ Str::plural('month', $tracked) }}</div>
                </div>
            </div>
        </div>
    </div>

    <div class="row g-3 mb-4">
        @if ($forecast['methods'] !== [])
            <div class="col-lg-6">
                <div class="card h-100">
                    <div class="card-header">If the rest of the year…</div>
                    <ul class="list-group list-group-flush">
                        @foreach ($forecast['methods'] as $method)
                            <li class="list-group-item d-flex justify-content-between align-items-center gap-2">
                                <span>{{ $method['label'] }}</span>
                                <span class="fw-semibold text-nowrap {{ $tone($method['left']) }}"><x-money :amount="$method['left']" /></span>
                            </li>
                        @endforeach
                    </ul>
                    <div class="card-footer small text-secondary">
                        Each line is the whole year's left over under that one assumption. The headline
                        uses last year's months where last year tracked them, and this year's pace otherwise.
                    </div>
                </div>
            </div>
        @endif
        <div class="{{ $forecast['methods'] !== [] ? 'col-lg-6' : 'col-12' }}">
            <div class="card h-100">
                <div class="card-header">Furthest from plan</div>
                @if ($forecast['drivers']->isEmpty())
                    <div class="card-body">
                        <p class="text-secondary text-center my-4 mb-0">Every line is landing on its budget.</p>
                    </div>
                @else
                    <ul class="list-group list-group-flush">
                        @foreach ($forecast['drivers'] as $row)
                            <li class="list-group-item d-flex justify-content-between align-items-center gap-2">
                                <span>
                                    {{ $row->name }}
                                    <span class="text-secondary small">(<x-money :amount="$row->annual_budget" /> &rarr; <x-money :amount="$row->expected" />)</span>
                                </span>
                                <span class="fw-semibold text-nowrap {{ $tone($row->effect) }}">
                                    {{ $row->effect >= 0 ? '+' : '−' }}<x-money :amount="abs($row->effect)" />
                                </span>
                            </li>
                        @endforeach
                    </ul>
                    <div class="card-footer small text-secondary">
                        Budget &rarr; {{ Str::lower($endLabel) }}, and what that does to the money left over.
                    </div>
                @endif
            </div>
        </div>
    </div>

    @if ($forecast['samePoint'] !== [])
        <div class="card mb-4">
            <div class="card-header">The same point in earlier years</div>
            <div class="table-responsive">
                <table class="table table-sm align-middle mb-0 text-nowrap">
                    <thead>
                        <tr>
                            <th scope="col">Year</th>
                            <th scope="col" class="text-end">{{ $in->totalLabel() }}</th>
                            <th scope="col" class="text-end">{{ $out->totalLabel() }}</th>
                            <th scope="col" class="text-end d-none d-sm-table-cell">{{ $moved->totalLabel() }}</th>
                            <th scope="col" class="text-end">Left over</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($forecast['samePoint']['years'] as $point)
                            <tr @class(['fw-semibold' => $point['year'] === $year])>
                                <td>{{ $point['year'] }}</td>
                                <td class="text-end"><x-money :amount="$point['flows'][$in->value]" /></td>
                                <td class="text-end"><x-money :amount="$point['flows'][$out->value]" /></td>
                                <td class="text-end d-none d-sm-table-cell"><x-money :amount="$point['flows'][$moved->value]" /></td>
                                <td class="text-end {{ $tone($point['left']) }}"><x-money :amount="$point['left']" /></td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <div class="card-footer small text-secondary">
                Each year through the same {{ $forecast['samePoint']['months'] }}
                {{ Str::plural('month', $forecast['samePoint']['months']) }} {{ $year }} has tracked, so a part
                year is never set beside a whole one.
                @if ($forecast['samePoint']['leftOut'] !== [])
                    {{ Arr::join($forecast['samePoint']['leftOut'], ', ', ' and ') }}
                    {{ count($forecast['samePoint']['leftOut']) === 1 ? 'is' : 'are' }} left out for not
                    tracking all of them.
                @endif
            </div>
        </div>
    @endif

    <div class="text-center mb-3">
        <button class="btn btn-sm btn-outline-secondary collapse-toggle collapsed d-print-none" type="button"
                data-bs-toggle="collapse" data-bs-target="#forecastDetail"
                aria-expanded="false" aria-controls="forecastDetail">
            <span class="when-collapsed">Show every line</span>
            <span class="when-expanded">Hide every line</span>
        </button>
    </div>

    <div class="collapse" id="forecastDetail">
        <div class="table-responsive text-nowrap mb-4">
            <table class="table table-sm table-bordered table-hover align-middle report-table">
                <thead>
                    <tr>
                        <th scope="col" class="sticky-col">Category</th>
                        <th scope="col" class="text-end">Budget</th>
                        <th scope="col" class="text-end">So far</th>
                        <th scope="col" class="text-end table-secondary">{{ $endLabel }}</th>
                        @unless ($complete)
                            <th scope="col" class="text-end">Range</th>
                        @endunless
                        <th scope="col" class="text-end">Effect on left over</th>
                    </tr>
                </thead>
                <tbody>
                @foreach ([$in, $out, $moved] as $flow)
                    @continue(! isset($forecast['sections'][$flow->value]))
                    <tr>
                        <td colspan="{{ $complete ? 5 : 6 }}" class="text-center"><h4 class="my-1 section-heading">{{ $flow->sectionHeading() }}</h4></td>
                    </tr>
                    @foreach ($forecast['sections'][$flow->value] as $groupName => $group)
                        @foreach ($group as $row)
                            <tr>
                                <td class="sticky-col">
                                    {{ $row->name }}
                                    <div class="small text-secondary">{{ $groupName }}</div>
                                </td>
                                <td class="text-end"><x-money :amount="$row->annual_budget" /></td>
                                <td class="text-end"><x-money :amount="$row->actual" /></td>
                                <td class="text-end fw-semibold"><x-money :amount="$row->expected" /></td>
                                @unless ($complete)
                                    <td class="text-end text-secondary">
                                        @if ($row->low !== null && abs($row->high - $row->low) >= 1)
                                            <x-money :amount="$row->low" /> – <x-money :amount="$row->high" />
                                        @else
                                            &mdash;
                                        @endif
                                    </td>
                                @endunless
                                <td class="text-end {{ abs($row->effect) >= 1 ? $tone($row->effect) : 'text-secondary' }}">
                                    @if (abs($row->effect) >= 1)
                                        {{ $row->effect >= 0 ? '+' : '−' }}<x-money :amount="abs($row->effect)" />
                                    @else
                                        on plan
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    @endforeach
                    <tr class="table-secondary fw-bold">
                        <td class="sticky-col">{{ $flow->totalLabel() }}</td>
                        <td class="text-end"><x-money :amount="$forecast['totals']['planned'][$flow->value]" /></td>
                        <td class="text-end"><x-money :amount="$forecast['totals']['soFar'][$flow->value]" /></td>
                        <td class="text-end"><x-money :amount="$forecast['totals']['expected'][$flow->value]" /></td>
                        @unless ($complete)
                            <td></td>
                        @endunless
                        <td></td>
                    </tr>
                @endforeach
                </tbody>
                <tfoot>
                    <tr class="table-primary fw-bold">
                        <td class="sticky-col">Left over</td>
                        <td class="text-end"><x-money :amount="$left['planned']" /></td>
                        <td class="text-end"><x-money :amount="$left['soFar']" /></td>
                        <td class="text-end"><x-money :amount="$left['expected']" /></td>
                        @unless ($complete)
                            <td class="text-end"><x-money :amount="$left['low']" /> – <x-money :amount="$left['high']" /></td>
                        @endunless
                        <td class="text-end">{{ $left['versusPlan'] >= 0 ? '+' : '−' }}<x-money :amount="abs($left['versusPlan'])" /></td>
                    </tr>
                </tfoot>
            </table>
        </div>
    </div>

    @if ($left['expected'] < 0)
        <div class="alert alert-warning">
            {{ $complete ? "{$year} ended" : "{$year} is projected to end" }}
            <x-money :amount="abs($left['expected'])" /> short.
            <a href="{{ route('reports.budget.focus', $year) }}" class="alert-link">Where to Focus</a>
            shows which lines account for it.
        </div>
    @elseif ($forecast['destinations'] !== [])
        {{-- Listed, never ranked: which of these is the better use of spare money
             is a question this report does not answer. Alphabetical for that reason. --}}
        <div class="card mb-4">
            <div class="card-header">Where it could go</div>
            <ul class="list-group list-group-flush">
                @foreach ($forecast['destinations'] as $destination)
                    <li class="list-group-item d-flex justify-content-between align-items-center gap-2">
                        <span>
                            <a href="{{ route($destination['route']) }}">{{ $destination['label'] }}</a>
                            <span class="text-secondary small">{{ $destination['detail'] }}</span>
                        </span>
                        @if ($destination['amount'] !== null)
                            <span class="text-nowrap"><x-money :amount="$destination['amount']" /></span>
                        @endif
                    </li>
                @endforeach
            </ul>
            <div class="card-footer small text-secondary">
                In alphabetical order. Each page works out its own answer; this report does not weigh one
                against another.
            </div>
        </div>
    @endif

    @include('reports.partials.export-modal', [
        'exportTitle' => "Export {$year} Forecast",
        'exportUrl' => route('reports.budget.export', ['year' => $year, 'report' => \App\Enums\BudgetReport::Forecast->value]),
        'pdfBlurb' => 'The page as you see it.',
        'csvBlurb' => 'Every line and every assumption as a spreadsheet, with yearly amounts.',
    ])
@endif
@include('reports.partials.year-arrows', ['report' => \App\Enums\BudgetReport::Forecast])
@endsection
