{{--
    The inputs for some of the profile's facts: a card on the situation page, the
    retirement planner's modal and every question asked in passing draw them from
    here, so a fact is worded and bounded the same wherever it is asked.

    $facts        list of App\Situation\SituationFact to draw
    $prefix       id prefix, since two sets can share a page
    $situation    the user's row, or an unsaved one
    $plan         the retirement plan, or null
    $required     true where a tool has stopped to ask: a blank is then no answer
    $recommended  the worked-out retirement target, or null
--}}
@use(App\Situation\SituationFact)
@php
    $required = $required ?? false;
    $recommended = $recommended ?? null;
    $children = $situation->child_birth_years;
    // Trailing zeros off a stored rate: 22.00 reads as 22.
    $rate = fn ($value) => $value === null ? '' : (string) (float) $value;
    $yesNo = fn (string $name, ?bool $stored) => (string) old($name, $stored === null ? '' : ($stored ? '1' : '0'));
    $hasPartner = $yesNo('has_partner', $situation->hasPartner());
    $hasChildren = $yesNo('has_children', $children === null ? null : $children !== []);
@endphp

@foreach ($facts as $fact)
    <input type="hidden" name="facts[]" value="{{ $fact->value }}">
@endforeach

<div class="row g-3">
@foreach ($facts as $fact)
    @switch($fact)
        @case(SituationFact::BirthDate)
            <div class="col-sm-6 col-lg-4">
                <label class="form-label fw-bold" for="{{ $prefix }}BirthDate">Your birth date</label>
                <input type="date" class="form-control" id="{{ $prefix }}BirthDate" name="birth_date"
                       value="{{ old('birth_date', $situation->birthDate($plan)?->toDateString()) }}" @required($required || $plan)>
            </div>
            @break

        @case(SituationFact::Partner)
            <div class="col-sm-6 col-lg-4">
                <label class="form-label fw-bold" for="{{ $prefix }}Partner">Do you have a partner?</label>
                <select class="form-select" id="{{ $prefix }}Partner" name="has_partner" @required($required)>
                    <option value="">{{ $required ? 'Choose…' : 'Not answered' }}</option>
                    <option value="1" @selected($hasPartner === '1')>Yes</option>
                    <option value="0" @selected($hasPartner === '0')>No</option>
                </select>
                <div class="form-text">Someone you share your finances with, married or not</div>
            </div>
            @break

        @case(SituationFact::Children)
            <div class="col-sm-6 col-lg-4">
                <label class="form-label fw-bold" for="{{ $prefix }}Children">Do you have children?</label>
                <select class="form-select" id="{{ $prefix }}Children" name="has_children" @required($required)>
                    <option value="">{{ $required ? 'Choose…' : 'Not answered' }}</option>
                    <option value="1" @selected($hasChildren === '1')>Yes</option>
                    <option value="0" @selected($hasChildren === '0')>No</option>
                </select>
            </div>
            <div class="col-sm-6 col-lg-4">
                <label class="form-label fw-bold" for="{{ $prefix }}ChildYears">If yes, the years they were born</label>
                <input type="text" inputmode="numeric" class="form-control" id="{{ $prefix }}ChildYears" name="child_birth_years"
                       maxlength="200" placeholder="e.g. 2015, 2018" value="{{ old('child_birth_years', implode(', ', $children ?? [])) }}">
            </div>
            @break

        @case(SituationFact::Employment)
            <div class="col-sm-6 col-lg-4">
                <label class="form-label fw-bold" for="{{ $prefix }}Employment">Your work</label>
                <select class="form-select" id="{{ $prefix }}Employment" name="employment" @required($required)>
                    <option value="">{{ $required ? 'Choose…' : 'Not answered' }}</option>
                    @foreach (\App\Enums\Employment::cases() as $option)
                        <option value="{{ $option->value }}" @selected(old('employment', $situation->employment?->value) === $option->value)>{{ $option->label() }}</option>
                    @endforeach
                </select>
                <div class="form-text">If you do both, choose the employer</div>
            </div>
            @break

        @case(SituationFact::IncomePattern)
            <div class="col-sm-6 col-lg-4">
                <label class="form-label fw-bold" for="{{ $prefix }}IncomePattern">Your income</label>
                <select class="form-select" id="{{ $prefix }}IncomePattern" name="income_pattern" @required($required)>
                    <option value="">{{ $required ? 'Choose…' : 'Not answered' }}</option>
                    @foreach (\App\Enums\IncomePattern::cases() as $option)
                        <option value="{{ $option->value }}" @selected(old('income_pattern', $situation->income_pattern?->value) === $option->value)>{{ $option->label() }}</option>
                    @endforeach
                </select>
            </div>
            @break

        @case(SituationFact::FilingStatus)
            <div class="col-sm-6 col-lg-4">
                <label class="form-label fw-bold" for="{{ $prefix }}FilingStatus">How you file your taxes</label>
                <select class="form-select" id="{{ $prefix }}FilingStatus" name="filing_status" @required($required)>
                    <option value="">{{ $required ? 'Choose…' : 'Not answered' }}</option>
                    @foreach (\App\Enums\FilingStatus::cases() as $option)
                        <option value="{{ $option->value }}" @selected(old('filing_status', $situation->filing_status?->value) === $option->value)>{{ $option->label() }}</option>
                    @endforeach
                </select>
            </div>
            @break

        @case(SituationFact::FederalRate)
            <div class="col-sm-6 col-lg-4">
                <label class="form-label fw-bold" for="{{ $prefix }}FederalRate">Federal tax bracket</label>
                <div class="input-group">
                    <input type="text" inputmode="decimal" class="form-control" id="{{ $prefix }}FederalRate" name="federal_rate_pct"
                           placeholder="e.g. 22" value="{{ old('federal_rate_pct', $rate($situation->federal_rate_pct)) }}" @required($required)>
                    <span class="input-group-text">%</span>
                </div>
                <div class="form-text">The rate on your last dollar of pay</div>
            </div>
            @break

        @case(SituationFact::StateRate)
            <div class="col-sm-6 col-lg-4">
                <label class="form-label fw-bold" for="{{ $prefix }}StateRate">State income tax</label>
                <div class="input-group">
                    <input type="text" inputmode="decimal" class="form-control" id="{{ $prefix }}StateRate" name="state_rate_pct"
                           placeholder="0 if none" value="{{ old('state_rate_pct', $rate($situation->state_rate_pct)) }}" @required($required)>
                    <span class="input-group-text">%</span>
                </div>
            </div>
            @break

        @case(SituationFact::RetirementAge)
            <div class="col-sm-6 col-lg-4">
                <label class="form-label fw-bold" for="{{ $prefix }}RetirementAge">Retirement age</label>
                <input type="number" class="form-control" id="{{ $prefix }}RetirementAge" name="target_retirement_age"
                       min="30" max="100" value="{{ old('target_retirement_age', $plan?->target_retirement_age ?? 65) }}" required>
                <div class="form-text">Age at which the income stops</div>
            </div>
            @break

        @case(SituationFact::LifeExpectancy)
            <div class="col-sm-6 col-lg-4">
                <label class="form-label fw-bold" for="{{ $prefix }}LifeExpectancy">Plan until age</label>
                <input type="number" class="form-control" id="{{ $prefix }}LifeExpectancy" name="life_expectancy"
                       min="40" max="120" value="{{ old('life_expectancy', $plan?->life_expectancy ?? \App\Models\RetirementPlan::DEFAULT_LIFE_EXPECTANCY) }}" required>
                <div class="form-text">How long the money has to last</div>
            </div>
            @break

        {{-- Left blank this is *derived*, the pot the drawdown needs for the
             money to reach life expectancy, and it renders blank with the
             recommendation as a placeholder. Pre-filled, it would be posted back
             by anyone who opened the form to change something else and would
             silently freeze the derivation into an override. See the
             derived-target rule in docs/retirement-rules.md. --}}
        @case(SituationFact::TargetAmount)
            <div class="col-sm-6 col-lg-4">
                <label class="form-label fw-bold" for="{{ $prefix }}TargetAmount">Target amount</label>
                <div class="input-group">
                    <span class="input-group-text">$</span>
                    <input type="text" inputmode="decimal" class="form-control money-input" id="{{ $prefix }}TargetAmount" name="target_amount"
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
            @break

        @case(SituationFact::Inflation)
            <div class="col-sm-6 col-lg-4">
                <label class="form-label fw-bold" for="{{ $prefix }}Inflation">Inflation</label>
                <div class="input-group">
                    <input type="number" step="0.1" min="0" max="20" class="form-control" id="{{ $prefix }}Inflation" name="spend_growth_pct"
                           value="{{ old('spend_growth_pct', $plan ? $rate($plan->spend_growth_pct) : '2.5') }}" required>
                    <span class="input-group-text">%</span>
                </div>
                <div class="form-text">Annual avg. cost-of-living increase</div>
            </div>
            @break

        @case(SituationFact::RetirementTax)
            <div class="col-sm-6 col-lg-4">
                <label class="form-label fw-bold" for="{{ $prefix }}RetirementTax">Tax in retirement</label>
                <div class="input-group">
                    <input type="number" step="0.1" min="0" max="60" class="form-control" id="{{ $prefix }}RetirementTax" name="retirement_tax_rate_pct"
                           value="{{ old('retirement_tax_rate_pct', $plan ? $rate($plan->retirement_tax_rate_pct) : '15') }}" required>
                    <span class="input-group-text">%</span>
                </div>
                <div class="form-text">Effective rate on withdrawals from pre-tax accounts</div>
            </div>
            @break

        {{-- What the pot moves into once the money starts coming out. Blank is
             the ordinary answer and means "no change at retirement". --}}
        @case(SituationFact::DrawdownMix)
            <div class="col-12 col-lg-8">
                <x-allocation-input name="post_retirement_allocation" :id-prefix="$prefix.'Post'" class="mb-0"
                    :mix="$plan?->drawdownMix"
                    legend="What you move to at retirement"
                    help="Leave blank to keep holding what your accounts hold today. This sets both what the pot earns after you retire and how much it bounces." />
            </div>
            @break
    @endswitch
@endforeach
</div>
