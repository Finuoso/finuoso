{{--
    The facts about the person: when they were born, when they mean to stop, how
    long the money has to last, what they are aiming at — where they want to
    differ from what the plan actually needs — and how fast what they spend gets
    more expensive.

    Deliberately not on a tab of its own. There is one of these per user — the
    debt_plan_settings arrangement — and it is six fields; a tab holding one card
    would make the strip say the situation is a place you go rather than a thing
    you state once. It sits *below* the answer whenever there is an answer to
    show, and above it when there is not, which is the only reordering on this
    page that is not the life stage's doing.

    Once there is a plan, these fields are set-once-and-rarely-touched, so the
    card ships collapsed behind a Show/Hide toggle — the guidance page's
    Dismissed-section blueprint (`resources/views/guidance/index.blade.php`):
    Bootstrap's own `.collapsed` class on the button is the only state, so the
    label must ship `collapsed` in markup alongside `aria-expanded="false"` or it
    starts inverted. The **create** variant (no `$plan` yet) gets no toggle at
    all and is always expanded — there is nothing to hide before there is an
    answer to hide it behind.
--}}
<div class="card mb-4">
    <div class="card-header d-flex justify-content-between align-items-center">
        Your situation
        @if ($plan)
            <button class="btn btn-sm btn-outline-secondary collapse-toggle collapsed" type="button"
                    data-bs-toggle="collapse" data-bs-target="#situationBody"
                    aria-expanded="false" aria-controls="situationBody">
                <span class="when-collapsed">Show</span>
                <span class="when-expanded">Hide</span>
            </button>
        @endif
    </div>
    <div class="card-body{{ $plan ? ' collapse' : '' }}" id="situationBody">
        {{-- Top-aligned (no align-items-end): the fields' form-text descriptions
             run to different lengths, so bottom-aligning the columns left the
             inputs themselves at staggered heights across the row. --}}
        <form method="post" action="{{ route('retirement.plan.update') }}" class="row g-3">
            @csrf
            @method('PUT')
            <div class="col-md-3 col-lg-2">
                <label class="form-label fw-bold" for="birthDate">Birth date</label>
                <input type="date" class="form-control" id="birthDate" name="birth_date"
                       value="{{ old('birth_date', $plan?->birth_date?->toDateString()) }}" required>
            </div>
            <div class="col-md-3 col-lg-2">
                <label class="form-label fw-bold" for="targetAge">Retirement age</label>
                <input type="number" class="form-control" id="targetAge" name="target_retirement_age"
		       min="30" max="100" value="{{ old('target_retirement_age', $plan?->target_retirement_age ?? 65) }}" required>
		<div class="form-text">Age at which the income stops</div>
            </div>
            <div class="col-md-3 col-lg-2">
                <label class="form-label fw-bold" for="lifeExpectancy">Plan until age</label>
                <input type="number" class="form-control" id="lifeExpectancy" name="life_expectancy"
		       min="40" max="120" value="{{ old('life_expectancy', $plan?->life_expectancy ?? \App\Models\RetirementPlan::DEFAULT_LIFE_EXPECTANCY) }}" required>
                
                <div class="form-text">How long the money has to last</div>
            </div>
            {{-- The one field on this form with an answer already in the
                 database. Left blank it is *derived* — the pot the drawdown
                 needs for the money to reach life expectancy — and it renders
                 blank with the recommendation as a placeholder rather than
                 pre-filled with it, because a pre-filled value would be posted
                 back by anyone who opened this form to change their birth date
                 and would silently freeze the derivation into an override. See
                 the derived-target rule in docs/retirement-rules.md. --}}
            @php($recommended = $projection['required_pot'] ?? null)
            <div class="col-md-6 col-lg-4">
                <label class="form-label fw-bold" for="targetAmount">Target amount</label>
                <div class="input-group">
                    <span class="input-group-text">$</span>
                    <input type="text" inputmode="decimal" class="form-control money-input" id="targetAmount" name="target_amount"
                           value="{{ old('target_amount', $plan?->target_amount) }}"
                           @if ($recommended !== null && $recommended > 0)
                               placeholder="{{ number_format($recommended, 0) }}"
                           @endif>
                </div>
                <div class="form-text">
                    @if ($recommended === null || $recommended <= 0)
                        Leave blank and this is worked out from what you plan to spend
                    @elseif ($plan?->hasTargetOverride())
                        Your own figure. Worked out from your spending it would be
                        <x-money :amount="$recommended" />.
                        <button type="submit" name="target_source" value="derived" formnovalidate
                                class="btn btn-link btn-sm p-0 align-baseline">Use that instead</button>
                    @else
                        Default based on planned spending
                    @endif
                </div>
            </div>
            <div class="col-md-3 col-lg-2">
                <label class="form-label fw-bold" for="spendGrowth">Inflation</label>
                <div class="input-group">
                    <input type="number" step="0.1" min="0" max="20" class="form-control" id="spendGrowth" name="spend_growth_pct"
                           value="{{ old('spend_growth_pct', $plan ? rtrim(rtrim($plan->spend_growth_pct, '0'), '.') : '2.5') }}" required>
                    <span class="input-group-text">%</span>
                </div>
                <div class="form-text">
                    Annual avg. cost-of-living increase
                </div>
            </div>
            <div class="col-md-3 col-lg-2">
                <label class="form-label fw-bold" for="retirementTax">Tax in retirement</label>
                <div class="input-group">
                    <input type="number" step="0.1" min="0" max="60" class="form-control" id="retirementTax" name="retirement_tax_rate_pct"
                           value="{{ old('retirement_tax_rate_pct', $plan ? rtrim(rtrim($plan->retirement_tax_rate_pct, '0'), '.') : '15') }}" required>
                    <span class="input-group-text">%</span>
                </div>
                <div class="form-text">
                    Effective rate on withdrawals from pre-tax accounts
                </div>
            </div>
            {{-- What the pot moves into once the money starts coming out.
                 Blank is the ordinary answer and means "no change at
                 retirement", which is what the app assumed before this field
                 existed. It earns its place because the alternative is
                 inferring how risky the drawdown is from the *rate* it earns,
                 which cannot tell a bond-heavy pot from a stock-heavy one
                 assumed at the same rate — the allocation rule's own objection,
                 applied to the other side of the retirement date. --}}
            <div class="col-md-6 col-lg-4">
                <x-allocation-input name="post_retirement_allocation" id-prefix="planPost" class="mb-0"
                    :mix="$plan?->drawdownMix"
                    legend="What you move to at retirement"
                    help="Leave blank to keep holding what your accounts hold today. This sets both what the pot earns after you retire and how much it bounces." />
            </div>
            <div class="col-md-3 col-lg-2">
                {{-- An invisible label, not align-items-end on the row: the row
                     is top-aligned now (see the top-alignment note above), so
                     without one this button sits flush with the labels above
                     every other field instead of level with their inputs. --}}
                <label class="form-label fw-bold d-block invisible" aria-hidden="true">&nbsp;</label>
                <button type="submit" class="btn btn-primary">{{ $plan ? 'Update' : 'Create' }}</button>
            </div>
        </form>
    </div>
</div>
