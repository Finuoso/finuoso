{{--
    The month actions strip.

    Expects $year, $month, $monthMode, $months, $accountsEnabled, $filledMonths.

    It sits between the toolbar and the grid rather than in the toolbar, the
    ledger bulk-edit rule's reasoning: that row is already carrying the zoom
    control, the View menu and the CSV pair, and a selection's controls have no
    business bidding against them for width the grid wants. Inside .grid-stack,
    so it tracks the table's right edge exactly as the toolbar does.

    Two shapes, one partial. In the year view it is hidden until a month heading
    is clicked, and names the selection. In single-month mode there is nothing to
    select, so it is always shown, names the one month, and its buttons are live
    from the start — which is the whole of the difference the mode makes here.

    Selection is deliberately transient DOM state rather than a ViewPreference
    key: that registry is for how a page draws itself and follows a reader
    between browsers, and a selection made in a session that ended has no
    business surviving it. Same test the ledger's bulk mode fails.
--}}
<div class="tracking-months-bar" data-tracking-months
     data-year="{{ $year }}"
     @if ($monthMode) data-fixed-month="{{ $month }}" @endif
     @unless ($monthMode) hidden @endunless>
    <div class="tracking-months-selection">
        <span data-months-count aria-live="polite">
            @if ($monthMode)
                {{ \App\Support\MonthParam::label($month) }}
            @else
                Nothing selected
            @endif
        </span>
        @unless ($monthMode)
            <button type="button" class="btn btn-link btn-sm p-0" data-months-all>All</button>
            <button type="button" class="btn btn-link btn-sm p-0 d-none" data-months-none>None</button>
        @endunless
    </div>

    <div class="tracking-months-actions">
        @if ($accountsEnabled)
            <button type="button" class="btn btn-sm btn-outline-secondary"
                    data-months-open="#fillMonthsModal" @unless ($monthMode) disabled @endunless>
                Fill from ledger&hellip;
            </button>
        @endif
        {{-- Reads only the budget, so not gated on Accounts as the ledger fill is. --}}
        <button type="button" class="btn btn-sm btn-outline-secondary"
                data-months-open="#fillBudgetModal" @unless ($monthMode) disabled @endunless>
            Fill from budget&hellip;
        </button>
        {{-- Only once some month holds a figure: there is nothing to copy before. --}}
        @if ($filledMonths !== [])
            <button type="button" class="btn btn-sm btn-outline-secondary"
                    data-months-open="#copyMonthModal" @unless ($monthMode) disabled @endunless>
                Copy a month&hellip;
            </button>
        @endif
        <button type="button" class="btn btn-sm btn-outline-danger"
                data-months-open="#clearMonthsModal" @unless ($monthMode) disabled @endunless>
            Clear entries&hellip;
        </button>
    </div>
</div>
