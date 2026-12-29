@extends('layouts.app')

@section('title', 'Finuoso: Tracking Worksheet')

{{-- Thirteen columns want every pixel the screen has — see the wide-grid rule.
     Single-month mode needs far fewer, but the container is a property of the
     page rather than of a mode, and the x-grid-zoom control measures rather than guessing,
     so it hides itself once the grid fits. --}}
@section('main-class', 'container-fluid container-grid')

@section('content')
<x-year-nav :year="$year" :prev-year="$prevYear" :next-year="$nextYear" :max-year="$maxYear"
            :years="$navigableYears" route="tracking.index" />

@if ($monthMode)
    <x-month-nav :year="$year" :month="$month" :progress="$progress" :status="$monthStatus[$month]" />
@endif

{{-- Not while there are no categories: the categories notice below is the
     one thing to do, and a budget cannot exist before them. --}}
@unless ($budgetExists || $categories->isEmpty())
    {{-- Two different situations, and they used to share the alarming one's copy.
         A year holding tracking and no budget is now an ordinary, reachable state
         — it is what a backfill produces, and what deleting a year from
         /budget/manage produces deliberately — so telling someone who has just
         filled one in that they must go and do something else "first" is both
         wrong (the worksheet works fine without a budget) and discouraging at
         exactly the wrong moment. The variance tints are the only thing actually
         missing, so that is what the note names. --}}
    @if ($entries->isEmpty())
        {{-- Nothing tracked either. Once this was a yellow "please create a budget
             first", which the paragraph above says is wrong; now it is the
             sibling's soft note. A past year points at Add past years, the page
             for filling in a year that has gone by, rather than the planner. --}}
        <div class="alert alert-secondary text-center my-4" role="alert">
            {{ $year }} has no budget yet. You can track figures here anyway;
            @if ($year < App\Support\UserClock::today()->year)
                add a {{ $year }} budget to compare against it.
                <a href="{{ route('backfill.index') }}" class="alert-link text-nowrap">Add past years</a>
            @else
                <a href="{{ route('budget.index', ['year' => $year]) }}" class="alert-link">add a {{ $year }} budget</a>
                to compare against it.
            @endif
        </div>
    @else
        <div class="alert alert-secondary text-center my-4" role="alert">
            {{ $year }} has no budget, so there is nothing here to compare against and no cells
            are tinted. The figures are still counted everywhere years are totalled.
            <a class="text-nowrap" href="{{ route('budget.index', ['year' => $year]) }}" class="alert-link">Add a {{ $year }} budget</a>
            if you want the comparison.
        </div>
    @endif
@endunless

{{-- The CSV pair, rendered either side of the empty state. It has to sit *inside*
     .grid-stack when there is a grid, so the buttons track the table's right edge
     rather than the container's, and .grid-stack shrink-wraps — which would squeeze
     the empty state's alert to the width of two buttons. Hence the two calls rather
     than one above the @if. The zoom control appears only in the grid branch: with no
     table there is nothing for it to act on. --}}
@if ($categories->isEmpty())
    <div class="grid-toolbar">
        <a href="{{ route('tracking.export', $year) }}" class="btn btn-sm btn-outline-secondary">Export</a>
        <a href="{{ route('tracking.import.create', $year) }}" class="btn btn-sm btn-outline-secondary">Import&hellip;</a>
    </div>

    <div class="alert alert-info text-center mt-4">
        No categories exist yet — the worksheet's rows are your categories.
        <button type="button" class="btn btn-sm btn-primary ms-2"
                data-bs-toggle="modal" data-bs-target="#categorySetupModal">Set up categories</button>
    </div>
    <x-category-setup-modal />
@else
    {{-- A year with a budget and nothing tracked yet: one line on the three ways
         figures arrive. It clears itself with the first figure, so nothing is
         stored to dismiss it. A year with no budget has the note above instead,
         and the page shows one banner, never both. The import link is the help
         topic that routes to the right importer, not this page's Import…, which
         takes only the worksheet's own CSV. --}}
    @if ($budgetExists && $entries->isEmpty())
        <div class="alert alert-info text-center my-3" role="note" id="trackingStartHint">
            @if (\App\Support\CurrentUser::canConnectBank())
                Type what each category came to in a month,
                <a href="{{ route('help.show', 'bringing-data-in') }}" class="alert-link">import from another app or a spreadsheet</a>,
                or <a href="{{ route('accounts.index') }}" class="alert-link">connect a bank</a>.
            @else
                Type what each category came to in a month, or
                <a href="{{ route('help.show', 'bringing-data-in') }}" class="alert-link">import from another app or a spreadsheet</a>.
            @endif
        </div>
    @endif

    <div class="grid-stack">
        <div class="grid-toolbar">
            <x-grid-zoom class="me-auto" />

            {{-- One View dropdown rather than a button group and a loose switch, the
                 budget planner's pattern: the toolbar already carries the zoom control
                 and the CSV pair, and every future toggle is another row in here rather
                 than another control competing for the width the grid wants.

                 All of these reload rather than toggling a class: unlike the planner's
                 view toggles, these change which rows and columns the *server* renders,
                 and no class can express that. See the view-preference rule.

                 The mode is a radio pair rather than one switch because "Full year" and
                 "This month" name two views — a switch would have to be labeled for one
                 of them and mean the other when off. --}}
            <div class="dropdown" id="viewOptions">
                <button type="button" class="btn btn-sm btn-outline-secondary dropdown-toggle"
                        data-bs-toggle="dropdown" data-bs-auto-close="outside" aria-expanded="false">View</button>
                <ul class="dropdown-menu dropdown-menu-end p-2">
                    <li>
                        <div class="form-check mb-0 py-1 px-2 ps-5 text-nowrap">
                            <input class="form-check-input" type="radio" name="trackingMode" id="trackingModeYear"
                                   autocomplete="off" @checked(! $monthMode)
                                   data-view-pref="tracking.month_mode" data-view-pref-value="false" data-view-pref-reload>
                            <label class="form-check-label" for="trackingModeYear">Full year</label>
                        </div>
                    </li>
                    <li>
                        <div class="form-check mb-0 py-1 px-2 ps-5 text-nowrap">
                            <input class="form-check-input" type="radio" name="trackingMode" id="trackingModeMonth"
                                   autocomplete="off" @checked($monthMode)
                                   data-view-pref="tracking.month_mode" data-view-pref-value="true" data-view-pref-reload>
                            <label class="form-check-label" for="trackingModeMonth">This month</label>
                        </div>
                    </li>
                    <li><hr class="dropdown-divider"></li>
                    <li>
                        <div class="form-check form-switch mb-0 py-1 px-2 ps-5 text-nowrap">
                            <input class="form-check-input" type="checkbox" role="switch" id="trackingShowGroups"
                                   data-view-pref="tracking.show_groups" data-view-pref-reload @checked($showGroups)>
                            <label class="form-check-label" for="trackingShowGroups">Group headings</label>
                        </div>
                    </li>
                </ul>
            </div>

            <a href="{{ route('tracking.export', $year) }}" class="btn btn-sm btn-outline-secondary">Export</a>
            <a href="{{ route('tracking.import.create', $year) }}" class="btn btn-sm btn-outline-secondary">Import&hellip;</a>
        </div>

        @include('tracking.partials._month-actions')

        @include('tracking.partials._grid')
    </div>
@endif

{{-- The month-action confirms. All are plain forms rather than
     data-modal-form: that attribute exists so a rejected POST comes back as
     JSON and the dialog survives it, and these do not reject — they write
     and redirect, and the navigation is wanted. A month action moves ghosts,
     totals, tints, note buttons and the progress meter at once, and this page's
     ghost-accept and note handlers are bound per element at load, so a patch
     would have to rewire them (ledger-bulk.js reloads for the same reason).
     Landing at the top of the reloaded page is right here, unlike the ledger's
     bulk edit: selection happens in the column headings, which are already at
     the top.

     Each is counted on demand behind a disabled button, the /budget/manage
     delete pattern that backfill's own adopt modal follows — the confirm can
     never quote a guess. --}}
@if ($accountsEnabled)
<div class="modal fade" id="fillMonthsModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        {{-- The backfill hub's ledger adoption, scoped to the ticked months.
             One endpoint rather than a worksheet copy of the same rule. --}}
        <form method="POST" class="modal-content" action="{{ route('backfill.adopt', $year) }}">
            @csrf
            <div class="modal-header">
                <h5 class="modal-title" id="fillMonthsTitle">Fill these months from your ledger?</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <ul class="mb-3" id="fillMonthsScope"></ul>
                <p class="text-body-secondary mb-0 small">Figures you typed or imported are never changed. Estimates, and figures filled from your
                    ledger earlier, are brought up to date with it.</p>
                <div class="alert alert-danger d-none mt-3" id="fillMonthsError" role="alert"></div>
            </div>
            <div data-months-fields></div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary me-auto" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary" id="fillMonthsBtn" disabled>Fill In</button>
            </div>
        </form>
    </div>
</div>
@endif

<div class="modal fade" id="fillBudgetModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        {{-- Fill from ledger's only-empty-cells rule with the budget as the
             source (App\Support\WorksheetFill), stored as estimates. --}}
        <form method="POST" class="modal-content" action="{{ route('tracking.months.fill-budget', $year) }}">
            @csrf
            <div class="modal-header">
                <h5 class="modal-title" id="fillBudgetTitle">Fill these months from your budget?</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <ul class="mb-3" id="fillBudgetScope"></ul>
                <p class="text-body-secondary mb-0 small">Only empty cells are filled in &mdash; anything
                    already on the worksheet is left exactly as it is. Each figure is that month's share of
                    the budget, marked as an estimate until you type over it.</p>
                <div class="alert alert-danger d-none mt-3" id="fillBudgetError" role="alert"></div>
            </div>
            <div data-months-fields></div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary me-auto" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary" id="fillBudgetBtn" disabled>Fill In</button>
            </div>
        </form>
    </div>
</div>

@if ($filledMonths !== [])
<div class="modal fade" id="copyMonthModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        {{-- Unlike the two fills this one may overwrite, so its confirm names
             what it replaces apart from what it writes (WorksheetFill::partition).
             The source is a select inside the form, so it posts with months[]. --}}
        <form method="POST" class="modal-content" action="{{ route('tracking.months.copy', $year) }}">
            @csrf
            <div class="modal-header">
                <h5 class="modal-title" id="copyMonthTitle">Copy a month onto these months?</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <label class="form-label" for="copyMonthFrom">Copy the figures from</label>
                <select class="form-select mb-3" id="copyMonthFrom" name="from" data-copy-from autocomplete="off">
                    @foreach ($filledMonths as $filled)
                        <option value="{{ $filled }}">{{ \App\Support\MonthParam::label($filled) }} {{ $year }}</option>
                    @endforeach
                </select>
                <ul class="mb-3" id="copyMonthScope"></ul>
                <p class="text-body-secondary mb-0 small">Every copied figure is marked as an estimate until
                    you type over it. A line with nothing in the month you copy from is left as it is.</p>
                <div class="alert alert-danger d-none mt-3" id="copyMonthError" role="alert"></div>
            </div>
            <div data-months-fields></div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary me-auto" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary" id="copyMonthBtn" disabled>Copy</button>
            </div>
        </form>
    </div>
</div>
@endif

<div class="modal fade" id="clearMonthsModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form method="POST" class="modal-content" action="{{ route('tracking.months.clear', $year) }}">
            @csrf
            @method('DELETE')
            <div class="modal-header">
                <h5 class="modal-title" id="clearMonthsTitle">Clear these months?</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <ul class="mb-3" id="clearMonthsScope"></ul>
                <p class="text-body-secondary mb-0 small">This cannot be undone. Your budget and your
                    transactions are untouched &mdash; only the worksheet figures are removed.</p>
                <div class="alert alert-danger d-none mt-3" id="clearMonthsError" role="alert"></div>
            </div>
            <div data-months-fields></div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary me-auto" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-danger" id="clearMonthsBtn" disabled>Clear Entries</button>
            </div>
        </form>
    </div>
</div>

{{-- Cell note modal --}}
<div class="modal fade" id="noteModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="noteModalTitle">Cell note</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <textarea class="form-control" id="noteText" rows="3" maxlength="255"
                          placeholder="e.g. Estimated — waiting on the statement"></textarea>
                <div class="invalid-feedback" id="noteError"></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-primary" id="noteSave">Save note</button>
            </div>
        </div>
    </div>
</div>
@endsection

@push('scripts')
<script type="module" @cspNonce>
const year = {{ $year }};
const maxYear = {{ $maxYear }};

// Clearing a cell deletes the row here (blank: 'null'), unlike the budget
// planner where an emptied amount reverts.
const cells = window.createMoneyCells({
    blank: 'null',
    // Ctrl+Z / Ctrl+Shift+Z step through this page's saved edits
    // (resources/js/cell-history.js). Going back to blank deletes the row, and
    // the row carries the note, so a cell that has gained a note since is
    // refused rather than having its note deleted by a keystroke.
    history: true,
    refuseUndo: (input, value) => (
        value === '' && input.parentElement.querySelector('.cell-note-btn.has-note')
            ? 'This cell has a note now — clear it by hand to remove both.'
            : null
    ),
    save: (input, amount) => apiFetch(
        `/tracking/${year}/${input.dataset.catid}/${input.dataset.month}`,
        { method: 'PUT', body: { amount } },
    ),
    onResult: (input, data) => {
        if (data.amount !== null) input.value = data.amount;
        applyVariance(input.closest('tr'), data.variance);
        updateDraftState(input, data.amount);
        updateNoteButton(input, data.amount, data.note);
        updateProgress();
        // The section totals, Over/Under, Summary and Cash Remaining rows, and
        // single-month mode's vs-Budget column. Server-rendered at load and
        // recomputed here from the grid — see resources/js/tracking-totals.js.
        window.recomputeTrackingTotals();
    },
});

const handles = new Map();
document.querySelectorAll('.currency-input').forEach((input) => {
    handles.set(input, cells.attach(input));
});

// Ghost drafts from the transaction ledger: an empty cell offers the
// month's transaction total as a placeholder + accept button; a committed
// cell that differs from the ledger gets a variance hint. The worksheet
// value always wins — ledger totals never overwrite a stored amount.
function updateDraftState(input, stored) {
    const actual = input.dataset.actual;
    if (actual !== undefined) {
        const acceptBtn = input.parentElement.querySelector('.ghost-accept');
        const isEmpty = stored === null;
        input.classList.toggle('has-ghost', isEmpty);
        input.placeholder = isEmpty ? actual : '';
        acceptBtn?.classList.toggle('d-none', !isEmpty);
        const differs = !isEmpty && parseFloat(stored) !== parseFloat(actual);
        input.classList.toggle('variance', differs);
    }
    // Runs even for cells with no ledger activity — they still carry a budget hint.
    refreshTitle(input);
}

// A note lives only on a row that holds a tracked amount — clearing the
// amount deletes the row, note included (see TrackingController::upsertCell)
// — and with no amount there is nothing the button could do, so it stays
// fully hidden rather than shown disabled. .has-note is what keeps it
// visible and teal once it holds one, the note-badge convention, in place
// of a separate dot indicator. Repainted from the server's note rather than
// trusting whatever the modal last typed.
function updateNoteButton(input, amount, note) {
    const button = input.parentElement.querySelector('.cell-note-btn');
    if (!button) return;
    button.classList.toggle('d-none', amount === null);
    button.classList.toggle('has-note', !!note);
    button.dataset.note = note ?? '';
}

// Budget variance against the year's budget ÷ 12, computed server-side and
// returned for the whole row: an edited amount shifts the running year-to-date
// figure that every later month's hint quotes, so repainting only the edited
// cell would leave the rest of the row stale.
//
// The payload always carries all twelve months; in single-month mode eleven of
// them simply find no cell, which is why the mode needed no server change.
function applyVariance(row, variance) {
    if (!row || !variance) return;
    for (const [month, state] of Object.entries(variance)) {
        const cell = row.querySelector(`.currency-input[data-month="${month}"]`);
        if (!cell) continue;
        cell.classList.toggle('budget-warn', state?.level === 'warn');
        cell.classList.toggle('budget-alert', state?.level === 'alert');
        if (state) {
            cell.dataset.budgetHint = state.hint;
        } else {
            delete cell.dataset.budgetHint;
        }
        refreshTitle(cell);
    }
}

// The title is the budget hint alone, and only on a cell with no ledger button:
// where there is one, the popover's header carries the hint, read from
// data-budget-hint at every open (resources/js/ledger-cell-popover.js). The
// ledger's own figure left the title for that header first.
function refreshTitle(input) {
    const popover = input.parentElement?.querySelector('.cell-ledger-btn');
    input.title = popover ? '' : (input.dataset.budgetHint ?? '');
}

// "18 of 24 entered", recounted from the DOM after every save. Counted the way
// the server counts it — a category is entered when its cell holds a value, and
// an explicit 0 is a value (see the tracking rule) — so the two never disagree
// without a reload. Only rendered in single-month mode; a no-op otherwise.
//
// isFinite rather than a blank check, so this and tracking-totals.js agree on
// what counts as a value: a half-typed "." is neither an amount nor an entry.
function updateProgress() {
    const bar = document.getElementById('monthProgressBar');
    if (!bar) return;

    const inputs = [...document.querySelectorAll('.tracking-row .currency-input')];
    const entered = inputs.filter((input) => Number.isFinite(Number.parseFloat(input.value))).length;
    const pct = inputs.length ? Math.round((entered / inputs.length) * 100) : 0;

    document.getElementById('monthProgressLabel').textContent = `${entered} of ${inputs.length} entered`;
    bar.style.width = `${pct}%`;
    bar.closest('.progress').setAttribute('aria-valuenow', String(entered));
    bar.parentElement.previousElementSibling.lastElementChild.textContent = `${pct}%`;
}

document.querySelectorAll('.ghost-accept').forEach((button) => {
    button.addEventListener('click', () => {
        const input = button.parentElement.querySelector('.currency-input');
        input.value = input.dataset.actual;
        handles.get(input)?.commit();
    });
});

// Cell note modal, the insurance needs grid's own pattern: note-popover.js
// falls through to this listener whenever a trigger's data-note is empty, so
// clicking an unwritten note still opens the editor in one click. A cell
// with no amount yet renders no button at all (see the grid partial), so
// there is nothing here to guard against.
const noteModalEl = document.getElementById('noteModal');
const noteModal = noteModalEl ? new bootstrap.Modal(noteModalEl) : null;
let noteTarget = null;

document.querySelectorAll('.cell-note-btn').forEach((button) => {
    button.addEventListener('click', () => {
        noteTarget = button;
        document.getElementById('noteText').value = button.dataset.note || '';
        clearNoteError();
        // Which cell this is, so editing far from the row it belongs to
        // still reads unambiguously: "Note: Groceries (May)".
        document.getElementById('noteModalTitle').textContent =
            `Note: ${button.dataset.categoryName} (${button.dataset.monthLabel})`;
        noteModal.show();
    });
});

const noteText = document.getElementById('noteText');
const noteError = document.getElementById('noteError');
function clearNoteError() {
    noteText.classList.remove('is-invalid');
    noteError.textContent = '';
}

document.getElementById('noteSave')?.addEventListener('click', async () => {
    clearNoteError();
    const text = noteText.value.trim();
    try {
        const data = await apiFetch(
            `/tracking/${year}/${noteTarget.dataset.catid}/${noteTarget.dataset.month}`,
            { method: 'PUT', body: { note: text === '' ? null : text } },
        );
        noteTarget.dataset.note = data.note ?? '';
        noteTarget.classList.toggle('has-note', !!data.note);
        noteModal.hide();
    } catch (e) {
        // Left open rather than silently discarding what was typed, with the
        // server's reason under the textarea — the ghost-accept/money-cell
        // convention has no indicator on this page to speak for it instead.
        noteText.classList.add('is-invalid');
        noteError.textContent = e.errors?.note?.[0] ?? e.message;
        console.error('tracking grid: note save failed', e);
    }
});

// Year navigation. The month rides in the query string so switching year keeps
// the month you were reading — and x-month-nav's own links are plain hrefs.
const month = new URLSearchParams(window.location.search).get('month');
document.getElementById('prevYear')?.addEventListener('click', () => navigate(+document.getElementById('prevYear').dataset.year));
document.getElementById('nextYear')?.addEventListener('click', () => navigate(+document.getElementById('nextYear').dataset.year));
function navigate(target) {
    if (target > maxYear) return;
    window.location.href = `/tracking/${target}${month ? `?month=${month}` : ''}`;
}
</script>
@endpush
