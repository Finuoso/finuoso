@extends('layouts.app')

@section('title', 'Finuoso: Budget Report')

{{-- Charts share the width with a per-year table, which is the wide-grid rule's
     .container-cards case. The 19-column monthly matrix this page used to be
     (and the container-grid tier it needed) moved on when the worksheet became
     the home of monthly detail. --}}
{{-- print-landscape carries the named @page — see the block at the foot of
     app.scss. It rides on main-class because a bare @page would rotate every
     page in the app, and this is the one seam a page already has for saying
     something about its own box. --}}
@section('main-class', 'container-fluid container-cards print-landscape')

@section('content')
{{-- Sticky, like the planner's year header: the report is read from the
     selected year's vantage point, and losing track of which year that is
     while scrolling a long report is exactly the mistake the sticky band
     exists to prevent. --}}
<x-year-nav :year="$year" :prev-year="$prevYear" :next-year="$nextYear" :max-year="$maxYear"
            :years="$navigableYears" route="reports.budget" title="Budget report" class="sticky-year-nav">
    {{-- The way back to today. A plain small link rather than a button: a report
         read from another year's vantage point already says so in a dozen quiet
         column headings, and this rides in the sticky band on every page of the
         report, where a button's own padding is height spent on every scroll —
         doubly so since that band's height also sets where the sticky-head grid
         clone below it has to park (sticky-head.js's parkedTop()).

         A real link, not a script: an explicit {year} param is what writes
         YearParam::SESSION_KEY, so the planner and worksheet come back with you
         (the remembered-year rule). Outside the empty-state branch below, or a
         user who wandered into a year with no categories would have no way out
         of it. --}}
    @if ($year !== $calendarYear)
        <a href="{{ route('reports.budget', $calendarYear) }}" class="small text-decoration-none mt-1 d-inline-block d-print-none">
            Return to current year ({{ $calendarYear }})
        </a>
    @endif
</x-year-nav>

@if ($sections->isEmpty())
    <div class="alert alert-info text-center mt-4">
        {{-- Reached only with no categories: every category is a row of
             ytdComparison(), budgeted or not, so a year with categories and no
             budget draws the report's own "nothing tracked" states instead. The
             planner would only offer the setup again, so go straight there. --}}
        No budget data for {{ $year }}. A budget starts with categories:
        <a href="{{ route('budget.setup.start') }}" class="alert-link">set them up step by step</a>.
    </div>
@else
    {{-- Two controls, and they answer different questions. The View menu holds
         how this page draws itself — the planner's and worksheet's pattern, and
         the place every future toggle goes rather than another loose control on
         this row. The select beside it names *which report* you are reading and
         navigates to it (reports/partials/report-select); it keeps the top-right slot the
         Amounts select used to hold, which is why that one lost its label rather
         than moving. Each card that owns a unit now carries its own select in its
         own header — see the report's card-select rule. --}}
    <div class="d-flex flex-wrap justify-content-end align-items-center gap-2 mt-3 mb-2">
        <div class="dropdown" id="reportViewOptions">
            <button type="button" class="btn btn-sm btn-outline-secondary dropdown-toggle"
                    data-bs-toggle="dropdown" data-bs-auto-close="outside" aria-expanded="false">View</button>
            <ul class="dropdown-menu dropdown-menu-end p-2">
                {{-- A radio pair rather than a switch, the worksheet's reasoning:
                     both options are named views and a switch would have to be
                     labeled for one and mean the other when off. The key is a
                     string enum, so each radio's own value is what view-prefs.js
                     sends — no data-view-pref-value, which exists for the boolean
                     keys a radio cannot express. The reload is deliberate: these
                     figures are scaled server-side, so there is nothing for the
                     page to repaint. --}}
                <li><h6 class="dropdown-header px-2 py-1">Category amounts are:</h6></li>
                @foreach (\App\Enums\BudgetAmountDisplay::cases() as $option)
                    <li>
                        <div class="form-check mb-0 py-1 px-2 ps-5 text-nowrap">
                            <input class="form-check-input" type="radio" name="reportAmountDisplay"
                                   id="reportAmountDisplay_{{ $option->value }}" value="{{ $option->value }}"
                                   autocomplete="off" @checked($display === $option)
                                   data-view-pref="report.amount_display" data-view-pref-reload>
                            <label class="form-check-label" for="reportAmountDisplay_{{ $option->value }}">{{ $option->label() }}</label>
                        </div>
                    </li>
                @endforeach
            </ul>
        </div>
        {{-- Labeled Export, never "Export CSV": this one opens a format picker,
             and the tracking worksheet's button next to an Import already reads
             the same way. It sits between the View menu and the report selector
             so the row's two buttons are adjacent, and so the selector keeps the
             top-right slot it inherited from the old Amounts select — that slot
             is the one thing on this row with a fixed home. --}}
        <button type="button" class="btn btn-sm btn-outline-secondary d-print-none"
                data-bs-toggle="modal" data-bs-target="#exportReportModal">Export</button>
        @include('reports.partials.report-select', ['current' => \App\Enums\BudgetReport::Summary])
    </div>

    {{-- Every comparison on this page is made from the selected year's vantage
         point, so the labels below have to name it rather than say "current". A
         past year is complete, which is why its actuals column reads Actual and
         not YTD; a future one has none at all and takes the em dash. --}}
    @php
        $isCurrentYear = $year === $calendarYear;
        $actualLabel = $isCurrentYear ? 'YTD' : 'Actual';
        $hasActuals = $monthsElapsed > 0;

        // Per month, each year's actuals divide by its own tracked months, so a
        // year short of twelve says how many. Per year, nothing was divided.
        $isMonthly = $display === \App\Enums\BudgetAmountDisplay::Monthly;
        $shortYears = collect($isMonthly ? $monthCounts : [])->filter(fn ($months) => $months < 12)
            ->map(fn ($months, $tracked) => "{$months} in {$tracked}")->sortKeys();
        $coversNote = fn ($months) => $isMonthly && $months > 0 && $months < 12 ? "({$months} mo.)" : '';
    @endphp

    {{-- ============ Summary — the selected year ============ --}}
    <h2 class="h4">Summary — {{ $year }}</h2>
    <p class="text-muted small">
        {{-- Both branches count the months that hold an entry, never the months
             the calendar has passed. Each gauge's own caption says what it
             covers (the report's card-select rule). The month in progress is one
             of them once it has an entry, and it pulls an average down until it
             is over, so it is named. --}}
        @if ($isMonthly)
            Category amounts below are monthly averages over the months each year has tracked{{ $shortYears->isEmpty() ? '' : ': '.$shortYears->join(', ', ' and ') }}.
        @elseif ($isCurrentYear && $summary['monthsTracked'] > 0)
            Year-to-date figures cover {{ $summary['monthsTracked'] }} tracked {{ Str::plural('month', $summary['monthsTracked']) }}, and Net Cash Flow is measured against the plan for {{ $summary['monthsTracked'] === 1 ? 'that same month' : 'those same months' }}.
        @endif
        @if ($openMonth !== null && ($isMonthly || $isCurrentYear))
            {{ $openMonth }} is still in progress and counts as a full month.
        @endif
        Comparisons below read from {{ $year }}: earlier years, {{ $year }} against its budget, and
        {{ $year }} against {{ $year - 1 }}. Totals by Year and Savings Rate by Year cover every
        tracked year whichever year you are reading from.
    </p>

    {{-- Order is the pairing. The spend gauge and the monthly over/under are two
         readings of one budget, so they take the two col-md-6 slots and stay side
         by side on the 2-up tier as well as the 3-up one. Net cash flow answers a
         different question and takes the slot that goes full width at md — sitting
         it between the pair, as it used to, split them on every screen narrower
         than xl. --}}
    <div class="row g-3 mb-4 summary-cards">
        <div class="col-md-6 col-xl-4">
            <div class="card h-100">
                {{-- This card's select is its unit control, overriding the View menu's
                     amount unit for these figures alone: both variants ride in the
                     payload, so it repaints without the reload that menu needs. --}}
                <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
                    <span>{{ \App\Enums\CashFlow::Expense->sectionHeading() }} vs. Budget</span>
                    @if ($summary['spendGauge'])
                        <select id="spendGaugeView" class="form-select form-select-sm w-auto"
                                aria-label="Spending gauge view" data-view-pref="report.gauge_view">
                            @foreach (\App\Enums\ReportGaugeView::cases() as $option)
                                <option value="{{ $option->value }}" @selected($gaugeView === $option)>{{ $option->label() }}</option>
                            @endforeach
                        </select>
                    @endif
                </div>
                <div class="card-body">
                    @if ($summary['spendGauge'])
                        <div id="spendGauge" class="report-chart report-gauge viz-chart"></div>
                    @else
                        <p class="text-secondary text-center my-4">Nothing tracked against a budget for {{ $year }} yet.</p>
                    @endif
                </div>
            </div>
        </div>
        <div class="col-md-6 col-xl-4">
            <div class="card h-100">
                <div class="card-header">Monthly Over / Under</div>
                {{-- Always per-month regardless of the Amounts unit — a monthly
                     delta ×12 would be a claim about a year no month made. --}}
                <div class="card-body">
                    @if ($summary['monthly'])
                        <p class="text-muted small mb-2 d-print-none">Choose a month to open it in Month in Review.</p>
                        <div id="monthlyDeltaChart" class="report-chart report-columns viz-chart"
                             data-month-url="{{ route('reports.budget.month', $year) }}"></div>
                    @else
                        <p class="text-secondary text-center my-4">Needs a {{ $year }} budget and some tracked months.</p>
                    @endif
                </div>
            </div>
        </div>
        <div class="col-xl-4">
            <div class="card h-100">
                {{-- The same card-local control as the spend gauge, and for the same
                     reason, but a smaller claim: these two views are one reading in
                     two units (see App\Enums\ReportCashGaugeView), so the needle and
                     the caption wording are untouched by the choice. --}}
                <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
                    {{-- The Year-End Forecast's figure is after transfers, so each
                         has to say which it is or the two look like a mistake. --}}
                    <span>Net Cash Flow <span class="text-muted small fw-normal">before transfers</span></span>
                    @if ($summary['cashGauge'])
                        <select id="cashGaugeView" class="form-select form-select-sm w-auto"
                                aria-label="Cash flow gauge view" data-view-pref="report.cash_gauge_view">
                            @foreach (\App\Enums\ReportCashGaugeView::cases() as $option)
                                <option value="{{ $option->value }}" @selected($cashGaugeView === $option)>{{ $option->label() }}</option>
                            @endforeach
                        </select>
                    @endif
                </div>
                <div class="card-body">
                    @if ($summary['cashGauge'])
                        <div id="cashGauge" class="report-chart report-gauge viz-chart"></div>
                    @else
                        <p class="text-secondary text-center my-4">Nothing tracked for {{ $year }} yet.</p>
                    @endif
                </div>
            </div>
        </div>
    </div>

    {{-- ============ Everything below is calendar-anchored, all years ============ --}}
    <div class="card mb-4">
        <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
            <span>Totals by Year</span>
            <select id="stackedSection" class="form-select form-select-sm w-auto" aria-label="Cash-flow section">
                @foreach (\App\Enums\CashFlow::cases() as $flow)
                    <option value="{{ $flow->value }}" @selected($flow === \App\Enums\CashFlow::Expense)>{{ $flow->sectionHeading() }}</option>
                @endforeach
            </select>
        </div>
        <div class="card-body">
            @if (empty($stacked['years']))
                <p class="text-secondary text-center my-4 mb-0">Nothing tracked yet — totals appear once a year has tracking data.</p>
            @else
                <p class="text-muted small mb-2 d-print-none">Click a group in the legend to hide or show it; use the arrow to break it into categories.</p>
                <div id="stackedLegend" class="mb-2"></div>
                <div id="stackedChart" class="report-chart report-stacked viz-chart"></div>
            @endif
        </div>
    </div>

    {{-- ============ The per-year table ============ --}}
    {{-- Collapsed by default: the stacked chart above already answers "how did my
         years compare", and this is the hundred-row detail behind it — a row per
         category plus a subtotal per group. Opening it is a choice, the pattern the
         debt advisor's month-by-month payment tables use.

         The trigger sits *outside* the Totals by Year card on purpose. Inside that
         card's empty-state branch it would vanish for a user with no tracked years,
         and the table below — which renders whenever there are budget sections at
         all — could then never be opened. --}}
    <div class="text-center mb-3">
        <button class="btn btn-sm btn-outline-secondary collapse-toggle collapsed" type="button"
                data-bs-toggle="collapse" data-bs-target="#yearDetail"
                aria-expanded="false" aria-controls="yearDetail">
            <span class="when-collapsed">Show year-by-year detail</span>
            <span class="when-expanded">Hide year-by-year detail</span>
        </button>
    </div>

    <div class="collapse" id="yearDetail">
    @php($colCount = 1 + count($pastYears) + 2 + ($nextBudgetYear !== null ? 1 : 0))
    <div class="grid-stack">
    <div class="grid-toolbar">
        <x-grid-zoom class="ms-auto" />
    </div>

    <div class="table-responsive text-nowrap zoomable-grid sticky-head">
        <table class="table table-sm table-bordered table-hover align-middle report-table">
            <thead>
                <tr>
                    <th scope="col" class="sticky-col">Category</th>
                    @foreach ($pastYears as $py)
                        {{-- A past column can be the calendar year itself, but only from a
                             future vantage — and that one is still in progress. --}}
                        <th scope="col" class="text-end">{{ $py }}{{ $py === $calendarYear ? ' YTD' : '' }} <span class="small fw-normal">{{ $coversNote($monthCounts[$py]) }}</span></th>
                    @endforeach
                    <th scope="col" class="text-end table-secondary">{{ $year }} Budget</th>
                    <th scope="col" class="text-end table-secondary">{{ $year }} {{ $actualLabel }} <span class="small fw-normal">{{ $coversNote($monthsTracked) }}</span></th>
                    @if ($nextBudgetYear !== null)
                        <th scope="col" class="text-end table-secondary">{{ $nextBudgetYear }} Budget</th>
                    @endif
                </tr>
            </thead>
            <tbody>
            @foreach ([\App\Enums\CashFlow::Income, \App\Enums\CashFlow::Expense, \App\Enums\CashFlow::Transfer] as $flow)
                @continue(! isset($sections[$flow->value]))
                <tr>
                    <td colspan="{{ $colCount }}" class="text-center"><h4 class="my-1 section-heading">{{ $flow->sectionHeading() }}</h4></td>
                </tr>
                @foreach ($sections[$flow->value] as $groupName => $group)
                    @foreach ($group as $row)
                        <tr>
                            <td class="sticky-col">{{ $row->name }}</td>
                            @foreach ($pastYears as $py)
                                <td class="text-end">
                                    @isset($row->actuals[$py])
                                        <x-money :amount="$row->actuals[$py]" />
                                    @else
                                        <span class="text-muted">&mdash;</span>
                                    @endisset
                                </td>
                            @endforeach
                            <td class="text-end"><x-money :amount="$row->current_budget" /></td>
                            <td class="text-end">
                                @if ($hasActuals)
                                    <x-money :amount="$row->current_actual" />
                                @else
                                    <span class="text-muted">&mdash;</span>
                                @endif
                            </td>
                            @if ($nextBudgetYear !== null)
                                <td class="text-end">
                                    @if ($row->next_budget === null)
                                        <span class="text-muted">&mdash;</span>
                                    @else
                                        <x-money :amount="$row->next_budget" />
                                    @endif
                                </td>
                            @endif
                        </tr>
                    @endforeach
                    <tr class="table-secondary fw-bold">
                        <td class="sticky-col">{{ $groupName }} subtotal</td>
                        @foreach ($pastYears as $py)
                            <td class="text-end"><x-money :amount="$group->sum(fn ($r) => $r->actuals[$py] ?? 0)" /></td>
                        @endforeach
                        <td class="text-end"><x-money :amount="$group->sum('current_budget')" /></td>
                        <td class="text-end">
                            @if ($hasActuals)
                                <x-money :amount="$group->sum('current_actual')" />
                            @else
                                <span class="text-muted">&mdash;</span>
                            @endif
                        </td>
                        @if ($nextBudgetYear !== null)
                            <td class="text-end"><x-money :amount="$group->sum(fn ($r) => $r->next_budget ?? 0)" /></td>
                        @endif
                    </tr>
                @endforeach
            @endforeach
            </tbody>
            <tfoot>
                <tr class="table-primary fw-bold">
                    <td class="sticky-col">Net</td>
                    @foreach ($pastYears as $py)
                        <td class="text-end"><x-money :amount="$net['byYear'][$py] ?? 0" /></td>
                    @endforeach
                    <td class="text-end"><x-money :amount="$net['currentBudget']" /></td>
                    <td class="text-end">
                        @if ($hasActuals)
                            <x-money :amount="$net['currentActual']" />
                        @else
                            <span class="text-muted">&mdash;</span>
                        @endif
                    </td>
                    @if ($nextBudgetYear !== null)
                        <td class="text-end"><x-money :amount="$net['nextBudget'] ?? 0" /></td>
                    @endif
                </tr>
            </tfoot>
        </table>
    </div>
    </div>
    <p class="text-muted small mt-1">Net is income &minus; expenses; transfers are excluded.</p>
    </div>{{-- /#yearDetail --}}

    {{-- ============ Per-category history ============ --}}
    {{-- 1 + n cards, each holding 1 + n categories. The server draws the first
         card on the busiest expense category; budget-report.js restores the
         reader's own set over it and clones the templates below for more. --}}
    {{-- category-by-year is the Category Detail report's "Compare on the Summary"
         target; budget-report.js scrolls it under the sticky band once drawn. --}}
    <div id="category-by-year" class="section-head mt-4 mb-2 scroll-anchor">
        <h2 class="h5 mb-0">Category by Year</h2>
        <button type="button" id="addCategoryChart" class="btn btn-sm btn-outline-primary category-chart-control">Add chart</button>
    </div>
    <div id="categoryCharts" class="row row-cols-1 g-3 mb-4"
         data-detail-url="{{ route('reports.budget.category', $year) }}">
        @include('reports.partials.category-chart-card', ['selected' => $defaultChartCategory])
    </div>
    <template id="categoryChartTemplate">
        @include('reports.partials.category-chart-card', ['selected' => null])
    </template>
    <template id="categoryPickerTemplate">
        @include('reports.partials.category-chart-picker', ['selected' => null])
    </template>

    {{-- ============ Extras ============ --}}
    <div class="row g-3 mb-4">
        <div class="col-lg-6">
            <div class="card h-100">
                {{-- Names both years rather than saying "last year": from a past
                     vantage the pair being compared is not the obvious one. --}}
                <div class="card-header">Biggest Movers — {{ $year }} vs. {{ $year - 1 }}
                    @if ($topMovers->isNotEmpty())
                        <span class="text-muted small fw-normal">{{ $moverMonths }} {{ Str::plural('month', $moverMonths) }} tracked in both</span>
                    @endif
                </div>
                @if ($topMovers->isEmpty())
                    <div class="card-body">
                        <p class="text-secondary text-center my-4 mb-0">Appears once two consecutive years have the same months tracked.</p>
                    </div>
                @else
                    <ul class="list-group list-group-flush">
                        @foreach ($topMovers as $mover)
                            <li class="list-group-item d-flex justify-content-between align-items-center">
                                <span>
                                    {{ $mover->name }}
                                    <span class="text-secondary small">(<x-money :amount="$mover->prior" /> &rarr; <x-money :amount="$mover->current" />)</span>
                                </span>
                                {{-- Expenses: up is the bad direction, same predicate as every variance tint. --}}
                                <span class="fw-semibold {{ $mover->change > 0 ? 'text-danger' : 'text-success' }}">
                                    {{ $mover->change >= 0 ? '+' : '−' }}<x-money :amount="abs($mover->change)" />
                                </span>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </div>
        </div>
        <div class="col-lg-6">
            <div class="card h-100">
                {{-- Both rates ride in the payload, so the select repaints this
                     card alone. It is drawn only once a tracked year holds a line
                     marked as paycheck tax: without one the two are the same. --}}
                <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
                    <span>Savings Rate by Year</span>
                    @if ($savingsRate['afterTax'] !== null)
                        <select id="savingsRateBasis" class="form-select form-select-sm w-auto"
                                aria-label="Savings rate as a share of" data-view-pref="report.savings_rate_basis">
                            @foreach (\App\Enums\SavingsRateBasis::cases() as $option)
                                <option value="{{ $option->value }}" @selected($savingsRateBasis === $option)>{{ $option->label() }}</option>
                            @endforeach
                        </select>
                    @endif
                </div>
                <div class="card-body">
                    @if (empty($savingsRate['years']))
                        <p class="text-secondary text-center my-4 mb-0">Appears once a year has tracked income.</p>
                    @else
                        <p class="text-muted small mb-2">How much of each year's income stayed — income minus expenses, as a share of <span id="savingsRateOf">{{ $savingsRate['afterTax'] !== null && $savingsRateBasis === \App\Enums\SavingsRateBasis::AfterTax ? 'income after tax' : 'income' }}</span>.</p>
                        <div id="savingsRateChart" class="report-chart report-columns viz-chart"></div>
                    @endif
                </div>
            </div>
        </div>
    </div>

    @include('reports.partials.export-modal', [
        'exportTitle' => "Export {$year} Report",
        'exportUrl' => route('reports.budget.export', $year),
        'pdfBlurb' => 'The whole page, charts included.',
        'csvBlurb' => 'Every figure on the page as a spreadsheet, with amounts '.Str::lower($display->label()).'. Charts are not included.',
    ])
@endif
@endsection

@push('scripts')
<script type="module" @cspNonce>
const maxYear = {{ $maxYear }};
document.getElementById('prevYear')?.addEventListener('click', () => navigate(+document.getElementById('prevYear').dataset.year));
document.getElementById('nextYear')?.addEventListener('click', () => navigate(+document.getElementById('nextYear').dataset.year));
function navigate(target) {
    if (target > maxYear) return;
    window.location.href = `/reports/budget/${target}`;
}

window.initBudgetReport(@js($chartPayload));

</script>
@endpush
