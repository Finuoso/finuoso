{{-- Reached from the shared scenario header, so it ships with every screen. --}}
<div class="modal fade" id="scenarioModal" tabindex="-1" aria-hidden="true" data-bs-backdrop="static">
    <div class="modal-dialog modal-dialog-centered">
        <form class="modal-content" method="post" data-modal-form id="scenarioForm" action="{{ route('insurance.scenarios.store') }}">
            @csrf
            <input type="hidden" name="_method" id="scenarioMethod" value="POST">
            <div class="modal-header">
                <h5 class="modal-title" id="scenarioModalTitle">New Scenario</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="mb-3">
                    <label class="form-label fw-bold" for="scenarioName">Name</label>
                    <input type="text" class="form-control" id="scenarioName" name="name" maxlength="60"
                           placeholder="e.g. Primary Earner Protection" required>
                </div>
                @include('insurance.partials._insured-picker', [
                    'id' => 'scenarioInsured',
                    'label' => 'Insured',
                ])
                <div class="form-text mt-0 mb-3">
                    Whose death this scenario models. Only policies on this person count as
                    coverage against the need below.
                </div>
                <div class="row">
                    <div class="col mb-3">
                        <label class="form-label fw-bold" for="scenarioStart">First year</label>
                        <input type="number" class="form-control" id="scenarioStart" name="start_year"
                               min="1900" max="2100" value="{{ App\Support\UserClock::today()->year }}" required>
                    </div>
                    <div class="col mb-3">
                        <label class="form-label fw-bold" for="scenarioEnd">Last year</label>
                        <input type="number" class="form-control" id="scenarioEnd" name="end_year"
                               min="1900" max="2100" value="{{ App\Support\UserClock::today()->year + 40 }}" required>
                    </div>
                </div>
                <div class="mb-3">
                    <label class="form-label fw-bold" for="scenarioReturn">Return on the payout</label>
                    <div class="input-group">
                        <input type="number" class="form-control" id="scenarioReturn" name="payout_return_pct"
                               min="0" max="20" step="0.01" value="4" required>
                        <span class="input-group-text">%/yr</span>
                    </div>
                    <div class="form-text">What the death benefit earns while your family draws on it. Every
                        recurring need is discounted by it, so the need is what the payout must be
                        when it is paid, not the years added up in future dollars.</div>
                </div>
                <div class="mb-3">
                    <label class="form-label fw-bold" for="scenarioNote">Assumptions / notes</label>
                    <textarea class="form-control" id="scenarioNote" name="note" rows="3" maxlength="2000"></textarea>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary">Save</button>
            </div>
        </form>
    </div>
</div>
