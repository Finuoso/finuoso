{{--
    Expects $category (Category) and $budget (?Budget, may be null — a category
    with no budget entry for the year yet). Shared by budget/index.blade.php's
    initial render and CategoryController::store()/update()'s JSON response, so
    both places render identical markup.

    The amount is edited inline (see money-cell.js). When the entry is itemized
    its amount is derived, so the input is locked and the itemize button becomes
    the padlock that leads to the popup where the items actually live.

    Zero renders as an **empty box** over a "0.00" placeholder, whether that zero
    is a stored $0 row or no row at all — the two are the same figure everywhere
    money is added up, so they must look the same. Blank means "not budgeted",
    the convention the tracking worksheet's untracked cells already use, and it
    is what lets a category be funded by typing rather than by overwriting. The
    row's data-amount stays the annual truth ("0.00") either way: every total on
    the page sums that attribute, never the field's text, so what the box shows
    can never move a figure.
--}}
@php($itemized = $budget && $budget->items_count > 0)
@php($amountValue = (float) ($budget?->amount ?? 0))
{{-- Falls back to Annual when the caller doesn't pass one (CategoryController's
     JSON responses only ever render this for a brand-new $budget = null row,
     where the amount is 0 either way, so the unit makes no visible difference). --}}
@php($amountDisplay = $amountDisplay ?? \App\Enums\BudgetAmountDisplay::Annual)
{{-- Same fallback as $amountDisplay: CategoryController renders this partial for
     a brand-new row, which has no prior year by definition. --}}
@php($prevAmount = $prevAmount ?? null)
{{-- What was actually tracked against that budget, and how it judges against
     it — see BudgetVarianceService::annualLevel(). Both null for the same
     reason $prevAmount can be: a brand-new row, or simply nothing tracked yet. --}}
@php($prevActual = $prevActual ?? null)
@php($prevLevel = $prevLevel ?? null)
{{-- No group-name class: group membership is derived from DOM position (the
     nearest preceding .group-header), which a drag keeps correct for free. --}}
{{-- has-note on the row as well as the button: the note preview column keys off
     the row, since it has to hide the button when it takes over from it. --}}
{{-- show on the setup's arrival only ($expanded), so the categories just chosen
     are visible; groups otherwise load collapsed, the page's default. --}}
<tr @class(['collapse', 'show' => $expanded ?? false, 'category-row', 'has-note' => filled($budget?->note)])
    data-catid="{{ $category->id }}"
    data-name="{{ $category->name }}"
    data-amount="{{ $budget?->amount ?? '0.00' }}"
    data-itemized="{{ $itemized ? 1 : 0 }}"
    data-note="{{ $budget?->note }}"
    data-cashflow="{{ $category->cash_flow->value }}"
    data-showas="{{ $category->show_as->value }}"
    data-irregular="{{ $category->irregular ? 1 : 0 }}"
    data-payroll="{{ $category->payroll_part?->value }}">
    {{-- The flex layout goes on the inner .name-flex span, never the <td> itself
         — see the detail-col comment in app.scss on why un-celling a <td> is the
         wrong move. .category-name (styled in app.scss — see its comment for why
         it's a line-clamp rather than Bootstrap's .text-truncate) is what lets
         the name truncate instead of wrapping, which on a phone makes the whole
         row taller since every other cell stays single-line and
         vertical-align: middle just centers them against the now-tall one.
         The badge is fixed-size and drops below sm, where a long name and the
         tag can no longer both fit without truncating the name past use. --}}
    <td class="ps-4"><span class="name-flex"><span class="drag-handle" aria-hidden="true"></span><span
            class="category-name" title="{{ $category->name }}">{{ $category->name }}</span><span
            class="badge rounded-pill text-bg-{{ $category->show_as->color() }} category-type-badge ms-2">{{ $category->show_as->label() }}</span></span></td>
    {{-- One optional column, two possible occupants, which now can share it — see
         the view-preference rule and app.scss. The row layout when both are on
         lives on the inner span rather than the <td> itself: a table cell has to
         stay `display: table-cell` to keep its place in the row, and overriding
         that to `flex` merges it with the next cell's own flex box into one
         anonymous cell instead of two side by side. --}}
    {{-- The label names whichever of the two figures actually renders: a
         category tracked but never budgeted, or budgeted but never tracked, is
         not the "Budget → Actual" pair the comparison implies. --}}
    @php($prevYearLabel = match (true) {
        $prevAmount !== null && $prevActual !== null => 'Budget → Actual',
        $prevActual !== null => 'Actual',
        default => 'Budget',
    })
    <td class="detail-col">
        <span class="detail-flex">
        {{-- The column carries no header of its own (this table has none at all —
             see the "Budget → Actual" hint under the View dropdown's Previous
             Year toggle instead), so the year is also named here on hover, in a
             label rather than a restated figure: the title is static
             server-rendered text and the Amounts toggle only reconverts the
             numbers, so a dollar amount baked into it would go stale the moment
             the unit is switched. --}}
        <span class="prev-year-value"
              @isset($year) title="{{ $year - 1 }} {{ $prevYearLabel }}" @endisset>
            {{-- data-prev-amount is the *annual* truth, like data-amount on the
                 row: the Amounts toggle reconverts from it rather than parsing
                 the text. --}}
            <span class="prev-year-budget" data-prev-amount="{{ $prevAmount ?? '' }}">
                @if ($prevAmount !== null)
                    <x-money :amount="$amountDisplay->fromStored((float) $prevAmount)" />
                @endif
            </span>
            {{-- The arrow only makes sense as a comparison between two figures —
                 an actual with no budget to its left renders alone, uncoloured
                 (annualLevel() already answers null with nothing to divide by). --}}
            @if ($prevAmount !== null && $prevActual !== null)
                <span class="prev-year-sep" aria-hidden="true">&rarr;</span>
            @endif
            @if ($prevActual !== null)
                {{-- Colored against the budget above it, per
                     BudgetVarianceService::annualLevel() — the same warn/alert
                     judgment the tracking worksheet colors a cell with, applied
                     to the whole prior year instead of one tracked month. --}}
                <span @class(['prev-year-actual',
                        'text-danger' => $prevLevel === 'alert',
                        'text-warning-emphasis' => $prevLevel === 'warn'])
                      data-prev-actual="{{ $prevActual }}">
                    <x-money :amount="$amountDisplay->fromStored((float) $prevActual)" />
                </span>
            @endif
        </span>
        <span class="note-preview" role="button" tabindex="0"
              aria-label="Note for {{ $category->name }}">{{ $budget?->note }}</span>
        </span>
    </td>
    <td class="budget-amount-cell">
        {{-- Inline SVG rather than glyphs: ✎/🔒 depend on font coverage and the
             padlock lands as a color emoji where it does exist. Both itemize
             icons are rendered and CSS picks one, so the locked/unlocked repaint
             is a class toggle instead of a markup swap. --}}
        {{-- Opens the same Edit Category modal that Edit Categories mode does, so
             renaming one category no longer costs a mode switch and a scroll back
             to find it. Hidden in that mode along with its siblings, where the
             whole row is already the affordance. --}}
        <button type="button" class="cell-icon-btn edit-btn"
                title="Edit {{ $category->name }}"
                aria-label="Edit {{ $category->name }}">
            <x-icon-pencil width="16" height="16" />
        </button>
        {{-- data-note-popover unconditionally: the module reads the note off the
             row and falls straight through to the click handler below when there
             is none, so adding a note stays one click. The note itself is never
             in `title` — Bootstrap would render it as the popover's header, and
             the popover is what shows it now. --}}
        <button type="button" data-note-popover
                @class(['cell-icon-btn', 'note-btn', 'has-note' => filled($budget?->note)])
                aria-expanded="false"
                aria-label="{{ filled($budget?->note) ? 'Show note for '.$category->name : 'Add a note to '.$category->name }}">
            <x-icon-notepad width="16" height="16" />
        </button>
        <button type="button" @class(['cell-icon-btn', 'itemize-btn', 'locked' => $itemized])
                title="{{ $itemized ? 'Calculated from items — click to edit them' : 'Break this amount into items' }}"
                aria-label="Itemize {{ $category->name }}">
            <x-icon-list class="icon-unlocked" width="16" height="16" />
            <x-icon-lock class="icon-locked" width="16" height="16" />
        </button>
        <input type="text" inputmode="decimal"
               @class(['form-control', 'currency-input', 'budget-amount', 'derived' => $itemized])
               data-catid="{{ $category->id }}"
               {{-- Bare "0.00", no currency symbol: .currency-input is a plain
                    right-aligned monospace field, so a "$0.00" placeholder would
                    not match the figures sitting above and below it. --}}
               value="{{ $amountValue === 0.0 ? '' : number_format($amountDisplay->fromStored($amountValue), 2, '.', '') }}"
               placeholder="0.00"
               @readonly($itemized)
               aria-label="{{ $category->name }} budget amount">
    </td>
</tr>
