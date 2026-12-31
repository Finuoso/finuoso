{{--
    The worksheet grid.

    Expects $year, $months (1..12, or a single month in single-month mode),
    $monthMode, $monthStatus, $showGroups, $categories (grouped by cash flow, then optionally by
    group name), $entries, $actuals, $variance, $budgetMonths, $categoryAvgPerMonth,
    $flowAvgPerMonth.

    Single-month mode is a render-time narrowing and nothing more: every query
    behind this page already loads the whole year, so the mode only decides how
    many month columns come out. It earns two extra columns while it has the room
    — the ledger's own figure, and how the month sits against its budget.

    The per-section running totals are accumulated as the rows are emitted and
    then reused by the Summary section at the foot, so the two can never disagree.

    Every aggregate row and cell below is recomputed in the browser after each
    autosave by resources/js/tracking-totals.js, which is why they carry
    data-flow, data-month and — on the Over/Under row, the vs-Budget cells and the
    Avg/mo cells — a target and its unfavorable direction: the server stays the
    single definition of both, and the JS reads them off the DOM rather than
    restating CashFlow::unfavorableWhenOver(). Avg/mo needs one thing more, since
    it is a year figure rather than a sum of what is on screen: data-off-months on
    each category row carries the months this render leaves out.
--}}
@php($flows = [\App\Enums\CashFlow::Income, \App\Enums\CashFlow::Expense, \App\Enums\CashFlow::Transfer])
@php($colCount = 3 + count($months) + ($monthMode ? 2 : 0))

{{-- Keyed by cash flow so the Summary rows read the very figures the section
     footers printed. Every flow is initialized, including one with no categories
     at all, so the summary is a complete statement rather than a partial one. --}}
@php($totals = array_fill_keys(array_map(fn ($f) => $f->value, $flows), array_fill_keys($months, 0.0)))
@php($tracked = array_fill_keys(array_map(fn ($f) => $f->value, $flows), array_fill_keys($months, false)))
{{-- $monthlyBudget is the Budget/mo column: a twelfth of the year, or in
     single-month mode that month's own budget. $budgetRate is always the
     twelfth, and $budgetByMonth is what each month is judged against, which a
     line's bills can make uneven (the budget-by-month rule). $trackedYear is
     $tracked over the whole year, whatever this render shows. --}}
@php($monthlyBudget = array_fill_keys(array_map(fn ($f) => $f->value, $flows), 0.0))
@php($budgetRate = $monthlyBudget)
@php($budgetByMonth = array_fill_keys(array_keys($monthlyBudget), array_fill(1, 12, 0.0)))
@php($trackedYear = array_fill_keys(array_keys($monthlyBudget), []))
@php($unevenFlows = [])
@php($avgOf = fn (array $budgets, array $in) => $in === [] ? null : array_sum(array_intersect_key($budgets, array_flip($in))) / count($in))

<div class="table-responsive text-nowrap zoomable-grid sticky-head">
    {{-- data-month-select opts the month headings into being clickable, and it is
         absent in single-month mode: with one month there is nothing to select
         between, so the strip acts on that month directly and the heading is
         inert rather than a control that means nothing. The whole of the mode's
         special-casing is this @unless — the module binds nothing and the CSS
         draws no pointer cursor, both scoped to the attribute.

         data-uncounted lists the months the reports leave out, and app.scss
         shades those columns from this one attribute, so a save repaints a
         column by rewriting it. Absent in single-month mode, whose one month
         says the same thing in words beside its name (the month-nav component). --}}
    <table class="table table-sm table-bordered table-hover tracking-table"
           @unless ($monthMode) data-month-select
           data-uncounted="{{ collect($monthStatus)->reject->counted->keys()->join(' ') }}" @endunless>
        <thead>
            <tr>
                <th scope="col" class="sticky-col">Category</th>
                <th scope="col" class="text-end table-secondary">Budget/mo</th>
                @foreach ($months as $month)
                    {{-- role/tabindex/aria-pressed only where the heading is a
                         control; data-month is what every selection sweep keys
                         off, on the headings and the month cells alike. The
                         status attributes are the month-status component's. --}}
                    @php($status = $monthStatus[$month])
                    <th scope="col" data-month="{{ $month }}"
                        @unless ($monthMode) role="button" tabindex="0" aria-pressed="false"
                        data-month-status @unless ($status->started) data-not-started @endunless
                        data-uncounted-title="{{ $status->uncountedTitle }}"
                        data-counted-title="{{ $status->countedTitle }}"
                        title="{{ $status->title() }}"
                        @class(['month-uncounted' => ! $status->counted]) @endunless>
                        {{ \App\Support\MonthParam::abbreviation($month) }}
                        @unless ($monthMode)<x-month-status :status="$status" />@endunless</th>
                @endforeach
                @if ($monthMode)
                    <th scope="col" class="text-end">Transactions</th>
                    <th scope="col" class="text-end">vs Budget</th>
                @endif
                {{-- This year's tracked entries ÷ months actually tracked so far —
                     the pace against the plan, tinted the same unfavorable/
                     favorable way as Over/Under Budget. Last column rather than
                     beside Budget/mo so it reads as a year-long verdict once the
                     months (and single-month mode's own two columns) are past.
                     Repainted live like every other aggregate cell; the one thing
                     that took, since it is a year figure rather than a sum of
                     what is on screen, is data-off-months below. --}}
                <th scope="col" class="text-end table-secondary">Avg/mo</th>
            </tr>
        </thead>
        <tbody>
        @foreach ($flows as $flow)
            @continue(! isset($categories[$flow->value]))
            <tr>
                <td colspan="{{ $colCount }}" class="align-bottom"><h3 class="section-heading">{{ $flow->sectionHeading() }}</h3></td>
            </tr>

            {{-- One level or two, decided by the preference. The rows are already
                 clustered by group either way (Category::ordered sorts by
                 group_name before sort_order) — only the heading is added. --}}
            @foreach (($showGroups ? $categories[$flow->value] : ['' => $categories[$flow->value]]) as $groupName => $group)
                @if ($showGroups)
                    <tr class="group-heading">
                        {{-- Sticky inline-block, the .section-heading trick: a cell
                             that already fills the table's width has nothing to
                             slide within, so the label pins instead of the cell. --}}
                        <td colspan="{{ $colCount }}"><span class="group-heading-label">{{ $groupName }}</span></td>
                    </tr>
                @endif

                @foreach ($group as $category)
                    @php($annualBudget = $budgetMonths->annual($category->id))
                    @php($uneven = $budgetMonths->isUneven($category->id))
                    @php($rowBudgets = $budgetMonths->total([$category->id]))
                    @php($categoryMonthlyBudget = $annualBudget === 0.0 ? null : ($monthMode ? $rowBudgets[$months[0]] : $annualBudget / 12))
                    @php($monthlyBudget[$flow->value] += $categoryMonthlyBudget ?? 0.0)
                    @php($budgetRate[$flow->value] += $annualBudget / 12)
                    @php($rowTracked = array_values(array_filter(range(1, 12), fn ($m) => isset($entries[$category->id.'_'.$m]))))
                    @php($trackedYear[$flow->value] = array_values(array_unique([...$trackedYear[$flow->value], ...$rowTracked])))
                    @foreach ($rowBudgets as $m => $amount)
                        @php($budgetByMonth[$flow->value][$m] += $amount)
                    @endforeach
                    @if ($uneven)
                        @php($unevenFlows[$flow->value] = true)
                    @endif
                    @php($categoryAvg = $categoryAvgPerMonth[$category->id] ?? null)
                    {{-- The months this render leaves out, so tracking-totals.js can
                         average a whole year from a grid showing one month of it. A
                         month with no entry is absent rather than zero, which is
                         exactly the "tracked means a row exists" denominator the
                         average divides by; Money::plain because it is a data
                         attribute. In full-year mode this is empty and the attribute
                         is not emitted at all. Nothing can stale it mid-session —
                         only a rendered month is editable. --}}
                    @php($offMonths = collect(range(1, 12))->diff($months)
                        ->mapWithKeys(fn ($m) => isset($entries[$category->id.'_'.$m])
                            ? [$m => \App\Support\Money::plain($entries[$category->id.'_'.$m]->amount)]
                            : [])
                        ->all())
                    <tr class="tracking-row" data-flow="{{ $flow->value }}"
                        @if ($uneven) data-budget-months="{{ json_encode($rowBudgets) }}" @endif
                        @if ($offMonths) data-off-months="{{ json_encode($offMonths) }}" @endif>
                        <td class="sticky-col">{{ $category->name }}</td>
                        <td class="text-end table-secondary"
                            @if ($categoryMonthlyBudget !== null) title="Annual: {{ number_format($annualBudget, 2) }}{{ $uneven ? '. Its bills count in the months they are due.' : '' }}" @endif>
                            @if ($categoryMonthlyBudget !== null)
                                <x-money :amount="$categoryMonthlyBudget" />
                            @else
                                &mdash;
                            @endif
                        </td>
                        @foreach ($months as $month)
                            @php($entry = $entries[$category->id.'_'.$month] ?? null)
                            @php($totals[$flow->value][$month] += $entry ? (float) $entry->amount : 0.0)
                            @php($tracked[$flow->value][$month] = $tracked[$flow->value][$month] || $entry !== null)
                            @php($actual = $actuals[$category->id.'_'.$month] ?? null)
                            @php($stored = $entry ? \App\Support\Money::plain($entry->amount) : null)
                            {{-- Rounded before its sign is read, the convention the Over/Under
                                 row below and the tracking-delta component both state. --}}
                            @php($isCredit = $entry !== null && round((float) $entry->amount, 2) < 0)
                            @php($isGhost = $entry === null && $actual !== null)
                            @php($isVariance = $entry !== null && $actual !== null && $stored !== $actual)
                            @php($budget = $variance[$category->id.'_'.$month] ?? null)
                            {{-- The title carries the budget hint, and only where there is no
                                 .cell-ledger-btn below: that button's popover heads its list of
                                 transactions with the same hint (refreshTitle keeps this in step). --}}
                            @php($title = $actual === null ? ($budget['hint'] ?? '') : '')
                            <td class="position-relative" data-month="{{ $month }}">
                                <input type="text" inputmode="decimal"
                                       @class(['form-control', 'currency-input', 'has-ghost' => $isGhost, 'variance' => $isVariance,
                                               'budget-warn' => ($budget['level'] ?? null) === 'warn',
                                               'budget-alert' => ($budget['level'] ?? null) === 'alert',
                                               'credit' => $isCredit])
                                       data-catid="{{ $category->id }}" data-month="{{ $month }}"
                                       @if ($actual !== null) data-actual="{{ $actual }}" @endif
                                       @if ($isGhost) placeholder="{{ $actual }}" @endif
                                       @if ($budget) data-budget-hint="{{ $budget['hint'] }}" @endif
                                       @if ($title !== '') title="{{ $title }}" @endif
                                       value="{{ $stored ?? '' }}"
                                       aria-label="{{ $category->name }} month {{ $month }}">
                                @if ($actual !== null)
                                    <button type="button" @class(['ghost-accept', 'd-none' => ! $isGhost])
                                            title="Accept {{ $actual }} from transactions"
                                            aria-label="Accept {{ $actual }} from transactions for {{ $category->name }} month {{ $month }}">✓</button>
                                    {{-- The transactions behind $actual, in a popover
                                         (resources/js/ledger-cell-popover.js). Only where there is
                                         a ledger figure, so never with accounts off: $actuals is
                                         empty then, and the route is behind accounts-enabled. --}}
                                    <button type="button" class="cell-ledger-btn"
                                            data-ledger-popover
                                            data-url="{{ route('tracking.cell.transactions', [$year, $category->id, $month]) }}"
                                            aria-expanded="false"
                                            aria-label="Show the transactions for {{ $category->name }} month {{ $month }}"><x-icon-list /></button>
                                @endif
                                {{-- A note can only be attached once the cell holds a tracked
                                     amount — clearing the amount deletes the row, note and all
                                     — so with no $entry there is nothing this button could do,
                                     and it is hidden outright rather than shown disabled: a
                                     control nobody can act on is not an affordance. Kept in
                                     step with $entry by updateNoteButton() in
                                     tracking/index.blade.php after every autosave. .has-note is
                                     what keeps it showing — teal, per the note-badge convention
                                     — once it actually holds a note, overriding the hover-only
                                     reveal every other cell-note-btn uses.

                                     data-note-popover unconditionally: with no note yet the
                                     module falls through to the page's click handler, so
                                     adding one is still a single click. --}}
                                <button type="button"
                                        @class(['cell-note-btn', 'd-none' => $entry === null, 'has-note' => $entry?->note !== null])
                                        data-note-popover
                                        data-note="{{ $entry?->note }}"
                                        data-catid="{{ $category->id }}" data-month="{{ $month }}"
                                        data-category-name="{{ $category->name }}"
                                        data-month-label="{{ \App\Support\MonthParam::label($month) }}"
                                        aria-expanded="false"
                                        aria-label="{{ ($entry?->note !== null) ? 'Show note' : 'Add note' }} for {{ $category->name }} month {{ $month }}"><x-icon-notepad /></button>
                            </td>
                        @endforeach

                        @if ($monthMode)
                            @php($only = $months[0])
                            @php($actual = $actuals[$category->id.'_'.$only] ?? null)
                            @php($entry = $entries[$category->id.'_'.$only] ?? null)
                            <td class="text-end text-body-secondary">
                                @if ($actual !== null)<x-money :amount="(float) $actual" />@else &mdash; @endif
                            </td>
                            <x-tracking-delta :flow="$flow"
                                              :actual="$entry ? (float) $entry->amount : null"
                                              :target="$categoryMonthlyBudget"
                                              :tracked="$entry !== null" />
                        @endif

                        <x-tracking-avg :flow="$flow" :avg="$categoryAvg"
                                        :target="$annualBudget === 0.0 ? null : ($uneven ? $avgOf($rowBudgets, $rowTracked) : $annualBudget / 12)" class="table-secondary" />
                    </tr>
                @endforeach
            @endforeach

            {{-- Handed to the browser only where the months differ; without it the
                 cells' own data-target is every month's. --}}
            @php($sectionMonths = isset($unevenFlows[$flow->value]) ? json_encode($budgetByMonth[$flow->value]) : null)
            @php($sectionTarget[$flow->value] = $budgetRate[$flow->value] === 0.0 ? null : $budgetByMonth[$flow->value][$months[0]])
            @php($sectionAvgTarget[$flow->value] = $budgetRate[$flow->value] === 0.0 ? null
                : ($sectionMonths === null ? $budgetRate[$flow->value] : $avgOf($budgetByMonth[$flow->value], $trackedYear[$flow->value])))
            <tr class="table-secondary fw-semibold section-total" data-flow="{{ $flow->value }}"
                @if ($sectionMonths) data-budget-months="{{ $sectionMonths }}" @endif>
                <td class="sticky-col">Total</td>
                <td class="text-end">
                    @if ($monthlyBudget[$flow->value] !== 0.0)
                        <x-money :amount="$monthlyBudget[$flow->value]" />
                    @else
                        &mdash;
                    @endif
                </td>
                @foreach ($months as $month)
                    <td data-month="{{ $month }}" class="text-end"><x-money :amount="$totals[$flow->value][$month]" /></td>
                @endforeach
                @if ($monthMode)
                    <td></td>
                    <x-tracking-delta :flow="$flow" :actual="$totals[$flow->value][$months[0]]"
                                      :target="$sectionTarget[$flow->value] ?? null"
                                      :tracked="$tracked[$flow->value][$months[0]]" />
                @endif
                <x-tracking-avg :flow="$flow" :avg="$flowAvgPerMonth[$flow->value] ?? null"
                                :target="$sectionAvgTarget[$flow->value] ?? null" />
            </tr>
            <tr class="fw-semibold over-under" data-flow="{{ $flow->value }}"
                data-monthly-budget="{{ $budgetRate[$flow->value] }}"
                @if ($sectionMonths) data-budget-months="{{ $sectionMonths }}" @endif
                data-unfavorable-when-over="{{ $flow->unfavorableWhenOver() ? '1' : '0' }}">
                <td class="sticky-col">Over/Under Budget</td>
                <td class="text-end">&mdash;</td>
                @foreach ($months as $month)
                    {{-- A month nobody in the section has tracked yet is "not tracked",
                         not "zero spent" — same convention BudgetVarianceService uses per
                         cell, so an un-filled-in rest of the year doesn't paint red. --}}
                    @php($noTarget = $budgetRate[$flow->value] === 0.0 || ! $tracked[$flow->value][$month])
                    {{-- Rounded before its sign is read: the target is a sum of
                         annual/12 divisions, so a section tracked exactly to its budget
                         lands a whisker off zero and would print a red "+$0.00". The JS
                         half rounds identically, or a reload would flip the tint. --}}
                    @php($diff = round($totals[$flow->value][$month] - $budgetByMonth[$flow->value][$month], 2))
                    @php($over = $noTarget ? null : ($flow->unfavorableWhenOver() ? $diff > 0 : $diff < 0))
                    {{-- class stays the LAST attribute: TrackingTest's muted-dash
                         assertion anchors on `class="…">`. --}}
                    <td data-month="{{ $month }}" class="text-end {{ $over === null ? 'text-muted' : ($over ? 'text-danger' : 'text-success') }}">
                        @if ($over === null)
                            &mdash;
                        @else
                            {{ $diff >= 0 ? '+' : '−' }}<x-money :amount="abs($diff)" />
                        @endif
                    </td>
                @endforeach
                @if ($monthMode)
                    <td></td>
                    <td></td>
                @endif
                <td class="text-end">&mdash;</td>
            </tr>
        @endforeach

        {{-- Summary. The three section totals restated side by side, and what is
             left over — the one figure the worksheet exists to produce and the
             only place on the page it appears.

             Transfers are subtracted, not added: CashFlow::unfavorableWhenOver()
             is true for Expense alone, i.e. moving *less* than planned into
             savings is the bad direction, so a transfer is cash leaving the
             month exactly as an expense is. Cash Remaining is therefore
             in − out − transfers. --}}
        @php($in = \App\Enums\CashFlow::Income->value)
        @php($out = \App\Enums\CashFlow::Expense->value)
        @php($moved = \App\Enums\CashFlow::Transfer->value)
        <tr>
            <td colspan="{{ $colCount }}" class="align-bottom"><h3 class="section-heading">Summary</h3></td>
        </tr>
        @foreach ($flows as $flow)
            <tr class="summary-row" data-flow="{{ $flow->value }}"
                @isset ($unevenFlows[$flow->value]) data-budget-months="{{ json_encode($budgetByMonth[$flow->value]) }}" @endisset>
                <td class="sticky-col">{{ $flow->totalLabel() }}</td>
                <td class="text-end table-secondary">
                    @if ($monthlyBudget[$flow->value] !== 0.0)
                        <x-money :amount="$monthlyBudget[$flow->value]" />
                    @else
                        &mdash;
                    @endif
                </td>
                @foreach ($months as $month)
                    <td data-month="{{ $month }}" class="text-end"><x-money :amount="$totals[$flow->value][$month]" /></td>
                @endforeach
                @if ($monthMode)
                    <td></td>
                    <x-tracking-delta :flow="$flow" :actual="$totals[$flow->value][$months[0]]"
                                      :target="$sectionTarget[$flow->value] ?? null"
                                      :tracked="$tracked[$flow->value][$months[0]]" />
                @endif
                <x-tracking-avg :flow="$flow" :avg="$flowAvgPerMonth[$flow->value] ?? null"
                                :target="$sectionAvgTarget[$flow->value] ?? null" class="table-secondary" />
            </tr>
        @endforeach
        @php($budgetRemaining = $monthlyBudget[$in] - $monthlyBudget[$out] - $monthlyBudget[$moved])
        {{-- Same figure at the average pace instead of the plan, and only when at
             least one flow has actually been tracked this year — with none, "0
             average income minus 0 average expense" is not a real answer. --}}
        @php($anyFlowAvg = ($flowAvgPerMonth[$in] ?? null) !== null || ($flowAvgPerMonth[$out] ?? null) !== null || ($flowAvgPerMonth[$moved] ?? null) !== null)
        @php($avgRemaining = $anyFlowAvg ? ($flowAvgPerMonth[$in] ?? 0.0) - ($flowAvgPerMonth[$out] ?? 0.0) - ($flowAvgPerMonth[$moved] ?? 0.0) : null)
        <tr class="fw-bold cash-remaining">
            <td class="sticky-col">Cash Remaining</td>
            <td class="text-end table-secondary">
                @if ($budgetRemaining !== 0.0)
                    <span class="{{ $budgetRemaining < 0 ? 'text-danger' : 'text-success' }}">
                        <x-money :amount="$budgetRemaining" />
                    </span>
                @else
                    &mdash;
                @endif
            </td>
            @foreach ($months as $month)
                @php($remaining = round($totals[$in][$month] - $totals[$out][$month] - $totals[$moved][$month], 2))
                {{-- Nothing tracked anywhere in the month reads as "not tracked
                     yet", not "you ended the month at zero" — the convention the
                     Over/Under rows and BudgetVarianceService already follow. --}}
                @php($anyTracked = $tracked[$in][$month] || $tracked[$out][$month] || $tracked[$moved][$month])
                <td data-month="{{ $month }}" class="text-end {{ ! $anyTracked ? 'text-muted' : ($remaining < 0 ? 'text-danger' : 'text-success') }}">
                    @if (! $anyTracked)
                        &mdash;
                    @else
                        <x-money :amount="$remaining" />
                    @endif
                </td>
            @endforeach
            @if ($monthMode)
                <td></td>
                <td></td>
            @endif
            {{-- The one avg cell that is not the component: no target to judge it
                 against, so it is tinted by its own sign, the month columns' own
                 rule. The tint sits on the td rather than an inner span so the
                 server-rendered cell and the one paintCashRemainingAvg() repaints
                 are the same element. --}}
            <td data-cash-remaining-avg
                class="text-end table-secondary {{ $avgRemaining === null ? '' : ($avgRemaining < 0 ? 'text-danger' : 'text-success') }}">
                @if ($avgRemaining !== null)
                    <x-money :amount="$avgRemaining" />
                @else
                    &mdash;
                @endif
            </td>
        </tr>
        </tbody>
    </table>
</div>
