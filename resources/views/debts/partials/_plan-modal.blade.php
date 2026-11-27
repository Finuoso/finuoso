{{--
    Add/edit a plan's own settings. The moves it makes are added separately,
    from the plan's card, because a plan is usually created once and then
    accumulates actions.

    Extra monthly payment retired (2026-08-20): it was a second way to say what
    a bigger monthly amount already says, and it was always overridden by the
    pool rather than adding to it — see the calculator's pool docblock. The
    column stays on debt_plans and DebtPlanApplier still transplants whatever
    it holds, but nothing here sets it above 0 any more. See the ROADMAP entry
    on stacking it instead before reintroducing a control for it.

    @param $coursePool  what the current course is paid each month, shown as the
                        monthly amount's placeholder, or null when there is no
                        baseline to quote (no debts yet). Passed in rather than
                        read off $baseline, which plans.blade.php only defines
                        inside its own @ if guard while this modal renders
                        outside it.
--}}
<div class="modal fade" id="debtPlanModal" tabindex="-1" aria-hidden="true" data-bs-backdrop="static">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
        <form class="modal-content" method="post" data-modal-form autocomplete="off" id="debtPlanForm"
              action="{{ route('debt-plans.store') }}">
            @csrf
            <input type="hidden" name="_method" id="debtPlanMethod" value="POST">
            <div class="modal-header">
                <h5 class="modal-title" id="debtPlanModalTitle">Add Plan</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="mb-3">
                    <label class="form-label fw-bold" for="debtPlanName">Name</label>
                    <input type="text" class="form-control" id="debtPlanName" name="name" maxlength="60" required>
                    <div class="form-text">What you would call this idea — "Transfer to the 0% card",
                        "Throw the bonus at it".</div>
                </div>
                <div class="mb-3">
                    <label class="form-label fw-bold" for="debtPlanPool">Monthly amount for debt
                        <span class="text-muted fw-normal">(optional &mdash; defaults to your current course)</span></label>
                    <div class="input-group"><span class="input-group-text">$</span>
                        {{-- A placeholder, never a value. Blank has to survive
                             the round trip: it is what makes the plan follow the
                             current course *live*, so a course raised later
                             carries its plans with it. Rendering the figure as a
                             value would post it back and freeze a default into a
                             stored choice — which is exactly what the action
                             modal's planned-payment seed used to do. --}}
                        <input type="text" inputmode="decimal" class="form-control money-input" id="debtPlanPool"
                               name="monthly_pool" @if ($coursePool !== null) placeholder="{{ $coursePool }}" @endif></div>
                    <div class="form-text">The whole budget for debt each month, minimums included. Leave it
                        blank to follow your current course. Setting it is the more reliable of the two: a
                        promotional rate that lowers a required payment then leaves the freed money in the
                        plan instead of shrinking it.</div>
                </div>
                <div class="form-check form-switch mb-3">
                    <input type="hidden" name="rollover" value="0">
                    <input class="form-check-input" type="checkbox" role="switch" id="debtPlanRollover" name="rollover" value="1" checked>
                    <label class="form-check-label" for="debtPlanRollover">Roll finished payments into the next debt</label>
                </div>
                <div class="mb-3">
                    <label class="form-label fw-bold" for="debtPlanMinApr">Cascade only to debts at or above</label>
                    <div class="input-group">
                        <input type="number" step="0.0001" min="0" max="100" class="form-control"
                               id="debtPlanMinApr" name="min_cascade_apr" value="0" style="width: 7rem;">
                        <span class="input-group-text">% APR</span>
                    </div>
                </div>
                <div class="mb-3">
                    <label class="form-label fw-bold" for="debtPlanNote">Note
                        <span class="text-muted fw-normal">(optional)</span></label>
                    <textarea class="form-control" id="debtPlanNote" name="note" rows="2" maxlength="2000"></textarea>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary">Save</button>
            </div>
        </form>
    </div>
</div>
