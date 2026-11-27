{{--
    The settings that *are* the current course: the monthly amount, the
    cascade gate and the rollover switch.

    This lived on the Plans tab for a release, beneath a card that rendered the
    same baseline figures the Overview's own card already showed. That split the
    surface in two unhelpful halves — you read the outcome on one tab and changed
    the number that moves it on another — and the give-away was that
    DebtAdvisorController::updateSettings already redirected here to the
    Overview, so pressing Recalculate on Plans threw you to this page anyway.
    The form was functionally an Overview control rendered on the wrong tab.

    "Extra monthly payment" retired: it was a second way to say the same thing
    as typing a bigger number into the field below, and having both is why the
    sentence above the settings form used to lump "pay-by dates and extra"
    together instead of naming each apart. extra_payment stays a column on
    debt_plan_settings — a plan's own value still transplants onto it,
    DebtPlanApplier's diff table — it just has no control here any more, and
    Recalculate now always resets it to 0, which is correct: nothing above
    offers a way to set it otherwise.

    Applying a plan transplants every one of these onto debt_plan_settings, so
    the field list has to stay in step with DebtPlanApplier's diff table.

    Field order follows dependency: the cascade-APR field only means anything
    once rollover is on (cascading freed payments *is* what the rollover
    switch turns on), so it sits below the switch rather than beside the
    monthly amount, and is disabled (with the whole block muted) whenever
    rollover is off.

    Expects: $settings, $committedTotal (DebtPlanProjector's committed_total
    for the baseline — every debt's own minimum or pay-by requirement, the
    figure a monthly amount can never usefully be set below).
--}}
<form method="post" action="{{ route('debt-advisor.settings') }}" class="mt-3" id="planSettingsForm">
    @csrf
    @method('PUT')
    <div class="row g-3 align-items-end">
        <div class="col-auto">
            <label class="form-label fw-bold mb-1" for="coursePool">Monthly amount for debt</label>
            <div class="input-group">
                <span class="input-group-text">$</span>
                {{-- Never blank and never below what's actually due: a value
                     under committedTotal gets floored there anyway by the
                     calculator (DebtPayoffCalculator::simulate()), so showing
                     it un-corrected would print a number the engine silently
                     overrides. The rule is DebtPlanSetting::effectivePool() so
                     the Debts tab's budget card, which compares this figure
                     against the budget, cannot disagree with the field it is
                     talking about. --}}
                <input type="text" inputmode="decimal" class="form-control money-input" id="coursePool"
                       name="monthly_pool" style="width: 8rem;"
                       value="{{ $settings->effectivePool($committedTotal) }}">
            </div>
        </div>
        <div class="col-auto">
            <button type="submit" class="btn btn-outline-primary">Recalculate</button>
        </div>
    </div>
    <div class="form-check form-switch mt-2">
        <input type="hidden" name="rollover" value="0">
        <input class="form-check-input" type="checkbox" role="switch" id="rollover" name="rollover"
               value="1" @checked($settings->rollover)>
        <label class="form-check-label" for="rollover">Roll finished payments into the next debt</label>
    </div>
    {{-- Only meaningful once rollover is on — cascading is what "roll finished
         payments" means, so the field is disabled (and visually muted to
         match) rather than merely inert whenever that switch is off. --}}
    <div class="mt-2 {{ $settings->rollover ? '' : 'text-muted' }}">
        <label class="form-label mb-1" for="minApr">Cascade only to debts at or above</label>
        <div class="input-group" style="max-width: 12rem;">
            <input type="number" step="0.0001" min="0" max="100" class="form-control" id="minApr"
                   name="min_cascade_apr" value="{{ (float) $settings->min_cascade_apr }}"
                   @disabled(! $settings->rollover)>
            <span class="input-group-text">% APR</span>
        </div>
    </div>
    <div class="form-text">Debts below the rate receive only their committed payments — e.g. set 6% to
        keep cheap debt at minimums and invest the difference instead.</div>
</form>
