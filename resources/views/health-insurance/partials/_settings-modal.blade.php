{{-- The facts that turn a premium into what it really costs, and how the HSA
     is invested for the multi-year chart. Only the Overview carries it: they
     drive every figure on that tab, and the spreadsheet this replaced kept them
     inline among its results, where they read as output.

     An unanswered rate opens on the reader's own, from their situation, for them
     to confirm: a comparison keeps its own copy, since last year's bracket is
     still last year's after this year's changes. --}}
@php($settingsSituation = \App\Models\Situation::current())
@php($settingsRate = fn ($value) => $value === null ? '' : (float) $value)
<div class="modal fade" id="healthSettingsModal" tabindex="-1" aria-hidden="true" data-bs-backdrop="static">
    <div class="modal-dialog modal-dialog-centered">
        <form class="modal-content" method="post" data-modal-form id="healthSettingsForm"
              action="{{ route('health-insurance.comparisons.settings', $comparison) }}">
            @csrf
            @method('PUT')
            <div class="modal-header">
                <h5 class="modal-title">Settings</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="mb-3">
                    <label class="form-label fw-bold" for="healthPlanYear">Plan year</label>
                    <input type="number" class="form-control" id="healthPlanYear" name="plan_year"
                           min="2000" max="{{ App\Support\UserClock::today()->year + 2 }}" value="{{ $comparison->plan_year }}" required>
                    <div class="form-text">Decides which year's IRS limits the HSA and FSA are checked against.</div>
                </div>
                <div class="row">
                    <div class="col-sm-6 mb-3">
                        <label class="form-label fw-bold" for="healthFederalRate">Federal tax bracket</label>
                        <div class="input-group">
                            <input type="text" inputmode="decimal" class="form-control" id="healthFederalRate"
                                   name="federal_rate_pct" value="{{ $settingsRate($comparison->federal_rate_pct ?? $settingsSituation->federal_rate_pct) }}"
                                   placeholder="e.g. 22" required>
                            <span class="input-group-text">%</span>
                        </div>
                    </div>
                    <div class="col-sm-6 mb-3">
                        <label class="form-label fw-bold" for="healthStateRate">State income tax</label>
                        <div class="input-group">
                            <input type="text" inputmode="decimal" class="form-control" id="healthStateRate"
                                   name="state_rate_pct" value="{{ $settingsRate($comparison->state_rate_pct ?? $settingsSituation->state_rate_pct) }}"
                                   placeholder="0 if none" required>
                            <span class="input-group-text">%</span>
                        </div>
                    </div>
                </div>
                <div class="form-text mt-n2 mb-3">
                    Your marginal rates — the tax on your last dollar of pay, which is what a pre-tax dollar saves.
                    Enter 0 for a state with no income tax.
                </div>
                <div class="form-check mb-3">
                    <input type="hidden" name="fica_applies" value="0">
                    <input class="form-check-input" type="checkbox" id="healthFica" name="fica_applies" value="1"
                           @checked($comparison->fica_applies)>
                    <label class="form-check-label" for="healthFica">
                        Pre-tax payroll deductions also save Social Security and Medicare tax (7.65%)
                    </label>
                    <div class="form-text">Untick if your pay is already above the Social Security wage base.</div>
                </div>
                <div class="mb-3">
                    <label class="form-label fw-bold" for="healthPayPeriods">Paychecks per year</label>
                    <select class="form-select" id="healthPayPeriods" name="pay_periods">
                        @foreach (\App\Enums\PayFrequency::cases() as $frequency)
                            <option value="{{ $frequency->value }}" @selected($comparison->pay_periods === $frequency)>{{ $frequency->label() }}</option>
                        @endforeach
                    </select>
                    <div class="form-text">Turns a plan&rsquo;s premiums into a year when they are entered per paycheck; a plan entered per month ignores it.</div>
                </div>
                <div class="form-check">
                    <input type="hidden" name="hsa_catch_up" value="0">
                    <input class="form-check-input" type="checkbox" id="healthCatchUp" name="hsa_catch_up" value="1"
                           @checked($comparison->hsa_catch_up)>
                    <label class="form-check-label" for="healthCatchUp">The HSA holder is 55 or older (an extra $1,000 may go in)</label>
                </div>
                {{-- The multi-year chart's growth rate, from the same three shares a
                     retirement account states (MarketAssumptions). Blank is cash. --}}
                <x-allocation-input name="hsa_allocation" id-prefix="healthHsa" legend="How the HSA is invested"
                                    class="mt-3 mb-0" :mix="$comparison->hsaMix()"
                                    help="Only the multi-year chart reads this: what the money left in the HSA is expected to earn. Leave it blank if the HSA sits in cash. The three must add up to 100." />
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary">Save</button>
            </div>
        </form>
    </div>
</div>
