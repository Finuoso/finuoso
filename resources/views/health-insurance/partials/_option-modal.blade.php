{{--
    One coverage option: a name and a plan for each person. Posted whole every
    time, so an edit replaces every assignment rather than patching one. The
    server refuses a mix nobody could enroll in (HealthCoverageOptionController),
    and resources/js/health-plans.js only fills the selects from the Edit
    button's data-option.
--}}
<div class="modal fade" id="healthOptionModal" tabindex="-1" aria-hidden="true" data-bs-backdrop="static"
     data-store-url="{{ route('health-insurance.options.store', $comparison) }}">
    <div class="modal-dialog modal-dialog-centered">
        <form class="modal-content" method="post" data-modal-form id="healthOptionForm"
              action="{{ route('health-insurance.options.store', $comparison) }}">
            @csrf
            <input type="hidden" name="_method" id="healthOptionMethod" value="POST">
            <div class="modal-header">
                <h5 class="modal-title" id="healthOptionModalTitle">New Coverage Option</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="mb-3">
                    <label class="form-label fw-bold" for="healthOptionName">Name</label>
                    <input type="text" class="form-control" id="healthOptionName" name="name" maxlength="60"
                           placeholder="e.g. Each on our own" required>
                </div>
                <fieldset class="mb-3">
                    <legend class="form-label fw-bold fs-6">Who is on which plan</legend>
                    @foreach ($comparison->members as $member)
                        <div class="row g-2 align-items-center mb-2">
                            <label class="col-5 col-form-label" for="healthOptionPlan{{ $member->id }}">{{ $member->name }}</label>
                            <div class="col-7">
                                <select class="form-select" id="healthOptionPlan{{ $member->id }}" name="plans[{{ $member->id }}]"
                                        data-option-member="{{ $member->id }}" required>
                                    @foreach ($comparison->plans as $plan)
                                        <option value="{{ $plan->id }}">{{ $plan->name }}</option>
                                    @endforeach
                                </select>
                            </div>
                        </div>
                    @endforeach
                    <div class="form-text">
                        Each plan is costed on its own deductible and maximum, at the coverage level its people put it on.
                        A plan offered through someone's employer must include them.
                    </div>
                </fieldset>
                <div class="mb-1">
                    <label class="form-label" for="healthOptionNote">Notes</label>
                    <textarea class="form-control" id="healthOptionNote" name="note" rows="2" maxlength="2000"></textarea>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary">Save</button>
            </div>
        </form>
    </div>
</div>
