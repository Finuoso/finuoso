@extends('layouts.app')

@section('title', 'Finuoso: Add Past Years')

@section('content')
{{-- The same <x-page-header> shape the other list screens use. No <x-year-nav>:
     a screen listing every year has no current year to navigate away from — the
     Manage Budgets rule, applied to the screen next door. --}}
<x-page-header title="Add Past Years"
               lead="Finuoso compares years. Filling in the ones before you arrived is what makes the report worth reading." />

@if ($categoryCount === 0)
    {{-- Nothing here can work without categories, and the setup modal lives on
         the planner's empty state rather than being reproduced here. --}}
    <div class="alert alert-info">
        Set up your categories first — they are the rows every year is filled in against.
        <a href="{{ route('budget.index') }}" class="alert-link text-nowrap">Open the budget planner</a>.
    </div>
@else
    <div class="alert alert-secondary">
        <p class="mb-1"><strong>Two years is where the app starts comparing.</strong></p>
        <p class="mb-0 small">Biggest Movers and the savings-rate trend need a year to measure
            against, so one earlier year already changes the budget report. An approximation is
            worth far more than a blank — you can refine it later, and typing over an estimated
            figure replaces it.</p>
    </div>

    @if ($years === [])
        {{-- Every year in the horizon already has solid coverage — the sufficient-
             ratio filter in BackfillController@index took the whole list, so this
             is a success state, not a blank card. --}}
        <div class="alert alert-success">
            Every year in range already has solid coverage. Nothing left to fill in here.
        </div>
    @else
    {{-- No outer card: the per-year cards below are the list, the debt
         advisor's Payoff plans arrangement applied here. A boundary card
         around a list whose rows are themselves cards doubled the chrome
         without marking a real section edge — the page title already says
         what the list is. --}}
    <h2 class="h5 mb-3">Years</h2>
    @foreach ($years as $pastYear)
        <div class="card card-subordinate mb-3">
            <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
                <span>
                    <a class="fw-bold" href="{{ route('tracking.index', $pastYear) }}">{{ $pastYear }}</a>
                    <span class="d-block d-sm-inline ms-sm-1">
                        {{-- byYear() omits an untracked year, and the fallback has to
                             carry the real category count: a zero total reads as
                             "no categories at all". --}}
                        @include('backfill.partials._year-coverage', [
                            'coverage' => $coverage[$pastYear]
                                ?? \App\Support\TrackingCoverage::none($categoryCount),
                            'year' => $pastYear,
                        ])
                    </span>
                </span>
                <span class="d-flex flex-wrap align-items-center gap-2">
                    {{-- Three doors, deliberately side by side: the wizard must not
                         look like the only way in, and a future importer for the
                         Quicken-shaped formats becomes a fourth here. --}}
                    <a class="btn btn-sm btn-primary"
                       href="{{ route('backfill.estimate', $pastYear) }}">Estimate</a>
                    <a class="btn btn-sm btn-outline-secondary"
                       href="{{ route('tracking.import.create', $pastYear) }}">Upload CSV</a>
                    @if ($accountsEnabled && in_array($pastYear, $ledgerYears, true))
                        <button type="button" class="btn btn-sm btn-outline-secondary adopt-ledger-btn"
                                data-year="{{ $pastYear }}">Use my ledger</button>
                    @endif
                </span>
            </div>
        </div>
    @endforeach
    @endif

    <p class="text-center text-muted small">
        Already have a budget for one of these years?
        <a href="{{ route('budget.manage') }}">Manage budgets</a> lists every year you have planned.
    </p>
@endif

{{-- Adopt. Fetch-driven and counted on demand, the /budget/manage delete pattern:
     the confirm button stays disabled until the count lands, so the modal can
     never quote a guess. --}}
<div class="modal fade" id="adoptLedgerModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <form method="POST" class="modal-content" id="adoptLedgerForm">
            @csrf
            <div class="modal-header">
                <h5 class="modal-title" id="adoptLedgerTitle">Use your ledger for this year?</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <ul class="mb-3" id="adoptLedgerScope"></ul>
                <p class="text-body-secondary mb-0 small">Figures you typed or imported are never changed. Estimates, and figures filled from your
                    ledger earlier, are brought up to date with it.</p>
                <div class="alert alert-danger d-none mt-3" id="adoptLedgerError" role="alert"></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary me-auto" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary" id="adoptLedgerBtn" disabled>Fill In</button>
            </div>
        </form>
    </div>
</div>
@endsection

@push('scripts')
<script type="module" @cspNonce>
// Not data-modal-form: this modal has to fetch its counts before it can say
// anything, so it follows /budget/manage's fetch-driven shape rather than the
// declarative one. apiFetch throws an ApiError carrying the server's own
// message, so the alert prints the real reason.
const form = document.getElementById('adoptLedgerForm');
const confirmBtn = document.getElementById('adoptLedgerBtn');

for (const button of document.querySelectorAll('.adopt-ledger-btn')) {
    button.addEventListener('click', () => openAdoptModal(Number(button.dataset.year)));
}

async function openAdoptModal(year) {
    form.action = `/backfill/${year}/adopt-ledger`;
    document.getElementById('adoptLedgerTitle').textContent = `Use your ledger for ${year}?`;
    document.getElementById('adoptLedgerError').classList.add('d-none');
    const scope = document.getElementById('adoptLedgerScope');
    scope.textContent = 'Checking what this would fill in…';
    confirmBtn.disabled = true;
    bootstrap.Modal.getOrCreateInstance(document.getElementById('adoptLedgerModal')).show();

    try {
        const impact = await apiFetch(`/backfill/${year}/ledger-impact`);
        scope.replaceChildren(...describeImpact(impact).map((text) => {
            const li = document.createElement('li');
            li.textContent = text;
            return li;
        }));
        // Nothing to write is not an error, but it is not a button either.
        // `changes`, not `cells`: replacing an estimate is something to write too.
        confirmBtn.disabled = impact.changes === 0;
    } catch (err) {
        scope.textContent = '';
        const errorEl = document.getElementById('adoptLedgerError');
        errorEl.textContent = err.message || 'Could not check what this would fill in.';
        errorEl.classList.remove('d-none');
    }
}

function describeImpact(impact) {
    const plural = (n, one, many) => `${n} ${n === 1 ? one : many}`;
    const estimates = impact.estimates ?? 0;
    const refreshed = impact.refreshed ?? 0;
    const cleared = impact.cleared ?? 0;

    if (impact.cells + estimates + refreshed + cleared === 0) {
        return [
            impact.occupied > 0
                ? `Every ${impact.year} figure your ledger covers is already on the worksheet — there is nothing to add.`
                : `Your ledger has no categorized ${impact.year} transactions to add.`,
        ];
    }

    const lines = [];

    if (impact.cells > 0) {
        lines.push(`${plural(impact.cells, 'empty cell', 'empty cells')} will be filled in from your ledger.`);
    }

    if (estimates > 0) {
        lines.push(`${plural(estimates, 'estimated cell', 'estimated cells')} will be replaced with your ledger's figure.`);
    }

    if (refreshed > 0) {
        lines.push(`${plural(refreshed, 'cell', 'cells')} filled from your ledger earlier will be updated to match it now.`);
    }

    if (cleared > 0) {
        lines.push(`${plural(cleared, 'cell', 'cells')} filled from your ledger earlier will be cleared, because your ledger `
            + 'no longer has a total there.');
    }

    if (impact.notes > 0) {
        lines.push(impact.notes === 1
            ? 'A note written on one of those cells goes with it.'
            : `${impact.notes} notes written on those cells go with them.`);
    }

    lines.push(`Across ${plural(impact.categories, 'category', 'categories')}.`);

    if (impact.occupied > 0) {
        lines.push(`${plural(impact.occupied, 'cell keeps its figure', 'cells keep their figures')}`
            + ' — anything you typed or imported is never changed.');
    }

    return lines;
}

// A locked page reports scrollY as 0, so release before the form navigates.
form.addEventListener('submit', () => window.releaseModalScrollLock?.());
</script>
@endpush
