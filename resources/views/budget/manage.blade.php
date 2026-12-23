@extends('layouts.app')

@section('title', 'Finuoso: Manage Budgets')

@section('content')
{{-- The same <x-page-header> the planner's siblings use rather than a header of
     its own: this is part of the budget surface, reached from the year picker,
     with every card linking back into it. No <x-year-nav> — a screen listing
     every year has no current year to navigate away from. --}}
<x-page-header title="Budget Planner"
               lead="Every year you have budgeted, and what each one comes to" />

{{-- No outer card: the per-year cards below are the list, the debt advisor's
     Payoff plans arrangement applied here. A boundary card around a list whose
     rows are themselves cards doubled the chrome without marking a real
     section edge — the page title already says what the list is. --}}
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <h2 class="h5 mb-0">Budgets</h2>
    <button type="button" class="btn btn-sm btn-primary"
            data-bs-toggle="modal" data-bs-target="#addBudgetModal">Add Budget</button>
</div>

@forelse ($years as $budgetYear => $summary)
    <div class="card card-subordinate mb-3">
        <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
            <span>
                <a class="fw-bold" href="{{ route('budget.index', $budgetYear) }}">{{ $budgetYear }}</a>
                {{-- "Budgeted" counts categories carrying a non-zero amount, not rows —
                     see YearNavigationService::totalsByYear(). A year of $0 placeholders
                     is still a budget year and still listed, so it needs the "nothing
                     yet" form rather than a bare "0 categories", the same convention
                     _year-stats' em dash follows two lines below. --}}
                <span class="text-muted small d-block d-sm-inline ms-sm-1">
                    @if ($summary['entries'] > 0)
                        {{ $summary['entries'] }} {{ \Illuminate\Support\Str::plural('category', $summary['entries']) }} budgeted
                    @else
                        Nothing budgeted yet
                    @endif
                    {{-- "Tracking worksheet entries", never "tracked months": this counts
                         category-months and runs into the hundreds, so naming it in
                         months reads as a bug against a twelve-month year. --}}
                    @if (($trackedCounts[$budgetYear] ?? 0) > 0)
                        &middot; {{ $trackedCounts[$budgetYear] }} tracking worksheet {{ \Illuminate\Support\Str::plural('entry', $trackedCounts[$budgetYear]) }}
                        {{-- The entry count says how much is stored; the coverage says how
                             much of the year is *represented*, which is the figure that
                             decides whether this year's totals can be believed. --}}
                        &middot; @include('backfill.partials._year-coverage', [
                            'coverage' => $coverage[$budgetYear]
                                ?? \App\Support\TrackingCoverage::none($categoryCount),
                            'year' => $budgetYear,
                        ])
                    @endif
                </span>
            </span>
            <span class="d-flex flex-wrap align-items-center gap-2">
                <a class="btn btn-sm btn-outline-secondary"
                   href="{{ route('tracking.index', $budgetYear) }}">Worksheet</a>
                <a class="btn btn-sm btn-outline-secondary"
                   href="{{ route('reports.budget', $budgetYear) }}">Report</a>
                {{-- No Edit: a year is not a record, only the key its budget rows
                     are grouped under, so there is nothing to rename. Rewriting a
                     year's figures is Reset Budget, on the planner, where the year
                     it acts on is the one on screen. --}}
                <button type="button" class="btn btn-sm btn-outline-danger delete-budget-btn"
                        data-year="{{ $budgetYear }}">Delete</button>
            </span>
        </div>
        <div class="card-body">
            @include('budget.partials._year-stats', ['cashFlows' => $summary['cashFlows']])
        </div>
    </div>
@empty
    <p class="text-muted text-center my-3 mb-0">
        No budgets yet &mdash; add one to start planning a year.
    </p>
@endforelse

{{-- Deliberately a link out rather than a section here: this screen is about
     budgets, and a year with a tracked history and no budget is not on it at all.
     Add Past Years is the screen that lists those. --}}
<p class="text-center text-muted small">
    Want earlier years to compare against?
    <a class="text-nowrap" href="{{ route('backfill.index') }}">Add past years</a>.
</p>

{{-- Add. The planner's #createYearModal without its reset half: this screen only
     ever creates a year that does not exist, so there is no purge, no
     preserve-existing and no danger coloring. --}}
<div class="modal fade" id="addBudgetModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">New Budget</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="mb-3">
                    <label for="newBudgetYear" class="form-label">Year</label>
                    <input type="number" class="form-control" id="newBudgetYear"
                           min="{{ $minYear }}" max="{{ $maxYear }}" required
                           value="{{ $latestYear ? min($latestYear + 1, $maxYear) : App\Support\UserClock::today()->year }}">
                    {{-- d-block: the field is not inside an .input-group, but the
                         message is painted rather than triggered by :invalid. --}}
                    <div class="invalid-feedback d-block d-none" id="newBudgetYearError"></div>
                </div>

                <div class="form-check mb-3">
                    <input class="form-check-input" type="radio" name="addBudgetOption" id="addCopyLatest"
                           value="copy_latest" @disabled(! $latestYear) @checked($latestYear)>
                    <label class="form-check-label" for="addCopyLatest"><strong>Copy from latest available year</strong>
                        <div class="text-muted small">Copy the most recent budget ({{ $latestYear ?? 'none available' }})</div>
                    </label>
                </div>
                <div class="form-check mb-3">
                    <input class="form-check-input" type="radio" name="addBudgetOption" id="addCopySpecific"
                           value="copy_year" @disabled(! $latestYear)>
                    <label class="form-check-label" for="addCopySpecific"><strong>Copy from specific year</strong>
                        <div class="text-muted small">Choose which year's budget to copy</div>
                    </label>
                </div>
                <div class="ms-4 mb-3 d-none" id="addSourceYearGroup">
                    <select class="form-select" id="addSourceYear">
                        @foreach (array_keys($years) as $option)
                            <option value="{{ $option }}">{{ $option }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="form-check mb-3">
                    <input class="form-check-input" type="radio" name="addBudgetOption" id="addCreateBlank"
                           value="blank" @checked(! $latestYear)>
                    <label class="form-check-label" for="addCreateBlank"><strong>Create blank budget</strong>
                        <div class="text-muted small">Start fresh with all amounts at $0.00</div>
                    </label>
                </div>
                {{-- The guided form of Add, and the reason a year is still created
                     here and nowhere else: the wizard is this option made into a
                     flow (the Manage Budgets rule). It navigates rather than posting,
                     since the flow decides the figures before anything is written. --}}
                <div class="form-check mb-3">
                    <input class="form-check-input" type="radio" name="addBudgetOption" id="addGuided"
                           value="guided" @disabled($categoryCount === 0)>
                    <label class="form-check-label" for="addGuided"><strong>Plan it step by step</strong>
                        <div class="text-muted small">Go through each line with the year before's budget and a suggestion from its history</div>
                    </label>
                </div>

                <div class="alert alert-danger d-none" id="addBudgetError" role="alert"></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-primary" id="addBudgetBtn">Create Budget</button>
            </div>
        </div>
    </div>
</div>

{{-- Delete. The counts are fetched when it opens rather than rendered onto every
     card — see App\Support\BudgetYearDeletionImpact — so the confirm button
     stays disabled until they land and the modal can never quote a guess. --}}
<div class="modal fade" id="deleteBudgetModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="deleteBudgetTitle">Delete this budget?</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <ul class="mb-3" id="deleteBudgetScope"></ul>
                <p class="text-body-secondary mb-0">There is no undo, and the figures cannot be
                    recovered from anywhere else.</p>
                <div class="alert alert-danger d-none mt-3" id="deleteBudgetError" role="alert"></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary me-auto" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-danger" id="deleteBudgetBtn" disabled>Delete Budget</button>
            </div>
        </div>
    </div>
</div>
@endsection

@push('scripts')
<script type="module" @cspNonce>
// Fetch-driven rather than data-modal-form, unlike the Manage Scenarios screen
// this page is otherwise modeled on: Add posts to BudgetYearController::store,
// which is JSON and already answers 422 "Budget already exists" — reusing it
// unchanged is worth more than matching the other screen's plumbing, and it
// keeps Add and Delete on one style here. apiFetch throws an ApiError carrying
// the server's own message, so both modals print the real reason.
const existingYears = @json(array_keys($years));
const minYear = {{ $minYear }};
const maxYear = {{ $maxYear }};

// --- Add ---
const yearInput = document.getElementById('newBudgetYear');
const yearError = document.getElementById('newBudgetYearError');
const addBtn = document.getElementById('addBudgetBtn');

// The server is still the backstop (store() aborts out of range and 422s on a
// year that exists); this only says so before the round trip.
function validateYear() {
    const value = Number(yearInput.value);
    let message = '';
    if (!Number.isInteger(value) || value < minYear || value > maxYear) {
        message = `Enter a year between ${minYear} and ${maxYear}.`;
    } else if (existingYears.includes(value)) {
        message = `${value} already has a budget. Open it from the list, or reset it from the planner.`;
    }

    yearError.textContent = message;
    yearError.classList.toggle('d-none', message === '');
    yearInput.classList.toggle('is-invalid', message !== '');
    addBtn.disabled = message !== '';
}

yearInput.addEventListener('input', validateYear);
validateYear();

for (const id of ['addCopyLatest', 'addCopySpecific', 'addCreateBlank', 'addGuided']) {
    document.getElementById(id).addEventListener('change', () => {
        document.getElementById('addSourceYearGroup').classList.toggle(
            'd-none', document.getElementById('addCopySpecific').checked === false,
        );
    });
}

addBtn.addEventListener('click', async () => {
    const year = Number(yearInput.value);
    const option = document.querySelector('input[name="addBudgetOption"]:checked')?.value;
    const errorEl = document.getElementById('addBudgetError');
    errorEl.classList.add('d-none');

    // The guided option creates nothing here: the flow writes the year at its end.
    if (option === 'guided') {
        window.releaseModalScrollLock?.();
        window.location.href = `/budget/manage/plan/${year}`;
        return;
    }
    addBtn.disabled = true;
    addBtn.textContent = 'Creating…';

    try {
        await apiFetch(`/budget/${year}`, {
            method: 'POST',
            body: {
                option,
                source_year: option === 'copy_year' ? Number(document.getElementById('addSourceYear').value) : null,
            },
        });
        // Create goes into the new year, the way a new scenario opens on itself.
        window.releaseModalScrollLock?.();
        window.location.href = `/budget/${year}`;
    } catch (err) {
        errorEl.textContent = err.message || 'Could not create the budget.';
        errorEl.classList.remove('d-none');
        addBtn.disabled = false;
        addBtn.textContent = 'Create Budget';
    }
});

// --- Delete ---
let deletingYear = null;
const deleteBtn = document.getElementById('deleteBudgetBtn');

for (const button of document.querySelectorAll('.delete-budget-btn')) {
    button.addEventListener('click', () => openDeleteModal(Number(button.dataset.year)));
}

async function openDeleteModal(year) {
    deletingYear = year;
    document.getElementById('deleteBudgetTitle').textContent = `Delete the ${year} budget?`;
    document.getElementById('deleteBudgetError').classList.add('d-none');
    const scope = document.getElementById('deleteBudgetScope');
    scope.textContent = 'Checking what this would delete…';
    deleteBtn.disabled = true;
    deleteBtn.textContent = 'Delete Budget';
    bootstrap.Modal.getOrCreateInstance(document.getElementById('deleteBudgetModal')).show();

    try {
        const impact = await apiFetch(`/budget/${year}/deletion-impact`);
        scope.replaceChildren(...describeImpact(impact).map((text) => {
            const li = document.createElement('li');
            li.textContent = text;
            return li;
        }));
        deleteBtn.disabled = false;
    } catch (err) {
        scope.textContent = '';
        const errorEl = document.getElementById('deleteBudgetError');
        errorEl.textContent = err.message || 'Could not check what this would delete.';
        errorEl.classList.remove('d-none');
    }
}

// The tracking sentence is the one worth reading: those rows have no foreign key
// to the budget and survive the delete, so the year leaves the picker while its
// figures stay put. Omitted entirely when there are none.
function describeImpact(impact) {
    const plural = (n, one, many) => `${n} ${n === 1 ? one : many}`;
    const detail = impact.itemized > 0
        ? ` (${impact.itemized} itemized, ${plural(impact.items, 'sub-item', 'sub-items')})`
        : '';
    // Rows, deliberately, unlike the funded-category count on the card above: a
    // $0 placeholder row is destroyed by this too, along with any note on it, so
    // the figure that speaks for a delete has to count what actually goes.
    const lines = [
        `${plural(impact.budget_entries, 'budget entry', 'budget entries')}${detail}`
        + ' will be permanently deleted.',
    ];

    if (impact.tracked_months > 0) {
        lines.push(
            `${plural(impact.tracked_months, 'tracking worksheet entry', 'tracking worksheet entries')} for ${impact.year} `
            + `will NOT be deleted. ${impact.year} will disappear from the year picker, but those `
            + 'figures remain and are still on the tracking worksheet.',
        );
    }

    return lines;
}

deleteBtn.addEventListener('click', async () => {
    const errorEl = document.getElementById('deleteBudgetError');
    errorEl.classList.add('d-none');
    deleteBtn.disabled = true;
    deleteBtn.textContent = 'Deleting…';

    try {
        await apiFetch(`/budget/${deletingYear}`, { method: 'DELETE' });
        window.releaseModalScrollLock?.();
        window.location.reload();
    } catch (err) {
        errorEl.textContent = err.message || 'Could not delete the budget.';
        errorEl.classList.remove('d-none');
        deleteBtn.disabled = false;
        deleteBtn.textContent = 'Delete Budget';
    }
});
</script>
@endpush
