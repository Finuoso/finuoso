@extends('layouts.app')

@section('title', 'Finuoso: Health Insurance Comparisons')

@section('main-class', 'container-fluid container-cards')

@section('content')
<x-page-header
    title="Health Insurance Planner"
    lead="Compare the plans on offer against the care your household expects next year" />

<x-flash-errors />

{{-- The only place a comparison is created, renamed, copied or removed — the
     life-insurance manage-scenarios shape. One card per comparison, each with
     its headline answer, so last year's decision and this year's sit side by
     side. Starting from a copy is the ordinary case: the household and its care
     carry over from one open enrollment to the next far more than they change. --}}
<div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
    <h2 class="h5 mb-0">Comparisons</h2>
    <button type="button" class="btn btn-sm btn-primary" data-bs-toggle="modal" data-bs-target="#healthComparisonModal"
            data-mode="new">Add Comparison</button>
</div>

@forelse ($rows as $row)
    @php($comparison = $row['comparison'])
    @php($result = $row['result'])
    <div class="card card-subordinate mb-3">
        <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
            <span>
                <a href="{{ route('health-insurance.index', $comparison) }}">{{ $comparison->name }}</a>
                <x-note-badge :note="$comparison->note"
                              edit="#editComparison{{ $comparison->id }}"
                              :label="'note for '.$comparison->name" />
                <span class="text-muted small d-block d-sm-inline ms-sm-1">
                    Plan year {{ $comparison->plan_year }}
                    &middot; {{ $comparison->members->count() }} {{ Str::plural('person', $comparison->members->count()) }}
                    &middot; {{ $comparison->plans->count() }} {{ Str::plural('plan', $comparison->plans->count()) }}
                </span>
            </span>
            <span class="d-flex flex-wrap align-items-center gap-2">
                <button type="button" class="btn btn-sm btn-outline-primary" data-bs-toggle="modal"
                        id="editComparison{{ $comparison->id }}"
                        data-bs-target="#healthComparisonModal"
                        data-mode="edit"
                        data-id="{{ $comparison->id }}"
                        data-name="{{ $comparison->name }}"
                        data-year="{{ $comparison->plan_year }}"
                        data-note="{{ $comparison->note }}">Edit</button>
                <form class="d-inline" method="post" action="{{ route('health-insurance.comparisons.destroy', $comparison) }}"
                      data-confirm="Remove this comparison with its plans, people and care estimate?">
                    @csrf @method('DELETE')
                    <button type="submit" class="btn btn-sm btn-outline-danger">Remove</button>
                </form>
            </span>
        </div>
        <div class="card-body">
            @if ($result->isEmpty())
                <p class="text-muted mb-0">No plans yet.</p>
            @else
                @if ($row['verdict'])
                    <p class="mb-2">{{ $row['verdict']->headline }}</p>
                @endif
                @include('health-insurance.partials._results-table', ['result' => $result])
            @endif
        </div>
    </div>
@empty
    <p class="text-muted text-center my-3 mb-0">
        Start a comparison (e.g. &ldquo;{{ App\Support\UserClock::today()->year + 1 }} Open Enrollment&rdquo;) to weigh the plans your employer offers.
    </p>
@endforelse

<div class="modal fade" id="healthComparisonModal" tabindex="-1" aria-hidden="true" data-bs-backdrop="static">
    <div class="modal-dialog modal-dialog-centered">
        <form class="modal-content" method="post" data-modal-form id="healthComparisonForm"
              action="{{ route('health-insurance.comparisons.store') }}">
            @csrf
            <input type="hidden" name="_method" id="healthComparisonMethod" value="POST">
            <div class="modal-header">
                <h5 class="modal-title" id="healthComparisonModalTitle">New Comparison</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="mb-3">
                    <label class="form-label fw-bold" for="healthComparisonName">Name</label>
                    <input type="text" class="form-control" id="healthComparisonName" name="name" maxlength="60"
                           placeholder="e.g. {{ App\Support\UserClock::today()->year + 1 }} Open Enrollment" required>
                </div>
                @if ($comparisons->isNotEmpty())
                    <div class="mb-3" id="healthComparisonCopyField">
                        <label class="form-label fw-bold" for="healthComparisonCopyFrom">Start from</label>
                        <select class="form-select" id="healthComparisonCopyFrom" name="copy_from">
                            <option value="">A blank comparison</option>
                            @foreach ($comparisons as $option)
                                <option value="{{ $option->id }}" data-year="{{ $option->plan_year }}">A copy of {{ $option->name }}</option>
                            @endforeach
                        </select>
                        <div class="form-text">A copy carries over the people, plans, care estimate and tax settings, ready to update.</div>
                    </div>
                @endif
                <div class="mb-3">
                    <label class="form-label fw-bold" for="healthComparisonYear">Plan year</label>
                    <input type="number" class="form-control" id="healthComparisonYear" name="plan_year"
                           min="2000" max="{{ App\Support\UserClock::today()->year + 2 }}" value="{{ App\Support\UserClock::today()->year + 1 }}" required>
                </div>
                {{-- Asked here rather than defaulted to 0%: a blank comparison
                     needs them before any figure is right. A copy carries its
                     source's, and an edit leaves them to the Settings modal. --}}
                <div class="row" id="healthComparisonRates">
                    <div class="col-sm-6 mb-3">
                        <label class="form-label fw-bold" for="healthComparisonFederal">Federal tax bracket</label>
                        <div class="input-group">
                            <input type="text" inputmode="decimal" class="form-control" id="healthComparisonFederal"
                                   name="federal_rate_pct" placeholder="e.g. 22"
                                   value="{{ $situation->federal_rate_pct === null ? '' : (float) $situation->federal_rate_pct }}">
                            <span class="input-group-text">%</span>
                        </div>
                    </div>
                    <div class="col-sm-6 mb-3">
                        <label class="form-label fw-bold" for="healthComparisonState">State income tax</label>
                        <div class="input-group">
                            <input type="text" inputmode="decimal" class="form-control" id="healthComparisonState"
                                   name="state_rate_pct" placeholder="0 if none"
                                   value="{{ $situation->state_rate_pct === null ? '' : (float) $situation->state_rate_pct }}">
                            <span class="input-group-text">%</span>
                        </div>
                    </div>
                    <div class="form-text mt-n2 mb-3">Your marginal rates, which is what a pre-tax dollar saves. Leave blank to answer later in Settings.</div>
                </div>
                <div class="mb-3">
                    <label class="form-label fw-bold" for="healthComparisonNote">Notes</label>
                    <textarea class="form-control" id="healthComparisonNote" name="note" rows="3" maxlength="2000"></textarea>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary">Save</button>
            </div>
        </form>
    </div>
</div>
@endsection

@push('scripts')
<script type="module" @cspNonce>
const storeUrl = '{{ route('health-insurance.comparisons.store') }}';
const defaultYear = '{{ App\Support\UserClock::today()->year + 1 }}';
const copyField = document.getElementById('healthComparisonCopyField');
const copyFrom = document.getElementById('healthComparisonCopyFrom');
const year = document.getElementById('healthComparisonYear');
const rates = document.getElementById('healthComparisonRates');

// The rate fields belong to a blank new comparison only: a copy brings its
// source's and an edit changes them in Settings. Disabled, so they are not sent.
function showRates(show) {
    rates.classList.toggle('d-none', !show);
    rates.querySelectorAll('input').forEach((input) => {
        input.disabled = !show;
        // Back to what the reader's situation says, not to blank.
        input.value = show ? input.defaultValue : '';
    });
}

document.getElementById('healthComparisonModal')?.addEventListener('show.bs.modal', (e) => {
    const t = e.relatedTarget;
    const isEdit = t.dataset.mode === 'edit';
    document.getElementById('healthComparisonModalTitle').textContent = isEdit ? 'Edit Comparison' : 'New Comparison';
    document.getElementById('healthComparisonMethod').value = isEdit ? 'PUT' : 'POST';
    document.getElementById('healthComparisonForm').action = isEdit ? `/health-comparisons/${t.dataset.id}` : storeUrl;
    document.getElementById('healthComparisonName').value = isEdit ? t.dataset.name : '';
    document.getElementById('healthComparisonNote').value = isEdit ? t.dataset.note : '';
    year.value = isEdit ? t.dataset.year : defaultYear;
    // Copying is a way to create, not something an existing comparison can do.
    if (copyField) {
        copyField.classList.toggle('d-none', isEdit);
        copyFrom.disabled = isEdit;
        copyFrom.value = '';
    }
    showRates(!isEdit);
});

// Copying last year's comparison is almost always for the year after it.
copyFrom?.addEventListener('change', () => {
    const source = copyFrom.selectedOptions[0]?.dataset.year;
    year.value = source ? String(Number(source) + 1) : defaultYear;
    showRates(!source);
});
</script>
@endpush
