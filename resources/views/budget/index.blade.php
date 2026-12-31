@extends('layouts.app')

@section('title', 'Finuoso: Budget Planner')

@section('content')
{{-- Sticky: a category list runs well past a screenful, and filling in amounts with the
     year off the top of the page is how you budget the wrong one. --}}
@php($remaining = \App\Support\BudgetRemaining::of($totals['cashFlows'] ?? []))
@php($arrival = session(\App\Http\Controllers\StarterSetupController::ARRIVAL))
@php($anyBudget = \App\Support\BudgetRemaining::budgeted($totals['cashFlows'] ?? []))
<x-year-nav :year="$year" :prev-year="$prevYear" :next-year="$nextYear" :max-year="$maxYear"
            :years="$navigableYears" route="budget.index" class="sticky-year-nav">
    {{-- The headline figure, kept on screen while the category list scrolls: the
         Summary at the foot of the table says the same thing, but you are not
         looking at it while you type. Hidden with Amounts / View / Reset Budget
         in Edit Categories mode — it describes the year that mode has navigated
         away from. Outside #yearNavTitle, so setEditMode's innerHTML restore of
         the year picker never touches it. --}}
    @unless ($categories->isEmpty())
        <div class="small" id="budgetRemainingChip"
             data-warn-within="{{ \App\Support\BudgetRemaining::warnWithin() }}">
            Budget Remaining
            <span class="fw-bold {{ \App\Support\BudgetRemaining::tint($remaining, $anyBudget) }}"
                  id="budgetRemainingChipValue">
                @if ($anyBudget)
                    <x-money :amount="$amountDisplay->fromStored($remaining)" />
                @else
                    &mdash;
                @endif
            </span>
        </div>
    @endunless
</x-year-nav>

{{-- The table always renders, even with nothing in it: Edit Categories mode is
     how a user builds their first category, and every insertion path in the
     script below anchors on this markup (a section's .cash-flow-total row in
     particular). It is only hidden from view while empty — see setEditMode. --}}
@if ($categories->isEmpty())
    <div class="alert alert-info text-center mt-4" id="noCategoriesNotice">
        No categories exist yet — a budget starts with them.
        <button type="button" class="btn btn-sm btn-primary ms-2"
                data-bs-toggle="modal" data-bs-target="#categorySetupModal">Set up categories</button>
    </div>
@endif

{{-- The setup's arrival (the first-run setup rule): what was made, in B1's
     words, and the next move. A dismissible banner rather than the toast, so it
     waits while the reader looks over the categories; a flash, so it is gone
     once they leave. Its next move is last year's spending, the history the
     next-year wizard plans from (the placeholder rule): Add Past Years when that
     year is over, or its worksheet when it is this year (a December setup). --}}
@if ($arrival !== null)
    @php($arrivalToday = App\Support\UserClock::today())
    @php($basisYear = App\BudgetPlanning\StarterSetup::planYearOn($arrivalToday) - 1)
    <div class="alert alert-success alert-dismissible fade show mt-4 mb-0" role="status" id="setupArrival">
        <p class="mb-2">{{ $arrival }}</p>
        <div class="d-flex flex-wrap gap-2">
            <a href="{{ $basisYear < $arrivalToday->year ? route('backfill.index') : route('tracking.index', ['year' => $basisYear]) }}"
               class="btn btn-sm btn-success">Bring in your {{ $basisYear }} spending</a>
            @if (\App\Support\CurrentUser::canConnectBank())
                <a href="{{ route('accounts.index') }}" class="btn btn-sm btn-outline-success">Connect a bank</a>
            @endif
        </div>
        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
    </div>
@endif

<div class="d-flex flex-wrap justify-content-end align-items-center gap-2 mt-4 mb-2">
    {{-- Display-only: budgets.amount always stores a full year's figure, and this
         choice never touches it — see App\Enums\BudgetAmountDisplay. Kept out of
         x-year-nav since that component is shared with the Tracking worksheet
         and Budget Report, and Edit Categories mode replaces the year-nav header
         wholesale via innerHTML (see budget/index.blade.php's setEditMode).

         Label and select are wrapped so setEditMode can hide the pair with one
         toggle: like Reset Budget, this control acts on the year being displayed,
         which Edit Categories mode has just navigated away from. --}}
    <span class="d-flex align-items-center gap-2" id="amountDisplayControl">
        <label for="budgetAmountDisplay" class="form-label mb-0 small text-secondary">Amounts</label>
        {{-- Saved by view-prefs.js off data-view-pref; the repaint below is this
             page's own job, since no class can express "reconvert every figure". --}}
        <select id="budgetAmountDisplay" class="form-select form-select-sm w-auto"
                data-view-pref="budget.amount_display">
            @foreach (\App\Enums\BudgetAmountDisplay::cases() as $option)
                <option value="{{ $option->value }}" @selected($amountDisplay === $option)>{{ $option->label() }}</option>
            @endforeach
        </select>
    </span>
    {{-- One dropdown rather than three buttons: the bar already carries Amounts,
         Reset Budget and Edit Categories, and every future toggle is another
         switch in here instead of another control competing for the row. Each
         posts through view-prefs.js and toggles its class on #categoryTable. --}}
    @unless ($categories->isEmpty())
        <div class="dropdown" id="viewOptions">
            <button type="button" class="btn btn-sm btn-outline-secondary dropdown-toggle"
                    data-bs-toggle="dropdown" data-bs-auto-close="outside" aria-expanded="false">View</button>
            <ul class="dropdown-menu dropdown-menu-end p-2">
                {{-- The third element marks a toggle that only takes visible effect at
                     lg and up — .detail-col's own breakpoint in app.scss. Below it the
                     switch would save a preference that does nothing on screen, so it's
                     grayed out and says why rather than silently lying about being in
                     effect (see the narrow-gate script below). The fourth, where given,
                     names what the toggle's column actually shows — the table itself
                     carries no header row, so this is the one place that gets said. It
                     shares the narrow note's slot and gives way to it: there's no room
                     to say both "what" and "why not" at once, and "why not" is the more
                     urgent of the two. --}}
                @foreach ([
                    'budget.show_groups' => ['Group headings', 'show-groups', false, null],
                    'budget.show_prev_year' => ['Previous year (' . ($year - 1) . ')', 'show-prev-year', true, 'Budget → Actual'],
                    'budget.show_notes' => ['Display notes', 'show-notes', true, null],
                ] as $key => [$label, $class, $narrowGated, $hint])
                    <li>
                        <div class="form-check form-switch mb-0 py-1 px-2 ps-5 text-nowrap">
                            <input class="form-check-input" type="checkbox" role="switch"
                                   id="viewPref_{{ $class }}"
                                   data-view-pref="{{ $key }}"
                                   data-view-pref-target="#categoryTable"
                                   data-view-pref-class="{{ $class }}"
                                   @if ($narrowGated) data-narrow-gated @endif
                                   @checked($viewPrefs[$key])>
                            <label class="form-check-label" for="viewPref_{{ $class }}">{{ $label }}</label>
                            @if ($narrowGated)
                                @if ($hint)
                                    <div class="form-text mt-0" data-narrow-hint>{{ $hint }}</div>
                                @endif
                                <div class="form-text mt-0 d-none" data-narrow-note>View is too narrow</div>
                            @endif
                        </div>
                    </li>
                @endforeach
            </ul>
        </div>
        <button type="button" id="resetBudgetBtn" class="btn btn-sm btn-outline-secondary">Reset Budget&hellip;</button>
    @endunless
    <button type="button" id="editCategoriesBtn" class="btn btn-sm btn-outline-secondary">Edit Categories</button>
</div>
{{-- Empty groups live only in the browser (persistOrder skips them), so warn
     while one is on screen. Shown only in Edit Categories mode; the contents
     are built from DOM nodes because they embed user-supplied group names. --}}
<div class="alert alert-warning py-2 d-none" id="emptyGroupNotice" role="status" aria-live="polite"></div>
{{-- The three view preferences ride on the table's class list, server-rendered so
     nothing flashes, and every rule keys off the class being *present* when the
     value is true — hence `:not(.show-groups)` in app.scss rather than a second
     inverted class name. view-prefs.js toggles them; see the view-preference rule. --}}
<table @class([
        'table', 'table-hover',
        'd-none' => $categories->isEmpty(),
        'show-groups' => $viewPrefs['budget.show_groups'],
        'show-prev-year' => $viewPrefs['budget.show_prev_year'],
        'show-notes' => $viewPrefs['budget.show_notes'],
    ]) id="categoryTable">
    @foreach ([\App\Enums\CashFlow::Income, \App\Enums\CashFlow::Expense, \App\Enums\CashFlow::Transfer] as $flow)
        <tbody data-cash-flow="{{ $flow->value }}">
            {{-- The heading is the expand/collapse-all control for its own section
                 (see the click handler). role/tabindex sit on the inner span, not
                 the row, so the + Group button stays independently focusable. --}}
            <tr class="cash-flow-heading">
                <td colspan="3" class="text-center align-bottom position-relative">
                    <h3><span class="section-toggle" role="button" tabindex="0"
                              title="Expand or collapse every group in {{ $flow->sectionHeading() }}"
                              aria-label="Expand or collapse every group in {{ $flow->sectionHeading() }}"
                        >{{ $flow->sectionHeading() }}</span></h3>
                    @if ($flow === \App\Enums\CashFlow::Income)
                        <p class="small text-body-secondary mb-2">@include('budget.partials._income-hint', [
                            'period' => $amountDisplay === \App\Enums\BudgetAmountDisplay::Monthly ? 'month' : 'year',
                        ])</p>
                    @endif
                    <button type="button" class="btn btn-sm btn-outline-primary new-group-btn position-absolute top-0 end-0 mt-1 me-1"
                            title="New group in {{ $flow->sectionHeading() }}">+ Group</button>
                </td>
            </tr>

            {{-- get(), not [] — a cash flow with no categories has no key at all. --}}
            @foreach ($categories->get($flow->value, []) as $groupName => $group)
                @include('categories.partials._group-header', [
                    'groupName' => $groupName,
                    'groupTotal' => $totals['groups'][$flow->value][$groupName] ?? 0,
                ])
                @foreach ($group as $category)
                    @include('categories.partials._category-row', [
                        'category' => $category,
                        'budget' => $budgets[$category->id] ?? null,
                        'prevAmount' => $prevAmounts[$category->id] ?? null,
                        'prevActual' => $prevActuals[$category->id] ?? null,
                        'prevLevel' => $prevLevels[$category->id] ?? null,
                        'expanded' => $arrival !== null,
                    ])
                @endforeach
            @endforeach

            <tr class="table-primary cash-flow-total">
                <th scope="row">{{ $flow->totalLabel() }}</th>
                <th class="detail-col"></th>
                <th class="text-end" id="cashFlowTotal_{{ $flow->value }}">
                    <x-money :amount="$amountDisplay->fromStored((float) ($totals['cashFlows'][$flow->value] ?? 0))" />
                </th>
            </tr>
        </tbody>
    @endforeach

    {{-- Summary. The three section totals restated together and what is left
         over — the one figure the planner exists to produce, and until now the
         only thing on the page that was nowhere on it.

         Transfers are subtracted, not added: CashFlow::unfavorableWhenOver() is
         true for Expense alone, i.e. moving *less* than planned into savings is
         the bad direction, so a transfer is cash leaving the budget exactly as
         an expense is. The same arithmetic the worksheet's Cash Remaining row
         does, and App\Support\BudgetRemaining is where both read it.

         Deliberately carries no data-cash-flow. Every insertion path in the
         script below anchors on tbody[data-cash-flow] or on a section's
         .cash-flow-total row, and this tbody has to stay invisible to all of
         them. Riding inside #categoryTable is what gets it the empty state's
         d-none for free.

         Both figures are recomputed in the browser after every autosave — see
         recomputeBudgetRemaining() below, which reads the threshold off
         data-warn-within rather than restating it. --}}
    <tbody id="budgetSummary">
        <tr class="cash-flow-heading">
            <td colspan="3" class="text-center align-bottom"><h3>Summary</h3></td>
        </tr>
        @foreach ([\App\Enums\CashFlow::Income, \App\Enums\CashFlow::Expense, \App\Enums\CashFlow::Transfer] as $flow)
            <tr class="summary-row" data-flow="{{ $flow->value }}">
                <td>{{ $flow->totalLabel() }}</td>
                <td class="detail-col"></td>
                <td class="text-end">
                    <x-money :amount="$amountDisplay->fromStored((float) ($totals['cashFlows'][$flow->value] ?? 0))" />
                </td>
            </tr>
            {{-- Income less the lines marked as taken out of a paycheck. Its
                 deductions are still in the two totals below, so it is a reading
                 of the row above and no part of the sum: hence the indent and the
                 muted text. Hidden until a marked line holds a figure. --}}
            @if ($flow === \App\Enums\CashFlow::Income)
                <tr id="takeHomeRow" @class(['text-body-secondary small', 'd-none' => $takeHomePay === null])>
                    <td class="ps-4">Take-home pay</td>
                    <td class="detail-col"></td>
                    <td class="text-end" id="takeHomeTotal">
                        <x-money :amount="$amountDisplay->fromStored($takeHomePay ?? 0.0)" />
                    </td>
                </tr>
            @endif
        @endforeach
        <tr class="table-primary fw-bold budget-remaining"
            data-warn-within="{{ \App\Support\BudgetRemaining::warnWithin() }}">
            <th scope="row">Budget Remaining</th>
            <th class="detail-col"></th>
            <th id="budgetRemainingTotal"
                class="text-end {{ \App\Support\BudgetRemaining::tint($remaining, $anyBudget) }}">
                @if ($anyBudget)
                    <x-money :amount="$amountDisplay->fromStored($remaining)" />
                @else
                    &mdash;
                @endif
            </th>
        </tr>
    </tbody>
</table>

{{-- Itemize popup. No Save button anywhere: every field autosaves, including the
     blank draft row at the bottom, which becomes a real item as soon as it has a
     name. "Remove itemization" is the only way back to a directly-typed amount,
     so it sits apart from Done as a quiet link rather than a button. --}}
<div class="modal fade" id="itemizeModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="itemizeTitle">Itemize</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <p class="text-muted small">Break this amount into line items. While any item exists the
                    category's amount is calculated from them and locked on the planner.</p>
                <div class="d-flex justify-content-between border-bottom fw-bold pb-1 mb-2">
                    <span>Total from items</span>
                    <span id="itemizeTotal">$0.00</span>
                </div>
                <div id="itemList"></div>
                <button type="button" class="btn btn-sm btn-outline-primary mt-2" id="addItemBtn">+ Add item</button>
                {{-- An offer behind a button, never a pre-fill: this line's bills, then
                     the ledger's repeating charges, each as a ready-made item. Not
                     rendered for a reader with neither, and the endpoint behind it 404s
                     there anyway. See the recurring-charge rule in
                     docs/budget-planner-rules.md. --}}
                @if ($accountsEnabled || $hasBills)
                    <button type="button" class="btn btn-sm btn-outline-secondary mt-2" id="suggestItemsBtn">{{ $hasBills ? 'Suggest items' : 'Suggest from ledger' }}</button>
                    <div class="border rounded p-2 mt-3 d-none" id="itemSuggestions">
                        <div class="small fw-semibold">{{ $hasBills ? 'What repeats on this line' : "Repeating charges in this line's ledger" }}</div>
                        <p class="small text-muted mb-2" id="itemSuggestionsNote"></p>
                        <div id="itemSuggestionList"></div>
                        <div class="d-flex justify-content-between small border-top pt-2 mt-2" id="itemSuggestionTotalRow">
                            <span>Line total after adding</span>
                            <span class="fw-semibold" id="itemSuggestionTotal"></span>
                        </div>
                        <button type="button" class="btn btn-sm btn-primary mt-2" id="addSuggestedBtn">Add selected</button>
                    </div>
                @endif
                <div class="alert alert-danger d-none mt-3" id="itemizeError" role="alert"></div>
            </div>
            <div class="modal-footer justify-content-between">
                {{-- invisible, not d-none: the slot has to stay so Done doesn't
                     jump to the left edge when there is nothing to remove. --}}
                <button type="button" class="btn btn-outline-danger invisible" id="removeItemizationBtn">Remove itemization</button>
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Done</button>
            </div>
        </div>
    </div>
</div>

{{-- Note popup (budgets.note), opened from the pencil on a planner row. --}}
<div class="modal fade" id="noteModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="noteTitle">Note</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <label class="form-label" for="noteText">Why is this amount what it is?</label>
                <textarea class="form-control" id="noteText" rows="3" maxlength="255"></textarea>
                <div class="alert alert-danger d-none mt-3" id="noteError" role="alert"></div>
            </div>
            <div class="modal-footer justify-content-between">
                <button type="button" class="btn btn-outline-danger invisible" id="clearNoteBtn">Clear note</button>
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Done</button>
            </div>
        </div>
    </div>
</div>

{{-- New/Edit Category modals (ported from categories/index.blade.php for the
     Edit Categories mode on this page) --}}
<div class="modal fade" id="newCategoryModal" tabindex="-1" aria-hidden="true" data-bs-backdrop="static">
    <div class="modal-dialog modal-dialog-centered">
        <form class="modal-content" id="newCategoryForm">
            <div class="modal-header">
                <h5 class="modal-title" id="newCategoryModalTitle">New Category</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                {{-- Group and cash flow come from whichever group's "+ Category" button
                     was clicked, so they're shown as read-only context, not fields. --}}
                <p class="text-muted mb-3">Adding to: <strong id="newCategoryContextGroup"></strong>
                    (<span id="newCategoryContextCashFlow"></span>)</p>
                <input type="hidden" id="newCategoryGroup" name="group_name">
                <input type="hidden" id="newCategoryCashFlow" name="cash_flow">
                <div class="mb-3">
                    <label class="form-label fw-bold" for="newCategoryName">Name</label>
                    <input type="text" class="form-control" id="newCategoryName" name="name" maxlength="40" required>
                </div>
                <div class="mb-3">
                    <label class="form-label fw-bold">Type</label>
                    {{-- Each button carries its style's color, matching the badge the
                         row will get on the planner. --}}
                    <div class="btn-group btn-group-equal w-100" role="group" aria-label="Category type">
                        @foreach (\App\Enums\SpendingStyle::cases() as $style)
                            <input type="radio" class="btn-check" name="show_as" id="newCategoryShowAs{{ $style->name }}"
                                   value="{{ $style->value }}" autocomplete="off" @if ($loop->first) required @endif>
                            <label class="btn btn-outline-{{ $style->color() }}" for="newCategoryShowAs{{ $style->name }}">{{ $style->label() }}</label>
                        @endforeach
                    </div>
                </div>
                {{-- No static alert: a rejection is painted onto the fields by
                     applyFormErrors, which puts anything it cannot attach into a
                     summary it prepends to this .modal-body itself. --}}
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary">Save</button>
            </div>
        </form>
    </div>
</div>

{{-- New Group: client-side only. An empty group has nothing to persist (it is
     identical to a group left dangling by dragging its last category out), so
     this modal makes no request — the group becomes real the moment its first
     category is saved. --}}
<div class="modal fade" id="newGroupModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form class="modal-content" id="newGroupForm">
            <div class="modal-header">
                <h5 class="modal-title" id="newGroupModalTitle">New Group</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="mb-3">
                    {{-- maxlength matches StoreCategoryRequest's group_name rule so an
                         over-long name fails here, not later on the first category. --}}
                    <label class="form-label fw-bold" for="newGroupName">Group name</label>
                    <input type="text" class="form-control" id="newGroupName" name="group_name" maxlength="40" required>
                    <div class="form-text">The group appears right away; it is saved once you add a category to it.</div>
                </div>
                <div class="alert alert-danger d-none" id="newGroupError" role="alert"></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary">Add Group</button>
            </div>
        </form>
    </div>
</div>

{{-- Edit Group: renames every category in one group of one cash-flow section.
     A group that is still empty has nothing on the server yet, so its rename
     stays client-side (see the submit handler). --}}
<div class="modal fade" id="editGroupModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form class="modal-content" id="editGroupForm">
            <div class="modal-header">
                <h5 class="modal-title" id="editGroupModalTitle">Edit Group</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="mb-3">
                    <label class="form-label fw-bold" for="editGroupName">Group name</label>
                    <input type="text" class="form-control" id="editGroupName" name="group_name" maxlength="40" required>
                </div>
                <div class="alert alert-danger d-none" id="editGroupError" role="alert"></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary">OK</button>
            </div>
        </form>
    </div>
</div>

<div class="modal fade" id="editCategoryModal" tabindex="-1" aria-hidden="true" data-bs-backdrop="static">
    <div class="modal-dialog modal-dialog-centered">
        <form class="modal-content" id="editCategoryForm">
            <div class="modal-header">
                <h5 class="modal-title" id="editCategoryModalTitle">Edit Category</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                {{-- Group and cash flow are read-only context here, same as New Category —
                     group membership is changed by dragging rows between groups instead. --}}
                <p class="text-muted mb-3">In: <strong id="editCategoryContextGroup"></strong>
                    (<span id="editCategoryContextCashFlow"></span>)</p>
                <input type="hidden" id="editCategoryGroup" name="group_name">
                <div class="mb-3">
                    <label class="form-label fw-bold" for="editCategoryName">Name</label>
                    <input type="text" class="form-control" id="editCategoryName" name="name" maxlength="40" required>
                </div>
                <div class="mb-3">
                    <label class="form-label fw-bold">Type</label>
                    <div class="btn-group btn-group-equal w-100" role="group" aria-label="Category type">
                        @foreach (\App\Enums\SpendingStyle::cases() as $style)
                            <input type="radio" class="btn-check" name="show_as" id="editCategoryShowAs{{ $style->name }}"
                                   value="{{ $style->value }}" autocomplete="off" @if ($loop->first) required @endif>
                            <label class="btn btn-outline-{{ $style->color() }}" for="editCategoryShowAs{{ $style->name }}">{{ $style->label() }}</label>
                        @endforeach
                    </div>
                </div>
                {{-- The hidden 0 comes first so FormData's last value is the box's
                     when ticked and 0 when not: an unticked box sends nothing. --}}
                <div class="form-check mb-3">
                    <input type="hidden" name="irregular" value="0">
                    <input class="form-check-input" type="checkbox" name="irregular" value="1" id="editCategoryIrregular">
                    <label class="form-check-label" for="editCategoryIrregular">Paid a few times a year</label>
                    <div class="form-text">Such as an annual premium or a property tax bill. The year-end projection
                        then stops scaling this line's payments so far across the whole year.</div>
                </div>
                {{-- Hidden and disabled on an income line, which is the pay itself,
                     so nothing is posted for it. A transfer drops the Tax choice
                     (App\Enums\PayrollPart::for()). --}}
                <div class="mb-3" id="editCategoryPayrollRow">
                    <label class="form-label fw-bold" for="editCategoryPayroll">Taken out of my paycheck
                        <span class="fw-normal text-muted">(optional)</span></label>
                    <select class="form-select" name="payroll_part" id="editCategoryPayroll">
                        <option value="">No</option>
                        @foreach (\App\Enums\PayrollPart::cases() as $part)
                            <option value="{{ $part->value }}">{{ $part->label() }}</option>
                        @endforeach
                    </select>
                    <div class="form-text">Only for a budget that holds your pay before deductions: income tax, a 401(k),
                        health insurance your employer takes out.
                        {{-- A page of its own: the help dialog cannot open over this one. --}}
                        <a href="{{ route('help.show', 'budgeting-your-paycheck') }}" target="_blank" rel="noopener">How this works</a></div>
                </div>
                {{-- See #newCategoryModal: applyFormErrors owns this modal's errors. --}}
            </div>
            {{-- Delete sits in the left slot in outline-danger, the same shape as
                 "Clear note" and "Remove itemization". type="button" matters — it
                 is inside the edit form and would otherwise submit it. --}}
            <div class="modal-footer justify-content-between">
                <button type="button" class="btn btn-outline-danger" id="deleteCategoryBtn">Delete</button>
                <span>
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary">Save</button>
                </span>
            </div>
        </form>
    </div>
</div>

{{-- Delete confirmation. Its own modal rather than a confirm(): a category can
     carry years of budgets, a tracking history, ledger transactions, remembered
     import names and a dashboard widget, and the counts are worth reading before
     an irreversible delete. Outside #editCategoryForm — forms cannot nest. --}}
<div class="modal fade" id="deleteCategoryModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">Delete <span id="deleteCategoryName"></span>?</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <p class="text-muted" id="deleteCategoryLoading">Checking what this category holds&hellip;</p>

                <div class="d-none" id="deleteCategoryDetail">
                    <p><strong class="text-danger">This permanently deletes the category's budget and
                        tracking history.</strong> There is no undo, and the figures cannot be recovered
                        from anywhere else.</p>

                    <ul class="list-unstyled" id="deleteCategoryImpact"></ul>

                    <div class="d-none" id="deleteCategoryReplacementWrap">
                        <label class="form-label fw-bold" for="deleteCategoryReplacement">Hand the rest over to</label>
                        <select class="form-select" id="deleteCategoryReplacement">
                            <option value="">Nothing — leave them uncategorized</option>
                        </select>
                        <div class="form-text">Only categories in the same section are offered — moving
                            transactions across would flip how they count.</div>
                    </div>
                </div>

                <div class="alert alert-danger d-none mt-3" id="deleteCategoryError" role="alert"></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary me-auto" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-outline-danger" id="confirmDeleteCategoryBtn" disabled>Delete permanently</button>
            </div>
        </div>
    </div>
</div>

{{-- Create-budget-for-year modal (ports the legacy budgetCreationModal) --}}
<div class="modal fade" id="createYearModal" tabindex="-1" aria-hidden="true" data-bs-backdrop="static">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="createYearModalLabel">Create Budget for {{ $year }}</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <p class="mb-4" id="createYearModalPrompt">No budget data exists for <strong>{{ $year }}</strong>. How would you like to create it?</p>
                {{-- Danger, not warning: this branch destroys a year of entered
                     figures with no undo. The count is written in by the JS from
                     /api/budget-years, so it names what is actually at stake. --}}
                <div class="alert alert-danger d-none" id="resetWarning" role="alert"></div>
                <div class="form-check mb-3">
                    <input class="form-check-input" type="radio" name="creationOption" id="copyLatest" value="copy_latest" checked>
                    <label class="form-check-label" for="copyLatest">
                        <strong>Copy from latest available year</strong>
                        <div class="text-muted small">Copy the most recent budget (<span id="latestYear">&hellip;</span>)</div>
                    </label>
                </div>
                <div id="preserveExistingAnchorLatest"></div>
                <div class="form-check mb-3">
                    <input class="form-check-input" type="radio" name="creationOption" id="copySpecific" value="copy_year">
                    <label class="form-check-label" for="copySpecific">
                        <strong>Copy from specific year</strong>
                        <div class="text-muted small">Choose which year's budget to copy</div>
                    </label>
                </div>
                <div class="ms-4 mb-3 d-none" id="sourceYearGroup">
                    <select class="form-select" id="sourceYear"></select>
                </div>
                <div id="preserveExistingAnchorSpecific"></div>
                <div class="form-check ms-4 mb-3 d-none" id="preserveExistingGroup">
                    <input class="form-check-input" type="checkbox" id="preserveExisting">
                    <label class="form-check-label" for="preserveExisting">
                        Keep existing budget entries for {{ $year }} (categories that are missing or still at $0.00 will be filled in)
                    </label>
                </div>
                <div class="form-check mb-3">
                    <input class="form-check-input" type="radio" name="creationOption" id="createBlank" value="blank">
                    <label class="form-check-label" for="createBlank">
                        <strong>Create blank budget</strong>
                        <div class="text-muted small">Start fresh with all amounts at $0.00</div>
                    </label>
                </div>
                <div class="alert alert-danger d-none" id="creationError" role="alert"></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-primary" id="createBudgetBtn">Create Budget</button>
            </div>
        </div>
    </div>
</div>

{{-- Reset confirmation. Bootstrap has no stacked modals, so this is a handoff:
     #createYearModal closes and this opens on its hidden.bs.modal, the same shape
     #editCategoryModal → #deleteCategoryModal already uses. Deliberately
     one-directional — Cancel closes and returns to the page rather than
     reopening the options, because hidden.bs.modal fires on both outcomes and
     telling them apart is the fragile part (see settings/general.blade.php's
     comment about exactly that). Reached only when the reset would actually
     purge; "Keep existing" submits straight through. --}}
<div class="modal fade" id="confirmResetModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">Reset the {{ $year }} budget?</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <p id="confirmResetSummary"></p>
                <p class="text-body-secondary mb-0">There is no undo, and the figures cannot be
                    recovered from anywhere else.</p>
                <div class="alert alert-danger d-none mt-3" id="confirmResetError" role="alert"></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary me-auto" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-danger" id="confirmResetBtn">Reset Budget</button>
            </div>
        </div>
    </div>
</div>

@if ($categories->isEmpty())
    <x-category-setup-modal />
@endif
@endsection

@push('scripts')
<script type="module" @cspNonce>
const year = {{ $year }};
const maxYear = {{ $maxYear }};
const budgetExists = @json($budgetExists);
const hasCategories = @json(! $categories->isEmpty());
let yearsWithData = [];
let yearCounts = {}; // year -> budget entries, for what a reset would destroy

// --- Year navigation ---
async function loadYears() {
    const data = await apiFetch('{{ route('budget.years') }}');
    yearsWithData = data.years;
    yearCounts = data.counts ?? {};
    return data;
}

document.getElementById('prevYear')?.addEventListener('click', () => navigate(+document.getElementById('prevYear').dataset.year));
document.getElementById('nextYear')?.addEventListener('click', () => navigate(+document.getElementById('nextYear').dataset.year));

function navigate(target) {
    if (target > maxYear) return;
    window.location.href = `/budget/${target}`;
}

// --- Create-year modal ---
let resetMode = false;

async function showCreateModal() {
    const data = await loadYears();
    const modalEl = document.getElementById('createYearModal');
    document.getElementById('latestYear').textContent = data.latest ?? 'none available';
    const sourceSelect = document.getElementById('sourceYear');
    sourceSelect.innerHTML = data.years.map(y => `<option value="${y}">${y}</option>`).join('');
    if (!data.latest) {
        document.getElementById('copyLatest').disabled = true;
        document.getElementById('copySpecific').disabled = true;
        document.getElementById('createBlank').checked = true;
    }
    updateModalMode();
    bootstrap.Modal.getOrCreateInstance(modalEl).show();
}

function updateModalMode() {
    document.getElementById('createYearModalLabel').textContent = resetMode ? `Reset Budget for ${year}` : `Create Budget for ${year}`;
    document.getElementById('createYearModalPrompt').innerHTML = resetMode
        ? `<strong>${year}</strong> already has budget data. How would you like to reset it?`
        : `No budget data exists for <strong>${year}</strong>. How would you like to create it?`;
    // One modal serves both jobs, so its primary action has to say which one it
    // is doing — in color as well as words, and flip back when it is a create.
    const button = document.getElementById('createBudgetBtn');
    button.textContent = resetMode ? 'Reset Budget' : 'Create Budget';
    button.classList.toggle('btn-danger', resetMode);
    button.classList.toggle('btn-primary', ! resetMode);
    updateResetUI();
}

// What the chosen options actually amount to. Read by the warning, by the
// create button (which only detours through the confirmation when purging) and
// by the request itself, so all three can never disagree.
function creationIntent() {
    const option = document.querySelector('input[name="creationOption"]:checked')?.value;
    const isCopy = option === 'copy_latest' || option === 'copy_year';

    return { option, isCopy, purge: resetMode && (! isCopy || ! document.getElementById('preserveExisting').checked) };
}

// "24 budget entries" / "1 budget entry", from the live per-year count — the
// confirmation must never overstate what a reset costs.
function entryCountText() {
    const count = Number(yearCounts[year] ?? 0);

    return `${count} budget ${count === 1 ? 'entry' : 'entries'}`;
}

function updateResetUI() {
    const { option, isCopy, purge } = creationIntent();
    const preserveGroup = document.getElementById('preserveExistingGroup');
    const anchorId = option === 'copy_latest' ? 'preserveExistingAnchorLatest' : 'preserveExistingAnchorSpecific';
    document.getElementById(anchorId).after(preserveGroup);
    preserveGroup.classList.toggle('d-none', !resetMode || !isCopy);
    const warning = document.getElementById('resetWarning');
    warning.textContent = `This will permanently delete ${entryCountText()} for ${year} before creating the new budget.`;
    warning.classList.toggle('d-none', !purge);
}

// Not while arriving straight into Edit Categories mode from the setup modal:
// this would open on top of it, and it asks about a year the user has not got
// as far as caring about.
if (!budgetExists && hasCategories && window.location.hash !== '#edit-categories') {
    resetMode = false;
    showCreateModal();
}

document.getElementById('resetBudgetBtn')?.addEventListener('click', () => {
    resetMode = true;
    document.getElementById('preserveExisting').checked = false;
    showCreateModal();
});

document.querySelectorAll('input[name="creationOption"]').forEach(radio => {
    radio.addEventListener('change', () => {
        document.getElementById('sourceYearGroup').classList.toggle('d-none', radio.value !== 'copy_year' || !radio.checked);
        updateResetUI();
    });
});

document.getElementById('preserveExisting').addEventListener('change', updateResetUI);

// The request itself, shared by the create button and the reset confirmation:
// same body either way, only the button and the error box driving it differ.
async function submitBudgetCreation(button, errorEl) {
    const { option, purge } = creationIntent();
    const label = button.textContent;
    button.disabled = true;
    button.textContent = resetMode ? 'Resetting…' : 'Creating…';
    errorEl.classList.add('d-none');
    try {
        await apiFetch(`/budget/${year}`, { method: 'POST', body: {
            option,
            source_year: option === 'copy_year' ? +document.getElementById('sourceYear').value : null,
            reset: resetMode,
            purge,
        }});
        window.location.reload();
    } catch (err) {
        errorEl.textContent = err.message || 'Could not create the budget.';
        errorEl.classList.remove('d-none');
        button.disabled = false;
        button.textContent = label;
    }
}

document.getElementById('createBudgetBtn').addEventListener('click', () => {
    const button = document.getElementById('createBudgetBtn');
    // Only a purge is worth a second question — with "Keep existing" ticked this
    // adds figures rather than destroying them, and goes straight through.
    if (! creationIntent().purge) {
        return submitBudgetCreation(button, document.getElementById('creationError'));
    }

    // Hand off to the confirmation. Bootstrap has no stacked modals, so this
    // closes and the confirm opens once it has gone — the shape
    // #editCategoryModal → #deleteCategoryModal already uses below.
    const modalEl = document.getElementById('createYearModal');
    modalEl.addEventListener('hidden.bs.modal', openResetConfirm, { once: true });
    bootstrap.Modal.getInstance(modalEl).hide();
});

function openResetConfirm() {
    document.getElementById('confirmResetSummary').textContent =
        `${entryCountText()} for ${year} will be permanently deleted.`;
    document.getElementById('confirmResetError').classList.add('d-none');
    const button = document.getElementById('confirmResetBtn');
    button.disabled = false;
    button.textContent = 'Reset Budget';
    bootstrap.Modal.getOrCreateInstance(document.getElementById('confirmResetModal')).show();
}

// Cancel is a plain dismiss: it closes and returns to the page rather than
// reopening the options, because hidden.bs.modal fires for the confirm too and
// telling the two apart is the part that breaks.
document.getElementById('confirmResetBtn').addEventListener('click', () => {
    submitBudgetCreation(
        document.getElementById('confirmResetBtn'),
        document.getElementById('confirmResetError'),
    );
});

// --- Annual/monthly display unit ---
// budgets.amount (and budget_items.amount) is always stored annual; every
// input/output on this page passes through these two functions at its edge —
// data-amount, .item-row[data-itemid], and every server payload stay annual
// throughout, only what's shown in a field or a total is ever converted.
const amountDisplaySelect = document.getElementById('budgetAmountDisplay');
let amountUnit = amountDisplaySelect?.value ?? 'annual';
const UNIT_DIVISOR = { annual: 1, monthly: 12 };
const toDisplayNumber = (annual) => Number(annual) / UNIT_DIVISOR[amountUnit];
const toAnnualNumber = (display) => Number(display) * UNIT_DIVISOR[amountUnit];
const formatDisplay = (annual) => window.formatMoney(toDisplayNumber(annual));

// What an amount *field* shows, as opposed to what a total prints: zero is an
// empty box over the placeholder, per _category-row.blade.php. The three places
// that write a field — the server's initial render, the Amounts toggle and
// applyBudgetResponse — have to agree, so they all come through here.
const amountFieldValue = (annual) => (Number(annual) === 0 ? '' : toDisplayNumber(annual).toFixed(2));

// --- Inline amount editing ---
// The row owns the amount; the popups below own everything else. One debounced
// autosave loop, shared with the tracking worksheet (resources/js/money-cell.js).
const amountCellHandles = new Map(); // category id -> money-cell handle, for the toggle's repaint
const amountCells = window.createMoneyCells({
    // Clearing a cell stores $0.00 — it is a value, not a deletion. The budgets
    // row survives with its note and its sub-items, so this is not the
    // worksheet's blank rule (where a missing row genuinely means "not tracked
    // yet"); here $0 and no-row are the same figure, so blank has to round-trip
    // or the box would spring back and contradict every other zero on screen.
    // Reset Budget remains the only thing that removes rows.
    blank: 'null',
    // Ctrl+Z / Ctrl+Shift+Z step through this page's saved amounts
    // (resources/js/cell-history.js). Not the itemize modal's cells: an open
    // modal leaves the key to the browser, and those rows are rebuilt per open.
    history: true,
    save: (input, amount) => apiFetch(`/budget/${year}/categories/${input.dataset.catid}`, {
        method: 'PUT', body: { amount: amount === null ? 0 : toAnnualNumber(amount) },
    }),
    onResult: (input, data) => applyBudgetResponse(data),
});

function attachAmountCell(row) {
    // Group placeholders carry .category-row too, but have no amount cell.
    const input = row?.querySelector('.budget-amount');
    if (input) amountCellHandles.set(input.dataset.catid, amountCells.attach(input));
}

document.querySelectorAll('.category-row').forEach(attachAmountCell);

// The toggle itself: view-prefs.js persists it in the background off the select's
// data-view-pref, and this repaints every rendered amount in place — no reload.
amountDisplaySelect?.addEventListener('change', () => {
    // Category rows carry the annual truth in data-amount, so they just
    // reconvert from that. Item rows don't (an uncommitted draft has no server
    // figure to read back from), so they instead undo the old unit and reapply
    // the new one against whatever's currently typed.
    const oldDivisor = UNIT_DIVISOR[amountUnit];
    amountUnit = amountDisplaySelect.value;
    document.querySelector('[data-income-period]').textContent = amountUnit === 'monthly' ? 'month' : 'year';

    for (const row of document.querySelectorAll('.category-row')) {
        const input = row.querySelector('.budget-amount');
        if (!input) continue;
        // A zero stays an empty box in either unit, and rebasing to '' is what
        // keeps money-cell's baseline agreeing with what is on screen.
        const display = amountFieldValue(row.dataset.amount || 0);
        input.value = display;
        amountCellHandles.get(input.dataset.catid)?.rebase(display);
    }

    // The Previous Year column's two figures are in the same unit, so both
    // convert with everything else — off their own annual truth, never by
    // reparsing the text. Two separate loops (not one over .prev-year-value)
    // because .prev-year-actual carries a variance color class that a bare
    // textContent overwrite of the parent would leave in place but orphaned
    // from the number it was judged against.
    for (const el of document.querySelectorAll('.prev-year-budget')) {
        const annual = el.dataset.prevAmount;
        el.textContent = annual === '' ? '' : formatDisplay(Number(annual));
    }
    for (const el of document.querySelectorAll('.prev-year-actual')) {
        el.textContent = formatDisplay(Number(el.dataset.prevActual));
    }

    for (const tbody of document.querySelectorAll('#categoryTable tbody[data-cash-flow]')) {
        recomputeGroupTotals(tbody);
        recomputeCashFlowTotal(tbody);
    }
    // Once, after the loop: it is a whole-table pass and reads every section.
    recomputeBudgetRemaining();

    if (itemizingCategory !== null) {
        document.getElementById('itemizeTotal').textContent =
            formatDisplay(Number(rowFor(itemizingCategory)?.dataset.amount || 0));
        for (const row of document.querySelectorAll('#itemList .item-row')) {
            const input = row.querySelector('.item-amount');
            if (!input.value.trim()) continue;
            const annual = Number(input.value) * oldDivisor;
            const display = toDisplayNumber(annual).toFixed(2);
            input.value = display;
            itemCellHandles.get(row)?.rebase(display);
        }
    }
});

function rowFor(categoryId) {
    return document.querySelector(`.category-row[data-catid="${categoryId}"]`);
}

// Walks one section's tbody into
// [{ headerEl, groupName, totalEl, rows: [tr...], placeholders: [tr...] }] in DOM
// order, including groups with zero rows (dangling, emptied by a drag).
//
// Placeholder rows carry .category-row too (they have to, to be a legal Sortable
// drop target) so they are checked first and collected separately — this is the
// single chokepoint that keeps them out of totals, persisted order, and sorting.
//
// Declared out here, above the `if (categoryTable)` block below, because
// applyBudgetResponse and the amount-display toggle are both outside it and must
// be able to reach recomputeGroupTotals/recomputeCashFlowTotal — a function
// declared inside an `if` block in a module script is scoped to that block.
function walkSection(tbody) {
    const groups = [];
    let current = null;
    for (const el of tbody.children) {
        if (el.classList.contains('group-header')) {
            current = {
                headerEl: el,
                groupName: el.dataset.groupName,
                totalEl: el.querySelector('.group-total-amount'),
                rows: [],
                placeholders: [],
            };
            groups.push(current);
        } else if (el.classList.contains('group-placeholder') && current) {
            current.placeholders.push(el);
        } else if (el.classList.contains('category-row') && current) {
            current.rows.push(el);
        }
    }
    return groups;
}

// A client-side sum over each group's data-amount, no server round-trip.
// Reordering never moves money between sections, so this alone is enough for a
// drag; deleting a category does change the section total, which is what
// recomputeCashFlowTotal below is for.
function recomputeGroupTotals(tbody) {
    for (const group of walkSection(tbody)) {
        const total = group.rows.reduce((sum, row) => sum + Number(row.dataset.amount || 0), 0);
        group.totalEl.textContent = formatDisplay(total);
    }
}

// The section's own total. Summing the section's rows matches the server, whose
// cash-flow total is the sum of the year's budget amounts for that cash flow
// (BudgetSummaryService::totalsForYear).
function recomputeCashFlowTotal(tbody) {
    const total = [...tbody.querySelectorAll('.category-row:not(.group-placeholder)')]
        .reduce((sum, row) => sum + Number(row.dataset.amount || 0), 0);
    document.getElementById(`cashFlowTotal_${tbody.dataset.cashFlow}`).textContent =
        formatDisplay(total);
}

// The JS half of the Summary section, and of the chip in the sticky band.
//
// Every rule App\Support\BudgetRemaining states is restated here and the two must
// move together — in − out − transfers, the em dash for a year with nothing
// budgeted, and the three tints. The one thing the server owns outright, the
// warning band, is read off data-warn-within rather than restated, so there is
// still a single definition of it. Same arrangement tracking-totals.js has with
// _grid.blade.php, and theme.js with theme-boot.blade.php.
//
// A whole-table pass on purpose, for tracking-totals.js' reasons: this is at most
// a few hundred rows already walked by recomputeGroupTotals on the same tick, and
// repainting from the DOM makes it self-healing — an out-of-order save, a drag, a
// delete and anything added later all land correctly with no state to maintain.
//
// The tint is decided on the *annual* figure and only the printing goes through
// formatDisplay(), so switching Amounts between per-year and per-month rescales
// both readouts without ever repainting a color.
const TINTS = ['text-muted', 'text-danger', 'text-warning-emphasis', 'text-success'];
// PHP and JS both sum floats; round before the sign, the tint and the format are
// decided, or a section budgeted to the cent can print a red "-$0.00". The `|| 0`
// folds -0, which Intl otherwise prints with its sign.
const round2 = (n) => (Math.round(n * 100) / 100) || 0;

function recomputeBudgetRemaining() {
    const table = document.getElementById('categoryTable');
    const summary = document.getElementById('budgetSummary');
    if (!table || !summary) return;

    const totals = {};
    for (const flow of [0, 1, 2]) {
        const tbody = table.querySelector(`tbody[data-cash-flow="${flow}"]`);
        totals[flow] = round2([...(tbody?.querySelectorAll('.category-row:not(.group-placeholder)') ?? [])]
            .reduce((sum, row) => sum + Number(row.dataset.amount || 0), 0));

        const cell = summary.querySelector(`tr.summary-row[data-flow="${flow}"] td:last-child`);
        if (cell) cell.textContent = formatDisplay(totals[flow]);
    }

    // App\Support\TakeHomePay's half: income less the lines marked as taken out
    // of a paycheck, and nothing at all until one of them holds a figure.
    const taken = round2([...table.querySelectorAll('.category-row:not(.group-placeholder)')]
        .reduce((sum, row) => sum + (row.dataset.payroll ? Number(row.dataset.amount || 0) : 0), 0));
    document.getElementById('takeHomeRow')?.classList.toggle('d-none', taken === 0);
    const takeHome = document.getElementById('takeHomeTotal');
    if (takeHome) takeHome.textContent = formatDisplay(round2(totals[0] - taken));

    const remaining = round2(totals[0] - totals[1] - totals[2]);
    // "Budgeted" is any non-zero section, matching BudgetRemaining::budgeted():
    // a year with no budget totals zero everywhere, and an amber $0.00 on an
    // empty planner would be a confident statement about nothing.
    const budgeted = totals[0] !== 0 || totals[1] !== 0 || totals[2] !== 0;

    for (const el of [document.getElementById('budgetRemainingTotal'),
                      document.getElementById('budgetRemainingChipValue')]) {
        if (!el) continue;
        const warnWithin = Number(el.closest('[data-warn-within]')?.dataset.warnWithin ?? 0);
        el.classList.remove(...TINTS);
        if (!budgeted) {
            el.classList.add('text-muted');
            el.textContent = '—';
            continue;
        }
        el.classList.add(remaining < 0
            ? 'text-danger'
            : (remaining <= warnWithin ? 'text-warning-emphasis' : 'text-success'));
        el.textContent = formatDisplay(remaining);
    }
}

// Every control in a row is named after its category, so a rename has to reach
// all of them or a screen reader goes on announcing the old name. Reads
// data-name and data-note off the row, so set those first. The wording mirrors
// _category-row.blade.php's, and the two move together.
function nameRowControls(row) {
    const { name, note } = row.dataset;
    const label = (selector, text) => row.querySelector(selector).setAttribute('aria-label', text);

    label('.edit-btn', `Edit ${name}`);
    row.querySelector('.edit-btn').title = `Edit ${name}`;
    // aria-label and never title: the note popover reads its text off the row's
    // data-note, and a `title` on the trigger would come back as the popover's
    // header — see the note popover rule.
    label('.note-btn', note ? `Show note for ${name}` : `Add a note to ${name}`);
    label('.note-preview', `Note for ${name}`);
    label('.itemize-btn', `Itemize ${name}`);
    label('.budget-amount', `${name} budget amount`);
}

// The single repaint path: inline save, every item mutation, note save and
// remove-itemization all land here, so the lock, the note pip and the two
// totals can never drift apart from each other.
function applyBudgetResponse(data) {
    const row = rowFor(data.category_id);
    if (row) {
        const itemized = data.itemized;
        row.dataset.amount = data.amount_raw;
        row.dataset.itemized = itemized ? '1' : '0';
        row.dataset.note = data.note ?? '';

        const input = row.querySelector('.budget-amount');
        // Never overwrite what the user is still typing — money-cell tracks the
        // sent value as its own baseline, so skipping this is safe. When we do
        // write, rebase alongside it: a save of 0 leaves money-cell holding
        // "0.00" while the box shows '', and the next clear would then look like
        // a change and cost a redundant request.
        if (input !== document.activeElement || itemized) {
            input.value = amountFieldValue(data.amount_raw);
            amountCellHandles.get(String(data.category_id))?.rebase(input.value);
        }
        input.readOnly = itemized;
        input.classList.toggle('derived', itemized);

        const itemizeBtn = row.querySelector('.itemize-btn');
        itemizeBtn.classList.toggle('locked', itemized);   // CSS swaps the icon
        itemizeBtn.title = itemized
            ? 'Calculated from items — click to edit them'
            : 'Break this amount into items';

        row.querySelector('.note-btn').classList.toggle('has-note', Boolean(data.note));
        nameRowControls(row); // the note button's name says whether there is a note

        // The preview column and the row's own has-note, which is what tells CSS
        // the note has taken the icon's place. textContent, not innerHTML — this
        // is user-supplied text.
        row.classList.toggle('has-note', Boolean(data.note));
        row.querySelector('.note-preview').textContent = data.note ?? '';
    }
    // Recomputed client-side rather than painted from data.group_total/
    // data.cash_flow_total directly: those are pre-formatted annual currency
    // strings, and reformatting them into the display unit would mean parsing
    // "$1,234.56" back into a number. Summing data-amount (always annual, just
    // updated above) and formatting through formatDisplay() is the one path
    // that already exists for this — recomputeCashFlowTotal's own comment notes
    // it already agrees with the server's total. Guarded: the tbody can
    // legitimately be gone by the time a save lands, e.g. a drag emptied the
    // group and pruneEmptyGroups took it out from under us.
    const tbody = document.querySelector(`#categoryTable tbody[data-cash-flow="${data.cash_flow}"]`);
    if (tbody) {
        recomputeGroupTotals(tbody);
        recomputeCashFlowTotal(tbody);
    }
    // Outside that guard: it reads all three sections, so a missing tbody is one
    // of its inputs rather than a reason to skip it.
    recomputeBudgetRemaining();

    if (itemizingCategory === data.category_id) {
        document.getElementById('itemizeTotal').textContent = formatDisplay(data.amount_raw);
        document.getElementById('removeItemizationBtn').classList.toggle('invisible', ! data.itemized);
    }
}

// --- Itemize popup ---
// The list is built once on open and then maintained in place. Re-rendering it
// from every response would be simpler, but it would also yank focus out of the
// field being typed in, which is the whole point of the draft row below.
let itemizingCategory = null;

const itemCellHandles = new Map(); // item row -> money-cell handle, for the toggle's repaint
const itemCells = window.createMoneyCells({
    save: (input) => commitItemRow(input.closest('.item-row')),
    onResult: (input, data) => { if (data) applyBudgetResponse(data); },
});

// The message comes off the ApiError the server actually sent; the fallback is
// only for a rejection carrying nothing to say.
function showItemizeError(show = true, message = null) {
    const box = document.getElementById('itemizeError');
    box.textContent = message || 'Could not save the item.';
    box.classList.toggle('d-none', ! show);
}

// Serialized per row: a name blur and an amount debounce can fire together, and
// without this the second call would POST a duplicate before the first returned
// with the id that turns the draft into a real item.
function commitItemRow(row) {
    const next = (row.chain ?? Promise.resolve()).then(() => saveItemRow(row), () => saveItemRow(row));
    row.chain = next.catch(() => {});

    return next;
}

// One definition for both writers of row.dataset.saved — they have to produce
// byte-identical strings or the no-op check silently never fires.
function itemSignature(name, amount) {
    return `${name}|${amount}`;
}

async function saveItemRow(row) {
    if (itemRowIsGone(row)) return null;
    const name = row.querySelector('.item-name').value.trim();
    const raw = window.cleanMoneyValue(row.querySelector('.item-amount').value).trim();
    if (raw !== '' && isNaN(parseFloat(raw))) return null;
    // Display units throughout this function — the signature must match what
    // buildItemRow() seeds from the server, which is also display units.
    // Only the request body converts, at the network boundary.
    const amount = raw === '' ? 0 : parseFloat(raw);

    // The name debounce and the amount cell both aim at this row, and each
    // field also commits on blur — without a signature the second one through
    // re-sends a row nothing has changed on. buildItemRow() seeds the same
    // string for rows loaded from the server, so the two must stay in step.
    const signature = itemSignature(name, amount);
    if (row.dataset.saved === signature) return null;

    if (! row.dataset.itemid) {
        // A draft row is born the moment it has a name; the amount can follow.
        if (! name) return null;
        const data = await apiFetch(`/budget/${year}/categories/${itemizingCategory}/items`, {
            method: 'POST', body: { name, amount: toAnnualNumber(amount) },
        });
        row.dataset.itemid = data.items[data.items.length - 1].id;
        row.dataset.saved = signature;
        // Deliberately no new draft row here: "+ Add item" is how another one
        // is summoned, and auto-spawning left a blank row nobody asked for.

        return data;
    }

    const data = await apiFetch(`/budget-items/${row.dataset.itemid}`, {
        method: 'PUT', body: { name, amount: toAnnualNumber(amount) },
    });
    row.dataset.saved = signature;

    return data;
}

async function runItemSave(row) {
    if (itemRowIsGone(row)) return;
    itemCells.indicator.begin();
    let failed = false;
    try {
        const data = await commitItemRow(row);
        if (data) applyBudgetResponse(data);
        showItemizeError(false);
    } catch (e) {
        failed = true;
        showItemizeError(true, e.message);
    } finally {
        itemCells.indicator.end({ failed });
    }
}

// A row on its way out, or already gone. Both of this row's fields autosave on
// a debounce, so a timer armed a moment before the × was clicked would otherwise
// still fire — creating the very draft the user just discarded.
function itemRowIsGone(row) {
    return ! row.isConnected || row.dataset.deleting === '1';
}

async function deleteItemRow(row) {
    row.dataset.deleting = '1';

    // An uncommitted draft has nothing on the server to delete, so it just goes
    // away. "+ Add item" brings another back.
    if (! row.dataset.itemid) {
        itemCellHandles.delete(row);
        row.remove();

        return;
    }
    itemCells.indicator.begin();
    let failed = false;
    try {
        applyBudgetResponse(await apiFetch(`/budget-items/${row.dataset.itemid}`, { method: 'DELETE' }));
        itemCellHandles.delete(row);
        row.billOffer?.remove();
        row.remove();
        showItemizeError(false);
    } catch (e) {
        failed = true;
        delete row.dataset.deleting;   // still on screen and still editable
        showItemizeError(true, e.message);
    } finally {
        itemCells.indicator.end({ failed });
    }
}

// What is still to be broken out: the category's amount less everything already
// itemized. Read from the row's data-amount (applyBudgetResponse keeps it
// current) rather than a captured payload, so it is right at any point in the
// popup's life. Positive only on the first open of a not-yet-itemized category,
// or after items have been deleted and the amount stayed at its last rollup.
function remainingAmount() {
    // Both operands annual: data-amount always is, and each item field holds a
    // display-unit value that must be converted back before subtracting.
    const total = Number(rowFor(itemizingCategory)?.dataset.amount || 0);
    const used = [...document.querySelectorAll('#itemList .item-row[data-itemid] .item-amount')]
        .reduce((sum, el) => sum + toAnnualNumber(parseFloat(el.value) || 0), 0);

    return Math.max(0, total - used);
}

function buildItemRow(item) {
    const row = document.createElement('div');
    row.className = 'input-group input-group-sm mt-1 item-row';
    if (item) row.dataset.itemid = item.id;
    row.innerHTML = `
        <input type="text" class="form-control item-name" maxlength="60" placeholder="Item name" aria-label="Item name">
        <span class="input-group-text">$</span>
        <input type="text" class="form-control item-amount text-end font-monospace" inputmode="decimal" placeholder="0.00" aria-label="Item amount">
        <button type="button" class="btn btn-outline-danger item-delete" aria-label="Remove item">&times;</button>`;

    const nameInput = row.querySelector('.item-name');
    const amountInput = row.querySelector('.item-amount');
    if (item) {
        nameInput.value = item.name;      // .value, not innerHTML — user input
        // item.amount is annual (server truth); the field and the saved
        // signature both work in display units, matching what saveItemRow()
        // reads back from the DOM.
        const display = toDisplayNumber(parseFloat(item.amount)).toFixed(2);
        amountInput.value = display;
        row.dataset.saved = itemSignature(item.name, parseFloat(display));
    } else {
        // Offer the unallocated remainder, so itemizing reads as breaking an
        // existing total apart rather than starting from nothing. Blank at zero:
        // a literal "0.00" would have to be selected before it could be typed
        // over, and an empty amount already commits as 0.
        const remaining = remainingAmount(); // annual
        amountInput.value = remaining > 0 ? toDisplayNumber(remaining).toFixed(2) : '';
    }

    // Must follow the value assignments above: money-cell snapshots the input's
    // current value as its saved baseline, and a prefill is not an unsaved edit.
    const debouncedName = window.debounce(() => runItemSave(row), 800);
    nameInput.addEventListener('input', debouncedName);
    nameInput.addEventListener('blur', () => runItemSave(row));
    itemCellHandles.set(row, itemCells.attach(amountInput));

    const deleteBtn = row.querySelector('.item-delete');
    // Keep focus where it is: letting the × blur the name field would run that
    // field's save handler first, so the click that discards a half-typed draft
    // would create it on the way out.
    deleteBtn.addEventListener('mousedown', (e) => e.preventDefault());
    deleteBtn.addEventListener('click', () => deleteItemRow(row));

    return row;
}

// The bill an item stands for costs something else now. Offered under its row and
// never taken by itself: the button types the figure into the item's own field,
// so it saves as any edit does (the bill-item rule in docs/bills-rules.md).
function buildBillOffer(item, row) {
    const offer = document.createElement('div');
    offer.className = 'small text-muted d-flex justify-content-between align-items-baseline gap-2 mb-2';
    const text = document.createElement('span');
    text.textContent = `${item.bill.name} now comes to ${formatDisplay(Number(item.bill.new_amount))}.`;
    const button = document.createElement('button');
    button.type = 'button';
    button.className = 'btn btn-link btn-sm p-0 text-nowrap';
    button.textContent = 'Use it';
    button.setAttribute('aria-label', `Use the new figure for ${item.name}`);
    button.addEventListener('click', async () => {
        row.querySelector('.item-amount').value = toDisplayNumber(Number(item.bill.new_amount)).toFixed(2);
        await runItemSave(row);
        if (document.getElementById('itemizeError').classList.contains('d-none')) offer.remove();
    });
    offer.append(text, button);
    row.billOffer = offer;

    return offer;
}

function appendDraftRow() {
    document.getElementById('itemList').appendChild(buildItemRow(null));
}

function renderItems(items) {
    const list = document.getElementById('itemList');
    list.innerHTML = '';
    itemCellHandles.clear(); // the old rows are gone; don't keep their handles alive
    for (const item of items) {
        const row = buildItemRow(item);
        list.appendChild(row);
        if (item.bill?.new_amount) list.appendChild(buildBillOffer(item, row));
    }
    // A draft only when there is nothing here yet — opening a popup that
    // already has items is just as likely to be about editing or deleting them,
    // and "+ Add item" is right there when it isn't.
    if (items.length === 0) appendDraftRow();
}

// The only way to a second draft row. A blank one already waiting is focused
// rather than stacked on, so repeated clicks can't pile up empty rows.
document.getElementById('addItemBtn').addEventListener('click', () => {
    const list = document.getElementById('itemList');
    // The last item, not the last element: an offer may sit under it.
    const last = [...list.querySelectorAll('.item-row')].at(-1);
    if (! last || last.dataset.itemid || last.querySelector('.item-name').value.trim()) appendDraftRow();
    list.lastElementChild.querySelector('.item-name').focus();
});

document.getElementById('removeItemizationBtn').addEventListener('click', async () => {
    if (! window.confirm('Remove all items? The current total stays as the category amount, which you can then edit directly.')) return;
    itemCells.indicator.begin();
    let failed = false;
    try {
        applyBudgetResponse(await apiFetch(`/budget/${year}/categories/${itemizingCategory}/items`, { method: 'DELETE' }));
        showItemizeError(false);
        // Nothing left to do in here — the list is rebuilt on the next open.
        // Stays open on failure so the error is readable.
        bootstrap.Modal.getInstance(document.getElementById('itemizeModal')).hide();
    } catch (e) {
        failed = true;
        showItemizeError(true, e.message);
    } finally {
        itemCells.indicator.end({ failed });
    }
});

// --- Suggest from ledger -------------------------------------------------
// The ledger's repeating charges in this line, offered as items. Nothing is
// written until "Add selected", and then everything ticked goes in ONE request:
// items saved one at a time re-derive the line's amount after the first, which
// would destroy the figure the "Everything else" row is the remainder of.
// Absent entirely with Accounts off, hence the guards on the button.
const suggestItemsBtn = document.getElementById('suggestItemsBtn');

function clearSuggestions() {
    if (! suggestItemsBtn) return;
    document.getElementById('itemSuggestions').classList.add('d-none');
    document.getElementById('itemSuggestionList').innerHTML = '';
}

// Every node is built with textContent: a charge's name is derived from a
// payee, which is whatever the bank or the user typed.
function buildSuggestionRow({ name, amount, note, sentence, checked, bill, replaces }, index) {
    const row = document.createElement('div');
    row.className = 'form-check mb-2';

    const box = document.createElement('input');
    box.type = 'checkbox';
    box.className = 'form-check-input item-suggestion';
    box.id = `itemSuggestion${index}`;
    box.checked = checked;
    box.dataset.name = name;
    box.dataset.amount = amount;   // annual, as the server sent it
    box.dataset.note = note ?? '';
    box.dataset.bill = bill ?? '';
    box.dataset.replaces = replaces ?? 0;
    box.addEventListener('change', updateSuggestionTotal);

    const label = document.createElement('label');
    label.className = 'form-check-label d-flex justify-content-between gap-2';
    label.htmlFor = box.id;
    const nameEl = document.createElement('span');
    nameEl.textContent = name;
    const amountEl = document.createElement('span');
    amountEl.className = 'font-monospace text-nowrap';
    amountEl.textContent = formatDisplay(Number(amount));
    label.append(nameEl, amountEl);

    const detail = document.createElement('div');
    detail.className = 'small text-muted';
    detail.textContent = sentence;

    row.append(box, label, detail);
    return row;
}

// What the line will read once the ticked rows are added. An un-itemized
// line's typed figure is replaced by its items, so only an already-itemized
// line's amount carries over.
function updateSuggestionTotal() {
    const row = rowFor(itemizingCategory);
    const existing = row?.dataset.itemized === '1' ? Number(row.dataset.amount || 0) : 0;
    const ticked = [...document.querySelectorAll('#itemSuggestionList .item-suggestion:checked')];
    const adding = ticked.reduce((sum, el) => sum + Number(el.dataset.amount) - Number(el.dataset.replaces), 0);

    document.getElementById('itemSuggestionTotal').textContent = formatDisplay(existing + adding);
    document.getElementById('addSuggestedBtn').disabled = ticked.length === 0;
}

suggestItemsBtn?.addEventListener('click', async () => {
    const category = itemizingCategory;
    suggestItemsBtn.disabled = true;
    try {
        const data = await apiFetch(`/budget/${year}/categories/${category}/items/suggestions`);
        // The popup may have been pointed at another line while this was out.
        if (category !== itemizingCategory) return;
        showItemizeError(false);

        const list = document.getElementById('itemSuggestionList');
        list.innerHTML = '';
        const rows = data.charges.map((charge) => ({
            name: charge.name,
            amount: charge.amount,
            note: charge.note,
            // A bill's sentence says its own; the ledger's is one line and bare.
            sentence: charge.bill_id ? charge.sentence
                : (charge.already_itemized ? `${charge.sentence}. Already an item.` : `${charge.sentence}.`),
            bill: charge.bill_id,
            replaces: charge.replaces,
            // Ticked only where the ledger shows it still running and the line
            // does not already list it. A charge with none since is shown, and
            // left for the reader to decide.
            checked: ! charge.lapsed && ! charge.already_itemized,
        }));
        if (data.available && Number(data.remainder) > 0) {
            rows.push({
                name: 'Everything else',
                amount: data.remainder,
                note: 'The rest of this line once its repeating charges were listed.',
                sentence: 'The rest of this line\'s current figure, so adding these does not change its total.',
                checked: true,
            });
        }
        rows.forEach((row, index) => list.appendChild(buildSuggestionRow(row, index)));

        document.getElementById('itemSuggestionsNote').textContent = data.available
            ? 'Amounts are a year of each charge. Nothing is added until you choose.'
            : data.reason;
        document.getElementById('itemSuggestionTotalRow').classList.toggle('d-none', ! data.available);
        document.getElementById('addSuggestedBtn').classList.toggle('d-none', ! data.available);
        document.getElementById('itemSuggestions').classList.remove('d-none');
        updateSuggestionTotal();
    } catch (err) {
        showItemizeError(true, err.message);
    } finally {
        suggestItemsBtn.disabled = false;
    }
});

document.getElementById('addSuggestedBtn')?.addEventListener('click', async (e) => {
    const items = [...document.querySelectorAll('#itemSuggestionList .item-suggestion:checked')]
        .map((el) => ({
            name: el.dataset.name, amount: el.dataset.amount, note: el.dataset.note || null, bill_id: el.dataset.bill || null,
        }));
    if (items.length === 0) return;

    // Held now: an event's currentTarget is null once its dispatch is over.
    const button = e.currentTarget;
    button.disabled = true;
    itemCells.indicator.begin();
    let failed = false;
    try {
        const data = await apiFetch(`/budget/${year}/categories/${itemizingCategory}/items/batch`, {
            method: 'POST', body: { items },
        });
        // The one repaint path, then the list itself from the server's answer.
        applyBudgetResponse(data);
        renderItems(data.items);
        clearSuggestions();
        showItemizeError(false);
    } catch (err) {
        failed = true;
        showItemizeError(true, err.message);
    } finally {
        itemCells.indicator.end({ failed });
        button.disabled = false;
    }
});

async function openItemizeModal(row) {
    clearSuggestions();
    itemizingCategory = Number(row.dataset.catid);
    document.getElementById('itemizeTitle').textContent = `${row.dataset.name} — ${year}`;
    document.getElementById('itemizeTotal').textContent =
        formatDisplay(Number(row.dataset.amount || 0));
    document.getElementById('removeItemizationBtn').classList.toggle('invisible', row.dataset.itemized !== '1');
    showItemizeError(false);
    // Cleared, not rendered: rendering a draft now would prefill it with the
    // whole amount for a category whose items simply haven't arrived yet.
    document.getElementById('itemList').innerHTML = '';
    bootstrap.Modal.getOrCreateInstance(document.getElementById('itemizeModal')).show();
    try {
        const data = await apiFetch(`/budget/${year}/categories/${itemizingCategory}/items`);
        renderItems(data.items);
    } catch (err) {
        showItemizeError(true, err.message);
    }
}

document.getElementById('itemizeModal').addEventListener('hidden.bs.modal', () => {
    itemizingCategory = null;
});

// --- Note popup ---
let notingCategory = null;
let savedNote = null;

/** @returns {Promise<boolean>} whether the note reached the server. */
async function saveNote(note) {
    if (note === savedNote) return true; // blur after the debounce already saved
    savedNote = note;
    itemCells.indicator.begin();
    let failed = false;
    try {
        applyBudgetResponse(await apiFetch(`/budget/${year}/categories/${notingCategory}`, {
            method: 'PUT', body: { note },
        }));
        document.getElementById('noteError').classList.add('d-none');
        document.getElementById('clearNoteBtn').classList.toggle('invisible', ! note);
    } catch (e) {
        failed = true;
        document.getElementById('noteError').textContent = e.message || 'Could not save the note.';
        document.getElementById('noteError').classList.remove('d-none');
    } finally {
        itemCells.indicator.end({ failed });
    }

    return ! failed;
}

const noteText = document.getElementById('noteText');
const debouncedNote = window.debounce(() => saveNote(noteText.value.trim() || null), 800);
noteText.addEventListener('input', debouncedNote);
noteText.addEventListener('blur', () => saveNote(noteText.value.trim() || null));

document.getElementById('clearNoteBtn').addEventListener('click', async () => {
    noteText.value = '';
    // The textarea's blur fires as the modal closes; saveNote's savedNote guard
    // makes that a no-op rather than a second request.
    if (await saveNote(null)) {
        bootstrap.Modal.getInstance(document.getElementById('noteModal')).hide();
    }
});

function openNoteModal(row) {
    notingCategory = Number(row.dataset.catid);
    document.getElementById('noteTitle').textContent = `Note — ${row.dataset.name}`;
    noteText.value = row.dataset.note ?? '';
    savedNote = noteText.value.trim() || null;
    document.getElementById('noteError').classList.add('d-none');
    document.getElementById('clearNoteBtn').classList.toggle('invisible', ! noteText.value);
    bootstrap.Modal.getOrCreateInstance(document.getElementById('noteModal')).show();
}

// --- Edit Categories mode ---
// (categoryTable and its toolbar always render, empty or not: this mode is how
// a user with no categories creates their first. The `if` below is belt and
// braces for a future page that leaves the table out.)
const categoryTable = document.getElementById('categoryTable');

if (categoryTable) {
// --- Previous Year / Notes column fit ---
// Previous Year and the note now share one column when both view prefs are on
// (see app.scss) — Previous Year keeps a fixed slot flush right, the note fills
// whatever's left. Whether that's enough to say anything is a pixel question no
// selector can answer, so it's measured here and carried back as the
// .note-no-room class, which is what falls the note back to its hover icon.
//
// The note's own flex item already grows to fill whatever room the row has
// (flex: 1 1 auto), regardless of its own text, so the cheapest way to ask "is
// there room" is to briefly let it size as if shown and read the box the
// browser actually gave it — no need to duplicate the column's padding/gap here
// and keep it in step with the CSS by hand. The tightest row (the one whose
// Previous Year figure is widest) sets the answer for the whole column, since
// every row shares the same column width.
const NOTE_MIN_WIDTH = 100; // ~3 short words at the note's 0.75rem font size

function updateNoteFit() {
    if (!categoryTable.classList.contains('show-prev-year') || !categoryTable.classList.contains('show-notes')) return;

    categoryTable.classList.remove('note-no-room');
    const widths = [...categoryTable.querySelectorAll('.category-row .note-preview')].map((el) => el.offsetWidth);
    const minWidth = Math.min(...widths);
    if (!Number.isFinite(minWidth) || minWidth === 0) return; // below lg — the column isn't rendered at all

    categoryTable.classList.toggle('note-no-room', minWidth < NOTE_MIN_WIDTH);
}

updateNoteFit();
new ResizeObserver(updateNoteFit).observe(categoryTable);

for (const id of ['viewPref_show-prev-year', 'viewPref_show-notes']) {
    document.getElementById(id)?.addEventListener('change', () => requestAnimationFrame(updateNoteFit));
}

// --- View dropdown: gray out options the screen is too narrow to show ---
// Previous Year and Notes only take visible effect at lg and up (.detail-col in
// app.scss); below that a switch here would save a preference that does nothing
// on screen, which reads as broken. Matches media-breakpoint-up(lg) — if that
// ever moves, this has to move with it, same duplication nav.js accepts for its
// own breakpoint match.
const DETAIL_COL_VISIBLE = window.matchMedia('(min-width: 992px)');

function applyNarrowGate() {
    const narrow = !DETAIL_COL_VISIBLE.matches;
    for (const input of document.querySelectorAll('[data-narrow-gated]')) {
        const wrap = input.closest('.form-check');
        input.disabled = narrow;
        // The two share one slot: the hint says what the toggle shows, the note
        // says why it currently can't — never both, and the note wins, since
        // "too narrow" is the more urgent thing to say. A toggle with no hint
        // (Display notes) just shows nothing in the wide state.
        wrap?.querySelector('[data-narrow-hint]')?.classList.toggle('d-none', narrow);
        wrap?.querySelector('[data-narrow-note]')?.classList.toggle('d-none', !narrow);
    }
}

applyNarrowGate();
DETAIL_COL_VISIBLE.addEventListener('change', applyNarrowGate);

const editCategoriesBtn = document.getElementById('editCategoriesBtn');
const resetBudgetBtn = document.getElementById('resetBudgetBtn');

// Categories aren't year-scoped, so nothing in Edit Categories mode reads `year`.
// The year nav is swapped out for a plain "Edit Categories" heading while editing.
const yearNavTitle = document.getElementById('yearNavTitle');
const prevYearBtn = document.getElementById('prevYear');
const nextYearBtn = document.getElementById('nextYear');
// innerHTML, not textContent: the title carries the year picker's dropdown, and
// restoring it as text would leave the year unclickable for the rest of the visit.
const originalYearNavTitle = yearNavTitle.innerHTML;

let newGroupTargetTbody = null;

// Group membership is always derived from DOM position (nearest preceding
// .group-header row), never stored on the row itself — a drag only moves the
// row, it never updates a "which group am I in" attribute, so anything that
// trusted such an attribute would go stale the instant a drag happened.
function currentGroupOf(row) {
    let el = row.previousElementSibling;
    while (el) {
        if (el.classList.contains('group-header')) return el.dataset.groupName;
        el = el.previousElementSibling;
    }
    return null;
}

// Exact (not case-insensitive) match against currently-rendered group headers,
// including dangling empty ones — landing on a dangling group's exact name
// "revives" it with no special-case code needed. Falls back to the correct
// alphabetical slot among existing headers for a brand-new group name.
function findInsertionAnchor(tbody, groupName) {
    const groups = walkSection(tbody);
    const existing = groups.find((g) => g.groupName === groupName);
    if (existing) {
        const after = existing.rows.length ? existing.rows[existing.rows.length - 1] : existing.headerEl;
        return { existingHeader: true, insertBefore: after.nextElementSibling };
    }
    const next = groups.find((g) => g.groupName.localeCompare(groupName) > 0);
    return { existingHeader: false, insertBefore: next ? next.headerEl : tbody.querySelector('.cash-flow-total') };
}

function placeNewCategory(tbody, groupName, categoryId, categoryRowHtml, groupHeaderHtml) {
    const anchor = findInsertionAnchor(tbody, groupName);
    if (!anchor.existingHeader) anchor.insertBefore.insertAdjacentHTML('beforebegin', groupHeaderHtml);
    anchor.insertBefore.insertAdjacentHTML('beforebegin', categoryRowHtml);
    const newRow = tbody.querySelector(`[data-catid="${categoryId}"]`);
    attachAmountCell(newRow);
    if (categoryTable.classList.contains('editing')) {
        newRow?.classList.add('show');
        const input = newRow?.querySelector('.budget-amount');
        if (input) input.disabled = true;
    }
    recomputeGroupTotals(tbody);
    recomputeBudgetRemaining();
    refreshEmptyGroupState();
}

function moveCategoryRow(row, newGroupName, groupHeaderHtml) {
    const tbody = row.closest('tbody');
    const anchor = findInsertionAnchor(tbody, newGroupName);
    if (!anchor.existingHeader) anchor.insertBefore.insertAdjacentHTML('beforebegin', groupHeaderHtml);
    anchor.insertBefore.parentNode.insertBefore(row, anchor.insertBefore);
    persistOrder(tbody);
}

// Every write Edit Categories mode makes reports through the amount cells' own
// "Saving… / All changes saved" toast. The mode ends in a big green Done, which
// reads as the moment a draft gets committed; these writes are already live
// when they land, and the toast is what says so. Borrowed rather than a second
// indicator so the page keeps one toast (the amount cells are disabled while
// editing anyway), and refcounted, so a regroup's nested persistOrder still
// ends in a single message.
const categorySaves = amountCells.indicator;

async function persistOrder(tbody) {
    recomputeGroupTotals(tbody);
    recomputeBudgetRemaining();
    // Synchronously, before the await: covers drag onEnd, sortGroup, and a
    // regroup from the Edit Category modal in one place.
    refreshEmptyGroupState();
    const groups = walkSection(tbody)
        .filter((g) => g.rows.length > 0) // dangling groups contribute nothing to persist
        .map((g) => ({ group_name: g.groupName, category_ids: g.rows.map((r) => Number(r.dataset.catid)) }));
    categorySaves.begin();
    try {
        await apiFetch('{{ route('categories.order') }}', {
            method: 'PUT', body: { cash_flow: Number(tbody.dataset.cashFlow), groups },
        });
        categorySaves.end({ failed: false });
    } catch {
        categorySaves.end({ failed: true });
        window.location.reload();
    }
}

// Re-alphabetizes one group in place. The group's rows are contiguous, so the
// element following its last row is a stable anchor to reinsert them before —
// it is either the next group's header or the section's total row.
function sortGroup(headerEl) {
    const tbody = headerEl.closest('tbody');
    const group = walkSection(tbody).find((g) => g.headerEl === headerEl);
    if (!group || group.rows.length <= 1) return;
    const anchor = group.rows[group.rows.length - 1].nextElementSibling;
    const sorted = [...group.rows].sort((a, b) => a.dataset.name.localeCompare(b.dataset.name));
    for (const row of sorted) tbody.insertBefore(row, anchor);
    persistOrder(tbody);
}

// Built with createElement/textContent rather than an HTML string: the group
// name is raw user input (same reasoning as the rename patch further down).
// Nothing here derives an id or class from the name — a name is unique only
// within a cash flow, so two sections holding an "Other" would collide; group
// lookups elsewhere (walkSection, findInsertionAnchor) match on data-group-name
// plus the enclosing tbody's cash flow instead.
function buildGroupHeaderRow(groupName) {
    const tr = document.createElement('tr');
    tr.className = 'table-secondary group-header';
    tr.setAttribute('role', 'button');
    tr.dataset.groupName = groupName;

    const th = document.createElement('th');
    th.scope = 'row';
    th.textContent = groupName;
    tr.appendChild(th);

    // Matches _group-header.blade.php's empty optional column, so a group built
    // here is the same shape as one the server rendered.
    tr.appendChild(Object.assign(document.createElement('td'), { className: 'detail-col' }));

    const td = document.createElement('td');
    td.className = 'text-end';

    const sortBtn = document.createElement('button');
    sortBtn.type = 'button';
    sortBtn.className = 'btn btn-sm btn-outline-secondary sort-group-btn me-1';
    sortBtn.title = `Sort ${groupName} alphabetically`;
    sortBtn.textContent = 'Sort';
    td.appendChild(sortBtn);

    const addBtn = document.createElement('button');
    addBtn.type = 'button';
    addBtn.className = 'btn btn-sm btn-outline-primary add-category-btn me-2';
    addBtn.title = `Add category to ${groupName}`;
    addBtn.textContent = '+ Category';
    td.appendChild(addBtn);

    const total = document.createElement('span');
    total.className = 'group-total-amount';
    total.textContent = window.formatMoney(0);
    td.appendChild(total);

    tr.appendChild(td);
    return tr;
}

// The drop zone that makes an empty group reachable by drag. SortableJS only
// inserts relative to elements matching its `draggable` selector, so a group
// with no .category-row inside it has no insertion point at all — hovering its
// header resolves to the whole <tbody> and lands the row at the section's
// start/end instead. Hence the .category-row class here; .group-placeholder
// excludes it everywhere group membership is derived. No .drag-handle, so
// Sortable's handle option already stops it being dragged itself.
function buildGroupPlaceholderRow() {
    const tr = document.createElement('tr');
    tr.className = 'category-row group-placeholder';
    const td = document.createElement('td');
    // 3, matching the table's widest row — the optional column may be showing.
    td.colSpan = 3;
    td.className = 'text-center text-muted fst-italic small';
    td.textContent = 'Drag a category here, or use “+ Category”.';
    tr.appendChild(td);
    return tr;
}

// Single entry point for everything that depends on which groups are empty:
// the per-group drop zones and the "these won't be saved" banner. Called after
// every operation that can empty or fill a group, and on both edit-mode edges.
function refreshEmptyGroupState() {
    const editing = categoryTable.classList.contains('editing');
    const emptyNames = [];

    categoryTable.querySelectorAll('tbody[data-cash-flow]').forEach((tbody) => {
        for (const group of walkSection(tbody)) {
            if (editing && group.rows.length === 0) {
                emptyNames.push(group.groupName);
                // Keep exactly one, directly under the header: a drop can land a
                // row above the existing placeholder, and leaving strays behind
                // would give the group two drop zones.
                if (group.placeholders.length === 0) {
                    group.headerEl.after(buildGroupPlaceholderRow());
                } else {
                    group.headerEl.after(group.placeholders[0]);
                    group.placeholders.slice(1).forEach((el) => el.remove());
                }
            } else {
                group.placeholders.forEach((el) => el.remove());
            }
        }
    });

    const notice = document.getElementById('emptyGroupNotice');
    notice.classList.toggle('d-none', emptyNames.length === 0);
    if (emptyNames.length) {
        // Assembled from nodes rather than innerHTML — the names are raw user
        // input, and they need <strong> around them, so a plain textContent
        // assignment is not enough on its own.
        notice.replaceChildren('Empty groups will be removed: ');
        emptyNames.forEach((name, i) => {
            if (i) notice.append(', ');
            const strong = document.createElement('strong');
            strong.textContent = name;
            notice.append(strong);
        });
        notice.append(emptyNames.length === 1
            ? '. Add a category to keep it.'
            : '. Add a category to each to keep them.');
    }
}

// Drops the headers of groups that were never persisted (an empty group sends
// nothing to the server), so leaving edit mode matches what was actually saved
// instead of waiting for the next page load. Run after refreshEmptyGroupState()
// has already torn the placeholders down.
function pruneEmptyGroups() {
    categoryTable.querySelectorAll('tbody[data-cash-flow]').forEach((tbody) => {
        for (const group of walkSection(tbody)) {
            if (group.rows.length === 0) group.headerEl.remove();
        }
    });
}

function openNewGroupModal(tbody) {
    newGroupTargetTbody = tbody;
    document.getElementById('newGroupModalTitle').textContent =
        `New Group — ${tbody.querySelector('.cash-flow-heading h3').textContent.trim()}`;
    document.getElementById('newGroupForm').reset();
    document.getElementById('newGroupError').classList.add('d-none');
    bootstrap.Modal.getOrCreateInstance(document.getElementById('newGroupModal')).show();
}

function openNewCategoryModal(groupName, cashFlow) {
    document.getElementById('newCategoryForm').reset();
    document.getElementById('newCategoryModalTitle').textContent = 'New Category';
    document.getElementById('newCategoryContextGroup').textContent = groupName;
    document.getElementById('newCategoryContextCashFlow').textContent = cashFlowLabel(cashFlow);
    document.getElementById('newCategoryGroup').value = groupName;
    document.getElementById('newCategoryCashFlow').value = cashFlow;
    window.clearFormErrors(document.getElementById('newCategoryForm'));
    bootstrap.Modal.getOrCreateInstance(document.getElementById('newCategoryModal')).show();
}

document.getElementById('newGroupForm').addEventListener('submit', (e) => {
    e.preventDefault();
    const tbody = newGroupTargetTbody;
    if (!tbody) return;
    const errorEl = document.getElementById('newGroupError');
    const name = document.getElementById('newGroupName').value.trim();
    const fail = (message) => {
        errorEl.textContent = message;
        errorEl.classList.remove('d-none');
    };
    errorEl.classList.add('d-none');
    if (!name) return fail('Enter a group name.');
    // Exact match, same as findInsertionAnchor — and it also catches groups that
    // are currently dangling (empty), which the user can just reuse instead.
    if (walkSection(tbody).some((g) => g.groupName === name)) {
        return fail(`This section already has a group named “${name}”.`);
    }
    const anchor = findInsertionAnchor(tbody, name);
    anchor.insertBefore.parentNode.insertBefore(buildGroupHeaderRow(name), anchor.insertBefore);
    refreshEmptyGroupState();
    bootstrap.Modal.getInstance(document.getElementById('newGroupModal')).hide();
});

// --- Edit Group modal ---
let editingGroupHeader = null;

function openEditGroupModal(headerEl) {
    editingGroupHeader = headerEl;
    document.getElementById('editGroupModalTitle').textContent = `Edit Group — ${headerEl.dataset.groupName}`;
    document.getElementById('editGroupName').value = headerEl.dataset.groupName;
    document.getElementById('editGroupError').classList.add('d-none');
    bootstrap.Modal.getOrCreateInstance(document.getElementById('editGroupModal')).show();
}

// The name is baked into the header's text, dataset and both button titles, so
// the header is rebuilt rather than patched in four places.
function renameGroupInDom(headerEl, newName) {
    const tbody = headerEl.closest('tbody');
    const group = walkSection(tbody).find((g) => g.headerEl === headerEl);
    if (!group) return;

    // The whole group moves as one contiguous block: header, drop-zone
    // placeholder, rows — everything up to the next header or the section total.
    const block = [headerEl];
    for (let el = headerEl.nextElementSibling;
        el && !el.classList.contains('group-header') && !el.classList.contains('cash-flow-total');
        el = el.nextElementSibling) {
        block.push(el);
    }

    // Groups render alphabetically (Category::scopeOrdered), so the block lands
    // where the next page load would put it. Resolved before the header is
    // swapped out, and against the *other* groups, so the group's own new name
    // can't anchor it to itself.
    const others = walkSection(tbody).filter((g) => g.headerEl !== headerEl);
    const next = others.find((g) => g.groupName.localeCompare(newName) > 0);
    const anchor = next ? next.headerEl : tbody.querySelector('.cash-flow-total');

    const newHeader = buildGroupHeaderRow(newName);
    headerEl.replaceWith(newHeader);
    block[0] = newHeader;

    // The rows themselves need no patching: nothing on them names their group.
    for (const el of block) tbody.insertBefore(el, anchor);

    recomputeGroupTotals(tbody); // the rebuilt header rendered its total as $0.00
    recomputeBudgetRemaining();
    refreshEmptyGroupState(); // the empty-group banner quotes group names
}

document.getElementById('editGroupForm').addEventListener('submit', async (e) => {
    e.preventDefault();
    const headerEl = editingGroupHeader;
    if (!headerEl) return;
    const tbody = headerEl.closest('tbody');
    const oldName = headerEl.dataset.groupName;
    const button = e.target.querySelector('button[type="submit"]');
    const errorEl = document.getElementById('editGroupError');
    const modal = bootstrap.Modal.getInstance(document.getElementById('editGroupModal'));
    const fail = (message) => {
        errorEl.textContent = message;
        errorEl.classList.remove('d-none');
    };
    errorEl.classList.add('d-none');

    const name = document.getElementById('editGroupName').value.trim();
    if (!name) return fail('Enter a group name.');
    if (name === oldName) return modal.hide();

    const groups = walkSection(tbody);
    // Exact match, same as the New Group modal. The client check stays even now
    // that apiFetch carries the server's message: an empty group has nothing on
    // the server to collide with, so only this one catches that case.
    if (groups.some((g) => g.groupName === name && g.headerEl !== headerEl)) {
        return fail(`This section already has a group named “${name}”.`);
    }

    // An empty group exists only in the browser (persistOrder skips it), so
    // renaming one has nothing to send.
    if (groups.find((g) => g.headerEl === headerEl)?.rows.length !== 0) {
        button.disabled = true;
        categorySaves.begin();
        let failed = false;
        try {
            await apiFetch('{{ route('categories.group.rename') }}', {
                method: 'PUT',
                body: { cash_flow: Number(tbody.dataset.cashFlow), group_name: oldName, new_name: name },
            });
        } catch (err) {
            failed = true;
            return fail(err.message || 'Could not rename the group.');
        } finally {
            categorySaves.end({ failed });
            button.disabled = false;
        }
    }

    renameGroupInDom(headerEl, name);
    modal.hide();
});

const sortables = [];
categoryTable.querySelectorAll('tbody[data-cash-flow]').forEach((tbody) => {
    sortables.push(new Sortable(tbody, {
        handle: '.drag-handle',
        draggable: '.category-row',
        ghostClass: 'sortable-ghost',
        disabled: true,
        onEnd: () => persistOrder(tbody),
    }));
});

// Expand or collapse every group in one section. A no-op while editing (the mode
// shows every row itself) and with groups hidden (there is nothing to collapse
// into) — both states are advertised by .section-toggle's cursor.
function toggleSection(tbody) {
    if (categoryTable.classList.contains('editing')) return;
    if (! categoryTable.classList.contains('show-groups')) return;

    // walkSection, not a querySelectorAll: it is the one place that keeps
    // .group-placeholder rows — which also carry .category-row — out.
    const rows = walkSection(tbody).flatMap((group) => group.rows);
    const expand = rows.some((row) => ! row.classList.contains('show'));

    for (const row of rows) {
        bootstrap.Collapse.getOrCreateInstance(row, { toggle: false })[expand ? 'show' : 'hide']();
    }
}

// Keyboard parity for the two spans that act as buttons.
categoryTable.addEventListener('keydown', (e) => {
    if (e.key !== 'Enter' && e.key !== ' ') return;
    const span = e.target.closest('.section-toggle, .note-preview');
    if (!span) return;
    e.preventDefault();
    span.click();
});

function setEditingVisibility(editing) {
    categoryTable.querySelectorAll('.collapse, .collapsing').forEach((el) => {
        const group = bootstrap.Collapse.getOrCreateInstance(el, { toggle: false });
        if (!el.classList.contains('collapsing')) {
            group[editing ? 'show' : 'hide']();
            return;
        }

        // Bootstrap ignores a reversal while animating. Follow the latest mode
        // once the pending transition finishes, even after several quick clicks.
        const sync = () => {
            el.removeEventListener('shown.bs.collapse', sync);
            el.removeEventListener('hidden.bs.collapse', sync);
            group[categoryTable.classList.contains('editing') ? 'show' : 'hide']();
        };
        el.addEventListener('shown.bs.collapse', sync);
        el.addEventListener('hidden.bs.collapse', sync);
    });
}

// Remembered across the mode so Done can restore it; see setEditMode.
let groupsHiddenBeforeEditing = false;

function setEditMode(editing) {
    categoryTable.classList.toggle('editing', editing);
    editCategoriesBtn.textContent = editing ? 'Done' : 'Edit Categories';
    // While editing, Done takes over the whole toolbar in solid green: it is the
    // only way out of the mode, and everything else on this bar acts on the year
    // being displayed, which the mode has just navigated away from.
    editCategoriesBtn.classList.toggle('btn-outline-secondary', !editing);
    editCategoriesBtn.classList.toggle('btn-success', editing);
    editCategoriesBtn.classList.toggle('w-100', editing);
    resetBudgetBtn?.classList.toggle('d-none', editing);
    // Same reason as Reset Budget: the amount unit describes the year's figures,
    // which this mode has both navigated away from and disabled.
    document.getElementById('amountDisplayControl')?.classList.toggle('d-none', editing);
    document.getElementById('viewOptions')?.classList.toggle('d-none', editing);
    // Same again: the figure describes the year's amounts, which this mode has
    // navigated away from and disabled. Only the chip — the Summary section at
    // the foot stays, because adding, moving and deleting categories is what
    // this mode is *for* and every one of those paths recomputes it.
    document.getElementById('budgetRemainingChip')?.classList.toggle('d-none', editing);

    // Groups come back for the duration of the mode whether or not the user has
    // them off: the headers carry Sort and + Category, host the rename modal, and
    // are the drop targets a drag between groups needs. The preference itself is
    // untouched — this only borrows the class, and Done puts it back.
    if (editing) {
        groupsHiddenBeforeEditing = ! categoryTable.classList.contains('show-groups');
        categoryTable.classList.add('show-groups');
    } else if (groupsHiddenBeforeEditing) {
        categoryTable.classList.remove('show-groups');
    }
    if (editing) {
        yearNavTitle.textContent = 'Edit Categories';
    } else {
        yearNavTitle.innerHTML = originalYearNavTitle;
    }
    prevYearBtn?.classList.toggle('d-none', editing);
    nextYearBtn?.classList.toggle('d-none', editing);
    sortables.forEach((s) => s.option('disabled', !editing));
    // Amounts belong to the displayed year, which this mode navigates away from,
    // and a text cursor inside a draggable row is a trap either way.
    categoryTable.querySelectorAll('.budget-amount').forEach((input) => { input.disabled = editing; });
    setEditingVisibility(editing);
    refreshEmptyGroupState(); // adds the drop zones + banner on, tears both down on off
    if (!editing) pruneEmptyGroups();

    // An empty table outside this mode is three headings over three $0.00 rows
    // with every affordance CSS-hidden — nothing to look at, so it stays hidden
    // until there is something in it. The prompt to go and make some is the
    // mirror image: pointless while the user is in here doing exactly that.
    if (!hasCategories) {
        categoryTable.classList.toggle('d-none', !editing);
        document.getElementById('noCategoriesNotice')?.classList.toggle('d-none', editing);
    }

    // Leaving the mode having built the first categories: the empty-state alert,
    // the missing Reset button and the suppressed create-year prompt are all
    // server-rendered from a page that no longer describes this user.
    if (!editing && !hasCategories && categoryTable.querySelector('.category-row')) {
        window.location.reload();
    }

    // A rename or a new category can change the name column's width, which is
    // what the detail column's own width rides on — re-measure rather than
    // leave the fallback icon stuck from before the edit.
    if (!editing) updateNoteFit();
}

editCategoriesBtn.addEventListener('click', () => {
    setEditMode(! categoryTable.classList.contains('editing'));
});

// Arriving from the Set up categories modal's "Build from scratch" — a real
// navigation when it was opened from the tracking worksheet, and a same-page
// hash change if anything reaches this page's own link without the click
// handler below. The hash is consumed so a reload doesn't re-enter the mode.
function enterEditModeFromHash() {
    if (window.location.hash !== '#edit-categories') return;
    history.replaceState(null, '', window.location.pathname + window.location.search);
    if (! categoryTable.classList.contains('editing')) setEditMode(true);
}

enterEditModeFromHash();
window.addEventListener('hashchange', enterEditModeFromHash);

// On the planner itself there is nowhere to navigate to: switch modes in place.
document.getElementById('setupFromScratch')?.addEventListener('click', (e) => {
    e.preventDefault();
    bootstrap.Modal.getInstance(document.getElementById('categorySetupModal'))?.hide();
    if (! categoryTable.classList.contains('editing')) setEditMode(true);
});

// Row-click routing: a group header still expands/collapses (outside editing
// mode) via our own Collapse calls (Bootstrap's collapse data-API is a
// document-level listener registered at app boot, so a page-specific listener
// can't reliably intercept it once the declarative attributes are removed — we
// drive bootstrap.Collapse directly instead). The amount is edited in the row
// itself now, so outside editing mode a click on the row does nothing except
// through one of the two icon buttons; while editing, a row opens the category
// modal and a group header opens the rename modal.
categoryTable.addEventListener('click', (e) => {
    if (e.target.closest('.drag-handle')) return;

    // Outside Edit Categories mode this is the only way into the modal; inside
    // it, the button is CSS-hidden and the row itself opens the same thing.
    const editBtn = e.target.closest('.edit-btn');
    if (editBtn) {
        openEditCategoryModal(editBtn.closest('.category-row'));
        return;
    }

    const noteBtn = e.target.closest('.note-btn');
    if (noteBtn) {
        openNoteModal(noteBtn.closest('.category-row'));
        return;
    }

    const itemizeBtn = e.target.closest('.itemize-btn');
    if (itemizeBtn) {
        openItemizeModal(itemizeBtn.closest('.category-row'));
        return;
    }

    // A locked amount can't be typed into, so clicking it means "show me why".
    const lockedAmount = e.target.closest('.budget-amount.derived');
    if (lockedAmount) {
        openItemizeModal(lockedAmount.closest('.category-row'));
        return;
    }

    if (e.target.closest('.budget-amount')) return;

    // Edit-mode controls are checked before the group-header collapse toggle
    // below, since two of the three live inside a group-header row.
    const notePreview = e.target.closest('.note-preview');
    if (notePreview) {
        openNoteModal(notePreview.closest('.category-row'));
        return;
    }

    const newGroupBtn = e.target.closest('.new-group-btn');
    if (newGroupBtn) {
        openNewGroupModal(newGroupBtn.closest('tbody'));
        return;
    }

    // Checked after + Group, which lives inside this row, and before the group
    // headers below. Expand-all/collapse-all for one section: "any collapsed →
    // expand" makes the first click always do the useful thing.
    const flowHeading = e.target.closest('.cash-flow-heading');
    if (flowHeading) {
        toggleSection(flowHeading.closest('tbody'));
        return;
    }

    const sortBtn = e.target.closest('.sort-group-btn');
    if (sortBtn) {
        sortGroup(sortBtn.closest('.group-header'));
        return;
    }

    const addBtn = e.target.closest('.add-category-btn');
    if (addBtn) {
        const groupHeader = addBtn.closest('.group-header');
        openNewCategoryModal(groupHeader.dataset.groupName, Number(groupHeader.closest('tbody').dataset.cashFlow));
        return;
    }

    const header = e.target.closest('.group-header');
    if (header) {
        if (categoryTable.classList.contains('editing')) {
            openEditGroupModal(header);
        } else {
            // This group's own rows, resolved structurally — a selector built from
            // the group's name would also hit an identically named group in
            // another section and collapse both at once. walkSection already
            // keeps placeholders out, and they carry no .collapse anyway.
            const group = walkSection(header.closest('tbody')).find((g) => g.headerEl === header);
            for (const row of group?.rows ?? []) {
                bootstrap.Collapse.getOrCreateInstance(row, { toggle: false }).toggle();
            }
        }
        return;
    }

    const row = e.target.closest('.category-row');
    // A placeholder matches .category-row but is not a category.
    if (!row || row.classList.contains('group-placeholder')) return;
    if (categoryTable.classList.contains('editing')) openEditCategoryModal(row);
});

// --- New Category modal (ported from categories/index.blade.php) ---
document.getElementById('newCategoryForm').addEventListener('submit', async (e) => {
    e.preventDefault();
    const form = e.target;
    const button = form.querySelector('button[type="submit"]');
    // Rejections land on the fields themselves — the server already names which
    // one and why (see applyFormErrors and the ApiError in api.js).
    window.clearFormErrors(form);
    const body = Object.fromEntries(new FormData(form).entries());
    button.disabled = true;
    categorySaves.begin();
    // Cleared once the request lands, not at the end of the block: the toast
    // speaks for the save, never for the repaint that follows it.
    let failed = true;
    try {
        const data = await apiFetch('{{ route('categories.store') }}', { method: 'POST', body });
        failed = false;
        const tbody = categoryTable.querySelector(`tbody[data-cash-flow="${data.cash_flow}"]`);
        placeNewCategory(tbody, data.group_name, data.id, data.category_row_html, data.group_header_html);
        bootstrap.Modal.getInstance(document.getElementById('newCategoryModal')).hide();
        form.reset();
    } catch (err) {
        window.applyFormErrors(form, err.errors ?? {}, err.message);
    } finally {
        categorySaves.end({ failed });
        button.disabled = false;
    }
});

// --- Edit Category modal (ported; group changes reuse moveCategoryRow) ---
let editingCategoryRow = null;

// Served from the enum rather than copied, so the modal's context line speaks
// whichever vocabulary the user picked in Settings → General.
const cashFlowLabels = @json(collect(\App\Enums\CashFlow::cases())
    ->mapWithKeys(fn ($flow) => [$flow->value => $flow->label()]));

function cashFlowLabel(value) {
    return cashFlowLabels[value] ?? '';
}

// Mirrors _category-row.blade.php's badge so an edited row repaints identically
// without a round trip; the labels/colors come from the enum, not a copy here.
const spendingStyles = @json(collect(\App\Enums\SpendingStyle::cases())
    ->mapWithKeys(fn ($style) => [$style->value => ['label' => $style->label(), 'color' => $style->color()]]));

function spendingStyleBadge(showAs) {
    const style = spendingStyles[showAs];
    if (!style) return null;
    const badge = document.createElement('span');
    badge.className = `badge rounded-pill text-bg-${style.color} category-type-badge ms-2`;
    badge.textContent = style.label;
    return badge;
}

// What each section's lines can be, from PayrollPart::for().
const payrollParts = @json(collect(\App\Enums\CashFlow::cases())
    ->mapWithKeys(fn ($flow) => [$flow->value => array_column(\App\Enums\PayrollPart::for($flow), 'value')]));

function syncPayrollField(row) {
    const allowed = payrollParts[row.dataset.cashflow] ?? [];
    const select = document.getElementById('editCategoryPayroll');
    document.getElementById('editCategoryPayrollRow').classList.toggle('d-none', allowed.length === 0);
    select.disabled = allowed.length === 0;
    for (const option of select.options) {
        option.hidden = option.disabled = option.value !== '' && !allowed.includes(option.value);
    }
    select.value = row.dataset.payroll ?? '';
}

function openEditCategoryModal(row) {
    editingCategoryRow = row;
    document.getElementById('editCategoryModalTitle').textContent = `Edit Category — ${row.dataset.name}`;
    document.getElementById('editCategoryName').value = row.dataset.name;
    const group = currentGroupOf(row) ?? '';
    document.getElementById('editCategoryGroup').value = group;
    document.getElementById('editCategoryContextGroup').textContent = group;
    document.getElementById('editCategoryContextCashFlow').textContent = cashFlowLabel(Number(row.dataset.cashflow));
    document.getElementById('editCategoryForm').querySelector(`input[name="show_as"][value="${row.dataset.showas}"]`).checked = true;
    document.getElementById('editCategoryIrregular').checked = row.dataset.irregular === '1';
    syncPayrollField(row);
    window.clearFormErrors(document.getElementById('editCategoryForm'));
    bootstrap.Modal.getOrCreateInstance(document.getElementById('editCategoryModal')).show();
}

document.getElementById('editCategoryForm').addEventListener('submit', async (e) => {
    e.preventDefault();
    const row = editingCategoryRow;
    if (!row) return;
    const form = e.target;
    const button = form.querySelector('button[type="submit"]');
    window.clearFormErrors(form);
    const body = Object.fromEntries(new FormData(form).entries());
    const previousGroup = currentGroupOf(row);
    button.disabled = true;
    categorySaves.begin();
    let failed = true; // see the New Category handler
    try {
        const data = await apiFetch(`/categories/${row.dataset.catid}`, { method: 'PUT', body });
        failed = false;
        row.dataset.name = body.name;
        row.dataset.showas = body.show_as;
        row.dataset.irregular = body.irregular;
        // Absent for an income line, whose field is disabled.
        row.dataset.payroll = body.payroll_part ?? '';
        recomputeBudgetRemaining();
        const nameCell = row.querySelector('td:first-child');
        nameCell.innerHTML = '<span class="name-flex"><span class="drag-handle" aria-hidden="true"></span></span>';
        const nameFlex = nameCell.querySelector('.name-flex');
        const nameSpan = document.createElement('span');
        nameSpan.className = 'category-name';
        nameSpan.title = body.name;
        nameSpan.textContent = body.name; // textContent, not innerHTML — body.name is unescaped user input
        nameFlex.append(nameSpan);
        const badge = spendingStyleBadge(body.show_as);
        if (badge) nameFlex.append(badge);
        nameRowControls(row);
        if (data.group_name !== previousGroup) {
            moveCategoryRow(row, data.group_name, data.group_header_html);
        }
        bootstrap.Modal.getInstance(document.getElementById('editCategoryModal')).hide();
    } catch (err) {
        window.applyFormErrors(form, err.errors ?? {}, err.message);
    } finally {
        categorySaves.end({ failed });
        button.disabled = false;
    }
});

// --- Delete a category ---
// The row being deleted, held from the moment Delete is clicked: the edit modal
// closes first, which clears nothing, but the confirm's own handlers must not
// depend on editingCategoryRow still pointing anywhere useful.
let deletingCategoryRow = null;

// Bootstrap has no stacked-modal support, so hand off: close the edit modal, and
// open the confirm once it has gone. The reset confirmation above is the page's
// other instance of this shape; both are deliberately one-directional, since
// hidden.bs.modal fires on cancel and confirm alike.
document.getElementById('deleteCategoryBtn').addEventListener('click', () => {
    deletingCategoryRow = editingCategoryRow;
    if (!deletingCategoryRow) return;
    const editModalEl = document.getElementById('editCategoryModal');
    editModalEl.addEventListener('hidden.bs.modal', openDeleteCategoryModal, { once: true });
    bootstrap.Modal.getInstance(editModalEl).hide();
});

async function openDeleteCategoryModal() {
    const row = deletingCategoryRow;
    const confirmBtn = document.getElementById('confirmDeleteCategoryBtn');
    const detail = document.getElementById('deleteCategoryDetail');
    const loading = document.getElementById('deleteCategoryLoading');
    const errorEl = document.getElementById('deleteCategoryError');

    document.getElementById('deleteCategoryName').textContent = row.dataset.name;
    // Nothing can be confirmed before its cost is on screen.
    confirmBtn.disabled = true;
    detail.classList.add('d-none');
    loading.classList.remove('d-none');
    errorEl.classList.add('d-none');
    bootstrap.Modal.getOrCreateInstance(document.getElementById('deleteCategoryModal')).show();

    try {
        renderDeletionImpact(await apiFetch(`/categories/${row.dataset.catid}/deletion-impact`));
        loading.classList.add('d-none');
        detail.classList.remove('d-none');
        confirmBtn.disabled = false;
    } catch (err) {
        loading.classList.add('d-none');
        errorEl.textContent = err.message || 'Could not check what this category holds.';
        errorEl.classList.remove('d-none');
    }
}

// Held between render and the picker's change event: what each line says happens
// to the transactions, the aliases and the widget depends on the replacement.
let currentImpact = null;

function paintDeletionImpact() {
    const impact = currentImpact;
    const list = document.getElementById('deleteCategoryImpact');
    const select = document.getElementById('deleteCategoryReplacement');
    const moving = ! document.getElementById('deleteCategoryReplacementWrap').classList.contains('d-none')
        && select.value !== '';
    const to = moving ? select.options[select.selectedIndex].textContent.split(' — ').pop() : null;

    list.replaceChildren();

    // Only what this category actually has — a list of zeroes reads as noise and
    // buries the line that matters. Every line states its fate, because "4 ledger
    // transactions" on its own does not tell the user what is about to happen.
    const lines = [
        [impact.budget_years, 'budgeted year', 'budgeted years', 'deleted'],
        [impact.tracked_months, 'tracking worksheet entry', 'tracking worksheet entries', 'deleted'],
        [impact.transactions, 'ledger transaction', 'ledger transactions',
            moving ? `moved to ${to}` : 'kept, but left uncategorized'],
        [impact.aliases, 'remembered import name', 'remembered import names',
            moving ? `now points at ${to}` : 'forgotten'],
        [impact.widgets, 'dashboard widget', 'dashboard widgets',
            moving ? `now shows ${to}` : 'left with nothing to show'],
        [impact.bills, 'bill', 'bills',
            moving ? `moved to ${to}` : 'kept, but left with no category'],
    ];

    for (const [count, singular, plural, fate] of lines) {
        if (!count) continue;
        const li = document.createElement('li');
        const strong = document.createElement('strong');
        strong.textContent = `${count} ${count === 1 ? singular : plural}`;
        li.append(strong, ` — ${fate}`);
        list.append(li);
    }

    if (!list.children.length) {
        const li = document.createElement('li');
        li.className = 'text-muted';
        li.textContent = 'Nothing is attached to this category yet.';
        list.append(li);
    }
}

document.getElementById('deleteCategoryReplacement').addEventListener('change', paintDeletionImpact);

function renderDeletionImpact(impact) {
    currentImpact = impact;

    const select = document.getElementById('deleteCategoryReplacement');
    select.replaceChildren();
    const leave = document.createElement('option');
    leave.value = '';
    leave.textContent = 'Nothing — leave them uncategorized';
    select.append(leave);
    for (const option of impact.replacements) {
        const el = document.createElement('option');
        el.value = option.id;
        // textContent, not innerHTML — these are user-authored names.
        el.textContent = `${option.group_name} — ${option.name}`;
        select.append(el);
    }

    // Nowhere to put anything: the picker would be a decision about nothing.
    // Shown even with no transactions when there are aliases or a widget to
    // rehome, since those follow the same choice.
    const nothingToRehome = impact.transactions === 0 && impact.aliases === 0 && impact.widgets === 0
        && impact.bills === 0;
    document.getElementById('deleteCategoryReplacementWrap')
        .classList.toggle('d-none', nothingToRehome || impact.replacements.length === 0);

    paintDeletionImpact();
}

document.getElementById('confirmDeleteCategoryBtn').addEventListener('click', async (e) => {
    const row = deletingCategoryRow;
    if (!row) return;
    const button = e.currentTarget;
    const errorEl = document.getElementById('deleteCategoryError');
    const wrap = document.getElementById('deleteCategoryReplacementWrap');
    const replacement = wrap.classList.contains('d-none')
        ? '' : document.getElementById('deleteCategoryReplacement').value;

    errorEl.classList.add('d-none');
    button.disabled = true;
    categorySaves.begin();
    let failed = true; // see the New Category handler
    try {
        const data = await apiFetch(`/categories/${row.dataset.catid}`, {
            method: 'DELETE',
            body: { replacement_category_id: replacement === '' ? null : Number(replacement) },
        });
        failed = false;

        // Deleting the last category: the empty-state alert, the setup modal and
        // the hasCategories const are all server-rendered from a page that no
        // longer describes this user. Reload before touching anything else.
        // The server's count, not a DOM check — a group placeholder row also
        // carries .category-row.
        if (data.categories_remaining === 0) {
            window.location.reload();
            return;
        }

        // closest() before remove(): once detached the row has no siblings to
        // walk, and the section is needed for both recomputes.
        const tbody = row.closest('tbody');
        row.remove();
        recomputeGroupTotals(tbody);
        recomputeCashFlowTotal(tbody);
        // A delete is the one edit that moves a section total, so it is the one
        // that most obviously moves the remaining figure too.
        recomputeBudgetRemaining();
        // Handles a group that just lost its last category: the header stays with
        // a drop placeholder under it and joins the "will be removed" banner, and
        // pruneEmptyGroups clears it on Done. Deliberately no persistOrder here —
        // it drops empty groups from its payload, so deleting a section's only
        // category would post an empty list and be rejected.
        refreshEmptyGroupState();
        // Reached from the row's pencil now as well as from Edit Categories mode,
        // and outside that mode nothing else ever calls this — a group left with
        // no rows would otherwise sit there as a bare header until the next load.
        if (! categoryTable.classList.contains('editing')) pruneEmptyGroups();

        deletingCategoryRow = null;
        editingCategoryRow = null;
        bootstrap.Modal.getInstance(document.getElementById('deleteCategoryModal')).hide();
    } catch (err) {
        errorEl.textContent = err.message || 'Could not delete the category.';
        errorEl.classList.remove('d-none');
    } finally {
        categorySaves.end({ failed });
        button.disabled = false;
    }
});
} // if (categoryTable)
// ?itemize={category id}: the Next-Year Planner report's "Itemize this line"
// lands here, so the popup opens on the line it was talking about. A row that
// is not on this page (deleted since, or another user's id) opens nothing.
const itemizeOnLoad = Number(new URLSearchParams(window.location.search).get('itemize'));
if (itemizeOnLoad) {
    const row = rowFor(itemizeOnLoad);
    if (row) openItemizeModal(row);
}
</script>
@endpush
