@extends('layouts.app')

@section('title', 'Finuoso: Budget Report — Category Detail')

@section('main-class', 'container-fluid container-cards')

@section('content')
{{-- The year band keeps ?category= on every year it links to, so moving
     between years keeps reading the same line. --}}
<x-year-nav :year="$year" :prev-year="$prevYear" :next-year="$nextYear" :max-year="$maxYear"
            :years="$navigableYears" route="reports.budget.category" :query="$carry"
            title="Budget report" class="sticky-year-nav">
    @if ($year !== $calendarYear)
        <a href="{{ route('reports.budget.category', ['year' => $calendarYear, ...$carry]) }}" class="small text-decoration-none mt-1 d-inline-block d-print-none">
            Return to current year ({{ $calendarYear }})
        </a>
    @endif
</x-year-nav>

@php
    $names = [1 => 'Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
    $signed = fn (float $amount) => ($amount >= 0 ? '+' : '−').\Illuminate\Support\Number::currency(abs($amount));
    $ready = $detail !== null && $detail['state'] === 'ready';
    // Each picker option carries its own page's address, so choosing one is a
    // plain navigation (the report selector's shape) and every line's page is
    // reachable from a link, not only from a script.
    $categoryUrl = fn ($option) => route('reports.budget.category', [$year, $option->id]);
@endphp

<div class="d-flex flex-wrap justify-content-end align-items-center gap-2 mt-3 mb-2">
    @if ($detail !== null)
        <select data-category-picker id="categoryReportPicker" class="form-select form-select-sm w-auto d-print-none" aria-label="Category">
            <x-category-options :categories="$categories" :selected="$detail['category']->id" :option-url="$categoryUrl" />
        </select>
    @endif
    @if ($ready)
        <button type="button" class="btn btn-sm btn-outline-secondary d-print-none"
                data-bs-toggle="modal" data-bs-target="#exportReportModal">Export</button>
    @endif
    @include('reports.partials.report-select', ['current' => \App\Enums\BudgetReport::Category])
</div>

@if ($detail === null)
    <div class="alert alert-info text-center mt-4">
        There are no categories yet. Set them up on the
        <a href="{{ route('budget.index', ['year' => $year]) }}" class="alert-link">Budget Planning page</a>.
    </div>
@else
    @php
        $category = $detail['category'];
        $flow = $detail['flow'];
        $budgeted = $detail['budget'] > 0;
        // Spending is costly when over; income and transfers to savings when
        // short — CashFlow::unfavorableWhenOver(), the worksheet's own rule.
        $overIsBad = $flow->unfavorableWhenOver();
        $tracked = $detail['trackedMonths'];
        // Green for the good direction, red for the costly one.
        $tone = fn (?float $diff, bool $unfavorable) => match (true) {
            $diff === null || abs($diff) < 0.005 => '',
            $unfavorable => 'text-danger',
            default => 'text-success',
        };
        $difference = $detail['difference'];
        $headline = match (true) {
            $difference === null => null,
            abs($difference) < 0.005 => 'On budget so far',
            ! $overIsBad => $difference < 0 ? 'Short of plan so far' : 'Ahead of plan so far',
            default => $difference > 0 ? 'Over budget so far' : 'Under budget so far',
        };
    @endphp

    <h2 class="h4 mb-0">{{ $category->name }} — {{ $year }}</h2>
    <p class="text-muted small">
        {{ $category->group_name }} · {{ $flow->label() }}.
        Each month against its share of the year's budget, then the line's own history, what it is made of
        and where the money went.
    </p>

    @if ($detail['state'] === 'untracked')
        <div class="alert alert-info text-center">
            Nothing is tracked for {{ $year }} yet. Enter a month on the
            <a href="{{ route('tracking.index', ['year' => $year]) }}" class="alert-link">Tracking worksheet</a>
            and this line can be read month by month.
        </div>
    @else
        <div class="row g-3 mb-4">
            <div class="col-md-4">
                <div class="card h-100">
                    <div class="card-body text-center">
                        @if ($budgeted)
                            <div class="text-secondary small">{{ $headline }}</div>
                            <div class="fs-3 fw-semibold {{ $tone($difference, $detail['unfavorable']) }}">
                                {{ abs($difference) < 0.005 ? '—' : \Illuminate\Support\Number::currency(abs($difference)) }}
                            </div>
                            <div class="small text-secondary">
                                <x-money :amount="$detail['actual']" /> against <x-money :amount="$detail['expected']" />
                                over {{ $tracked }} tracked {{ Str::plural('month', $tracked) }}
                            </div>
                        @else
                            <div class="text-secondary small">Tracked so far</div>
                            <div class="fs-3 fw-semibold"><x-money :amount="$detail['actual']" /></div>
                            <div class="small text-secondary">
                                Nothing is budgeted for this line in {{ $year }}. Review it on the
                                <a href="{{ route('budget.index', ['year' => $year]) }}">Budget Planning page</a>.
                            </div>
                        @endif
                    </div>
                </div>
            </div>
            <div class="col-md-4">
                <div class="card h-100">
                    <div class="card-body text-center">
                        <div class="text-secondary small">{{ $overIsBad ? 'Months over their share' : 'Months short of their share' }}</div>
                        @if ($budgeted)
                            <div class="fs-3 fw-semibold">{{ $detail['monthsOff'] }} <span class="fs-6 text-secondary fw-normal">of {{ $tracked }}</span></div>
                            <div class="small text-secondary">@if ($detail['share'] !== null)a month's share is <x-money :amount="$detail['share']" />@else its bills count in the months they are due @endif</div>
                        @else
                            <div class="fs-3 fw-semibold text-muted">&mdash;</div>
                            <div class="small text-secondary">no monthly amount budgeted</div>
                        @endif
                    </div>
                </div>
            </div>
            <div class="col-md-4">
                <div class="card h-100">
                    <div class="card-body text-center">
                        @if ($detail['inProgress'] && $detail['projected'] !== null)
                            <div class="text-secondary small">Projected year end</div>
                            <div class="fs-3 fw-semibold"><x-money :amount="$detail['projected']" /></div>
                            <div class="small text-secondary">
                                @if ($budgeted)budget <x-money :amount="$detail['budget']" />@endif
                                @if ($detail['budgetSpent'])
                                    · <span class="text-danger">the year's budget is spent</span>
                                @elseif ($detail['toLand'] !== null)
                                    · <x-money :amount="$detail['toLand']" /> a month lands on it
                                @endif
                            </div>
                        @else
                            <div class="text-secondary small">{{ $detail['inProgress'] ? 'Year to date' : 'The year' }}</div>
                            <div class="fs-3 fw-semibold"><x-money :amount="$detail['actual']" /></div>
                            <div class="small text-secondary">
                                @if ($budgeted)against a budget of <x-money :amount="$detail['budget']" />@else nothing budgeted @endif
                            </div>
                        @endif
                    </div>
                </div>
            </div>
        </div>

        {{-- One strip of twelve months: each cell is the month's actual, shaded by its
             share of the line's heaviest month (the Seasonality shading, one row), so the
             months that carried the line stand out. The arithmetic against the budget is
             in each cell's tip, shown on hover or focus — CSS only, so a tap on a phone
             opens it too. An underline marks a month the worksheet shades, at the same
             warn and alert thresholds. --}}
        @php
            $whole = fn (float $amount) => \Illuminate\Support\Number::currency(round($amount), precision: 0);
        @endphp
        <div class="card mb-4">
            <div class="card-header">Month by month</div>
            <div class="card-body">
                <p class="small text-secondary mb-2">
                    @if ($budgeted)
                        @if ($detail['share'] !== null)
                            A month's share of the <x-money :amount="$detail['budget']" /> budget is
                            <strong class="text-body"><x-money :amount="$detail['share']" /></strong>.
                        @else
                            Each month's share of the <x-money :amount="$detail['budget']" /> budget is what your
                            <a href="{{ route('bills.index') }}">bills</a> put in it, and the rest spread evenly.
                        @endif
                    @else
                        No monthly amount is budgeted for comparison.
                    @endif
                    Darker months carried more of the line; hover or tap a month for its difference and running total.
                </p>
                <ol class="category-months list-unstyled mb-0">
                    @foreach ($detail['months'] as $row)
                        <li @class([
                                'category-month',
                                'is-untracked' => ! $row->tracked,
                                'is-warn' => $row->level === 'warn',
                                'is-alert' => $row->level === 'alert',
                            ])
                            tabindex="0" aria-describedby="month-tip-{{ $row->month }}"
                            @if ($row->weight > 0) style="background-color: rgba(var(--bs-primary-rgb), {{ round(0.06 + 0.44 * $row->weight, 2) }})" @endif>
                            <span class="category-month-name">{{ $names[$row->month] }}</span>
                            <span class="category-month-amount">{{ $row->tracked ? $whole($row->actual) : '—' }}</span>
                            <span class="category-month-tip" role="tooltip" id="month-tip-{{ $row->month }}">
                                <strong>{{ $names[$row->month] }} {{ $year }}</strong>
                                @if (! $row->tracked)
                                    <span>Not tracked yet.</span>
                                @else
                                    <span><x-money :amount="$row->actual" />@unless ($row->entered) — nothing entered for this line @endunless</span>
                                    @if ($row->diff !== null)
                                        <span class="{{ $tone($row->diff, $row->unfavorable) }}">
                                            {{ abs($row->diff) < 0.005 ? 'On its share' : $signed($row->diff).' against its share' }}@if ($detail['share'] === null) of <x-money :amount="$row->budget" />@endif
                                        </span>
                                    @endif
                                    <span>To date <x-money :amount="$row->cum_actual" />@if ($row->cum_budget !== null) of <x-money :amount="$row->cum_budget" />@endif</span>
                                @endif
                            </span>
                        </li>
                    @endforeach
                </ol>
            </div>
            <div class="card-footer small text-secondary">
                @if ($detail['share'] !== null)
                    A bill paid a few times a year is over its share in the months it lands and under in the rest,
                    unless you add it to <a href="{{ route('bills.index') }}">Bills</a>.
                @endif
                A month tracked for other lines but not this one counts as nothing spent; a month nobody has
                tracked is a dash. Underlined months are the ones the
                <a href="{{ route('tracking.index', ['year' => $year]) }}">Tracking worksheet</a> shades.
            </div>
        </div>
    @endif

    <div class="row g-3 mb-4">
        <div class="col-lg-6">
            <div class="card h-100">
                <div class="card-header section-head">
                    <span>{{ $category->name }} by year</span>
                    <a href="{{ route('reports.budget', ['year' => $year, 'category' => $category->id]) }}#category-by-year"
                       class="small text-decoration-none d-print-none">Compare on the Summary &rarr;</a>
                </div>
                <div class="card-body">
                    <div id="categoryReportChart" class="report-chart report-year-bars viz-chart"></div>
                </div>
            </div>
        </div>
        <div class="col-lg-6">
            <div class="card h-100">
                <div class="card-header">What it is made of</div>
                <div class="card-body">
                    @if ($detail['items'] === [] && $detail['recurring'] === [])
                        <p class="text-secondary mb-0">
                            {{ $budgeted ? "Its {$year} budget lists no items" : "Nothing is budgeted for {$year}" }}{{ $detail['payees'] !== null ? ', and the ledger shows no charge repeating in it' : '' }}.
                        </p>
                    @else
                        @include('reports.partials.category-makeup', [
                            'items' => $detail['items'],
                            'recurring' => $detail['recurring'],
                            'categoryId' => $category->id,
                            'itemizeYear' => $year,
                            'itemizeLink' => false,
                        ])
                    @endif
                </div>
                <div class="card-footer small d-print-none">
                    <a href="{{ route('budget.index', ['year' => $year, 'itemize' => $category->id]) }}">Open this line's items in {{ $year }}</a>
                </div>
            </div>
        </div>
    </div>

    {{-- Omitted, not emptied, while Accounts is off: there is no ledger to read. --}}
    @if ($detail['payees'] !== null)
        <div class="card mb-4">
            <div class="card-header d-flex justify-content-between align-items-center gap-2">
                <span>Top payees in {{ $year }}</span>
                @if ($detail['payees']['rows'] !== [])
                    <span class="small text-secondary">ledger total <x-money :amount="$detail['payees']['total']" /></span>
                @endif
            </div>
            @if ($detail['payees']['rows'] === [])
                <div class="card-body">
                    <p class="text-secondary text-center my-3 mb-0">No ledger transaction in {{ $year }} carries this category.</p>
                </div>
            @else
                <ul class="list-group list-group-flush">
                    @foreach ($detail['payees']['rows'] as $payee)
                        <li class="list-group-item d-flex justify-content-between align-items-center gap-2">
                            <span>
                                {{-- The ledger filtered to this payee, this line and this year, when every
                                     row sits in one account and one search finds them all
                                     (CategoryPayeeSummary::ledgerSearch). --}}
                                @if ($payee->account_id !== null && $payee->ledger_search !== null)
                                    <a href="{{ route('ledger.index', ['account' => $payee->account_id, 'search' => $payee->ledger_search, 'category' => $category->id, 'from' => $year.'-01-01', 'to' => $year.'-12-31']) }}">{{ $payee->name }}</a>
                                @else
                                    {{ $payee->name }}
                                @endif
                                <span class="small text-secondary">
                                    {{ $payee->count }} {{ Str::plural('transaction', $payee->count) }}
                                    <span class="text-nowrap">· last {{ \Illuminate\Support\Carbon::parse($payee->last_on)->format('M j') }}</span>
                                </span>
                            </span>
                            <span class="text-nowrap">
                                <x-money :amount="$payee->total" />
                                <span class="small text-secondary d-none d-sm-inline">{{ $payee->share_pct }}%</span>
                            </span>
                        </li>
                    @endforeach
                </ul>
                <div class="card-footer small text-secondary">
                    @if ($detail['payees']['others'] > 0)
                        And {{ $detail['payees']['others'] }} more.
                    @endif
                    Counted from the ledger the way the worksheet's ledger figures are, with refunds netted
                    against the payee they came from.
                </div>
            @endif
        </div>
    @endif

    @if ($ready)
        @include('reports.partials.export-modal', [
            'exportTitle' => "Export {$category->name}, {$year}",
            'exportUrl' => route('reports.budget.export', ['year' => $year, 'report' => \App\Enums\BudgetReport::Category->value, 'category' => $category->id]),
            'pdfBlurb' => 'The page as you see it.',
            'csvBlurb' => 'Every month of the line, then its top payees.',
        ])
    @endif

    @push('scripts')
    <script type="module" @cspNonce>
    const picker = document.getElementById('categoryReportPicker');
    picker?.addEventListener('change', () => {
        const url = picker.selectedOptions[0]?.dataset.url;
        if (url) window.location.href = url;
    });
    // A page restored from the back/forward cache keeps the option chosen on
    // the way out; put it back on the line this page is about.
    window.addEventListener('pageshow', () => {
        if (picker) picker.value = @js((string) $category->id);
    });
    window.initCategoryReport(@js($detail['history']));
    </script>
    @endpush
@endif
@include('reports.partials.year-arrows', [
    'report' => \App\Enums\BudgetReport::Category,
    'suffix' => \App\Enums\BudgetReport::Category->pathSuffix().($detail !== null ? '/'.$detail['category']->id : ''),
])
@endsection
