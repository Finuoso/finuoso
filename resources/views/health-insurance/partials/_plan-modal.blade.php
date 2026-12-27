{{--
    One plan, entered once from its Summary of Benefits and Coverage. The whole
    plan is one form — basics, in-network and out-of-network figures, the
    accounts beside it and the benefits table — because it is typed in one
    sitting from one document, and the modal form contract then gives it one
    write, errors painted on the field that caused them, and a Cancel that
    writes nothing. resources/js/health-plans.js fills it from the Edit
    button's data-plan and turns the copay and coinsurance inputs on and off
    with each row's rule.

    Rows break at lg rather than md: modal-xl is only 500px wide below lg, so a
    row of four or five money inputs at md left each box too narrow to hold a
    figure. The five premiums share one row only at xl, where the premium unit
    joins the first row. .field-row lines each row's inputs up when a label wraps.
--}}
@php($money = fn (string $id, string $name, string $label, bool $required = false, ?string $help = null) => compact('id', 'name', 'label', 'required', 'help'))
<div class="modal fade" id="healthPlanModal" tabindex="-1" aria-hidden="true" data-bs-backdrop="static"
     data-store-url="{{ route('health-insurance.plans.store', $comparison) }}">
    <div class="modal-dialog modal-xl modal-dialog-scrollable">
        <form class="modal-content" method="post" data-modal-form id="healthPlanForm"
              action="{{ route('health-insurance.plans.store', $comparison) }}">
            @csrf
            <input type="hidden" name="_method" id="healthPlanMethod" value="POST">
            <div class="modal-header">
                <h5 class="modal-title" id="healthPlanModalTitle">New Plan</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <fieldset class="mb-4">
                    <legend class="h6">The plan</legend>
                    <div class="row">
                        <div class="col-lg-6 col-xl-4 mb-3">
                            <label class="form-label fw-bold" for="healthPlanName">Name</label>
                            <input type="text" class="form-control" id="healthPlanName" name="name" maxlength="60"
                                   placeholder="e.g. Blue PPO 500" required>
                        </div>
                        <div class="col-lg-3 col-xl-2 col-6 mb-3">
                            <label class="form-label fw-bold" for="healthPlanType">Type</label>
                            <select class="form-select" id="healthPlanType" name="plan_type">
                                @foreach (\App\Enums\HealthPlanType::cases() as $type)
                                    <option value="{{ $type->value }}">{{ $type->label() }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="col-lg-3 col-6 mb-3">
                            <label class="form-label fw-bold" for="healthPlanSponsor">Offered through</label>
                            <select class="form-select" id="healthPlanSponsor" name="sponsor_member_id">
                                <option value="">Anyone may enroll</option>
                                @foreach ($comparison->members->filter(fn ($m) => $m->role === \App\Enums\HealthMemberRole::Adult) as $adult)
                                    <option value="{{ $adult->id }}">{{ Str::ucfirst($adult->possessive()) }} employer</option>
                                @endforeach
                                <option value="new">New person&hellip;</option>
                            </select>
                            <div data-new-sponsor hidden>
                                <input type="text" class="form-control" id="healthPlanNewSponsor" name="new_sponsor_name"
                                       maxlength="60" placeholder="Employee&rsquo;s name" aria-label="Name of the employee this plan is offered through" disabled>
                                <div class="form-text">Added as an adult.
                                    <button type="button" class="btn btn-link btn-sm p-0 align-baseline" data-new-sponsor-cancel>Choose from the list</button>
                                </div>
                            </div>
                        </div>
                        <div class="col-xl-3 col-lg-4 col-sm-6 mb-3">
                            <label class="form-label fw-bold" for="healthPlanPremiumPeriod">Plan premium is</label>
                            <select class="form-select" id="healthPlanPremiumPeriod" name="premium_period">
                                @foreach (\App\Enums\HealthPremiumPeriod::cases() as $period)
                                    <option value="{{ $period->value }}">{{ $period->label() }}</option>
                                @endforeach
                            </select>
                        </div>
                    </div>
                    <div class="mb-2" data-premium-period-tip="paycheck">
                        <h6 class="mb-0">Per-paycheck premiums</h6>
                        <div class="form-text mt-0">
                            Paid {{ $comparison->pay_periods->adverb() }} &mdash; {{ $comparison->pay_periods->value }} paychecks
                            a year, from this comparison&rsquo;s Settings on the Overview tab.
                        </div>
                    </div>
                    <div class="mb-2" data-premium-period-tip="month" hidden>
                        <h6 class="mb-0">Monthly premiums</h6>
                        <div class="form-text mt-0">Charged 12 times a year, whatever the pay frequency in Settings.</div>
                    </div>
                    <div class="row field-row">
                        @foreach ([
                            $money('healthPlanPremium', 'premium_per_period', 'Self only', true),
                            $money('healthPlanPremiumSpouse', 'premium_employee_spouse', 'Self + spouse'),
                            $money('healthPlanPremiumChildren', 'premium_employee_children', 'Self + children'),
                            $money('healthPlanPremiumFamily', 'premium_family', 'Family'),
                            $money('healthPlanSurcharge', 'spousal_surcharge_per_period', 'Spousal surcharge'),
                        ] as $field)
                            <div class="col-xl col-sm-4 col-6 mb-3">
                                <label @class(['form-label', 'fw-bold' => $field['required']]) for="{{ $field['id'] }}">{{ $field['label'] }}</label>
                                <div class="input-group"><span class="input-group-text">$</span>
                                    <input type="text" inputmode="decimal" class="form-control money-input" id="{{ $field['id'] }}"
                                           name="{{ $field['name'] }}" @required($field['required'])></div>
                            </div>
                        @endforeach
                        <div class="form-text mt-n2 mb-3">
                            Premium at each coverage level, in the unit chosen above. A blank level uses the next one up, and a blank Family uses
                            the first figure &mdash; so a plan quoted at one price needs only the first box. If the employer quotes
                            &ldquo;employee + 1&rdquo;, enter it under both spouse and children. A spousal surcharge is added whenever
                            the plan covers a second adult.
                        </div>
                    </div>
                    <div class="d-flex flex-wrap gap-4">
                        <div class="form-check">
                            <input type="hidden" name="premium_pre_tax" value="0">
                            <input class="form-check-input" type="checkbox" id="healthPlanPreTax" name="premium_pre_tax" value="1" checked>
                            <label class="form-check-label" for="healthPlanPreTax">Premium is taken out before tax</label>
                        </div>
                        <div class="form-check">
                            <input type="hidden" name="hsa_eligible" value="0">
                            <input class="form-check-input" type="checkbox" id="healthPlanHsaEligible" name="hsa_eligible" value="1">
                            <label class="form-check-label" for="healthPlanHsaEligible">HSA-eligible (a qualifying high-deductible plan)</label>
                        </div>
                    </div>
                </fieldset>

                <fieldset class="mb-4">
                    <legend class="h6">In network</legend>
                    <div class="row field-row">
                        @foreach ([
                            $money('healthPlanDedInd', 'deductible_individual', 'Deductible, per person', true),
                            $money('healthPlanDedFam', 'deductible_family', 'Deductible, family', true),
                            $money('healthPlanOopInd', 'oop_max_individual', 'Out-of-pocket max, per person', true),
                            $money('healthPlanOopFam', 'oop_max_family', 'Out-of-pocket max, family', true),
                        ] as $field)
                            <div class="col-lg-3 col-6 mb-3">
                                <label class="form-label fw-bold" for="{{ $field['id'] }}">{{ $field['label'] }}</label>
                                <div class="input-group"><span class="input-group-text">$</span>
                                    <input type="text" inputmode="decimal" class="form-control money-input" id="{{ $field['id'] }}"
                                           name="{{ $field['name'] }}" @required($field['required'])></div>
                            </div>
                        @endforeach
                        <div class="col-lg-3 col-6 mb-3">
                            <label class="form-label fw-bold" for="healthPlanCoins">Coinsurance after the deductible</label>
                            <div class="input-group">
                                <input type="text" inputmode="decimal" class="form-control" id="healthPlanCoins" name="coinsurance_pct" required>
                                <span class="input-group-text">%</span></div>
                        </div>
                        <div class="col-lg-6 mb-3 d-flex align-items-end">
                            <div class="form-check">
                                <input type="hidden" name="deductible_embedded" value="0">
                                <input class="form-check-input" type="checkbox" id="healthPlanEmbedded" name="deductible_embedded" value="1" checked>
                                <label class="form-check-label" for="healthPlanEmbedded">
                                    Embedded deductible &mdash; each person's coverage starts once <em>they</em> meet the per-person deductible.
                                    Untick if nobody's does until the whole family deductible is met (common on HSA plans).
                                </label>
                            </div>
                        </div>
                        {{-- Plans that state three deductibles ("$2,000 individual, $4,000
                             family with an embedded $3,500 individual deductible for family
                             coverage") put the third here; blank reads as the per-person one. --}}
                        <div class="col-lg-3 col-6 mb-3">
                            <label class="form-label fw-bold" for="healthPlanDedEmb">Deductible, per person under family coverage</label>
                            <div class="input-group"><span class="input-group-text">$</span>
                                <input type="text" inputmode="decimal" class="form-control money-input" id="healthPlanDedEmb"
                                       name="deductible_embedded_individual" aria-describedby="healthPlanDedEmbHelp"></div>
                            <div class="form-text" id="healthPlanDedEmbHelp">Only if your plan states its own; blank means the per-person deductible.</div>
                        </div>
                    </div>
                </fieldset>

                <fieldset class="mb-4">
                    <legend class="h6">Out of network <span class="small text-muted fw-normal">&mdash; kept with the plan; not used in the estimate yet</span></legend>
                    <div class="row field-row">
                        @foreach ([
                            $money('healthPlanOonDedInd', 'oon_deductible_individual', 'Deductible, per person'),
                            $money('healthPlanOonDedFam', 'oon_deductible_family', 'Deductible, family'),
                            $money('healthPlanOonOopInd', 'oon_oop_max_individual', 'Out-of-pocket max, per person'),
                            $money('healthPlanOonOopFam', 'oon_oop_max_family', 'Out-of-pocket max, family'),
                        ] as $field)
                            <div class="col-lg-3 col-6 mb-3">
                                <label class="form-label" for="{{ $field['id'] }}">{{ $field['label'] }}</label>
                                <div class="input-group"><span class="input-group-text">$</span>
                                    <input type="text" inputmode="decimal" class="form-control money-input" id="{{ $field['id'] }}"
                                           name="{{ $field['name'] }}"></div>
                            </div>
                        @endforeach
                        <div class="col-lg-3 col-6 mb-3">
                            <label class="form-label" for="healthPlanOonCoins">Coinsurance</label>
                            <div class="input-group">
                                <input type="text" inputmode="decimal" class="form-control" id="healthPlanOonCoins" name="oon_coinsurance_pct">
                                <span class="input-group-text">%</span></div>
                        </div>
                    </div>
                </fieldset>

                <fieldset class="mb-4">
                    <legend class="h6">Accounts beside the plan</legend>
                    <div class="row field-row" id="healthPlanHsaFields">
                        <div class="col-lg-3 col-6 mb-3">
                            <label class="form-label fw-bold" for="healthPlanHsaEmployee">HSA: you put in, per year</label>
                            <div class="input-group"><span class="input-group-text">$</span>
                                <input type="text" inputmode="decimal" class="form-control money-input" id="healthPlanHsaEmployee" name="hsa_employee"></div>
                        </div>
                        <div class="col-lg-3 col-6 mb-3">
                            <label class="form-label fw-bold" for="healthPlanHsaEmployer">HSA: employer puts in</label>
                            <div class="input-group"><span class="input-group-text">$</span>
                                <input type="text" inputmode="decimal" class="form-control money-input" id="healthPlanHsaEmployer" name="hsa_employer"></div>
                        </div>
                        <div class="col-lg-6 mb-3 d-flex align-items-end">
                            <div class="form-check">
                                <input type="hidden" name="hsa_via_payroll" value="0">
                                <input class="form-check-input" type="checkbox" id="healthPlanHsaPayroll" name="hsa_via_payroll" value="1" checked>
                                <label class="form-check-label" for="healthPlanHsaPayroll">Through payroll (also saves FICA)</label>
                            </div>
                        </div>
                    </div>
                    <div class="row field-row">
                        <div class="col-lg-3 col-12 mb-3">
                            <label class="form-label fw-bold" for="healthPlanFsaKind">FSA</label>
                            <select class="form-select" id="healthPlanFsaKind" name="fsa_kind">
                                @foreach (\App\Enums\FsaKind::cases() as $kind)
                                    <option value="{{ $kind->value }}">{{ $kind->label() }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="col-lg-3 col-4 mb-3" data-fsa-field>
                            <label class="form-label" for="healthPlanFsaElection">You elect</label>
                            <div class="input-group"><span class="input-group-text">$</span>
                                <input type="text" inputmode="decimal" class="form-control money-input" id="healthPlanFsaElection" name="fsa_election"></div>
                        </div>
                        <div class="col-lg-3 col-4 mb-3" data-fsa-field>
                            <label class="form-label" for="healthPlanFsaEmployer">Employer adds</label>
                            <div class="input-group"><span class="input-group-text">$</span>
                                <input type="text" inputmode="decimal" class="form-control money-input" id="healthPlanFsaEmployer" name="fsa_employer"></div>
                        </div>
                        <div class="col-lg-3 col-4 mb-3" data-fsa-field>
                            <label class="form-label" for="healthPlanFsaCarryover">May carry over</label>
                            <div class="input-group"><span class="input-group-text">$</span>
                                <input type="text" inputmode="decimal" class="form-control money-input" id="healthPlanFsaCarryover" name="fsa_carryover"></div>
                        </div>
                    </div>
                    <div class="row">
                        <div class="col-lg-3 col-6 mb-1">
                            <label class="form-label fw-bold" for="healthPlanHra">HRA from your employer</label>
                            <div class="input-group"><span class="input-group-text">$</span>
                                <input type="text" inputmode="decimal" class="form-control money-input" id="healthPlanHra" name="hra_amount"></div>
                        </div>
                    </div>
                    <div class="form-text">Amounts per year. Leave blank for none.</div>
                </fieldset>

                <fieldset class="mb-3">
                    <legend class="h6">What you pay for each kind of care</legend>
                    <p class="small text-muted">
                        Copy each row from the plan's Summary of Benefits and Coverage. Leave coinsurance blank to use the plan's rate above.
                    </p>
                    <div class="table-responsive">
                        <table class="table table-sm align-middle health-benefits">
                            <thead>
                                <tr>
                                    <th scope="col">Care</th>
                                    <th scope="col">You pay</th>
                                    <th scope="col" class="health-benefit-amount">Copay</th>
                                    <th scope="col" class="health-benefit-amount">Coinsurance</th>
                                </tr>
                            </thead>
                            @foreach (collect(\App\Enums\HealthService::medical())->groupBy(fn ($s) => $s->group()) as $group => $services)
                                <tbody>
                                    <tr><th colspan="4" class="small text-uppercase text-muted pt-3">{{ $group }}</th></tr>
                                    @foreach ($services as $service)
                                        <tr data-benefit="{{ $service->value }}">
                                            <th scope="row" class="fw-normal">
                                                <label for="healthBenefit_{{ $service->value }}">{{ $service->label() }}</label>
                                            </th>
                                            <td>
                                                <select class="form-select form-select-sm" id="healthBenefit_{{ $service->value }}"
                                                        name="benefits[{{ $service->value }}][rule]" data-benefit-rule>
                                                    @foreach (\App\Enums\CostShareRule::cases() as $rule)
                                                        <option value="{{ $rule->value }}" @selected($rule === $service->defaultRule())>{{ $rule->label() }}</option>
                                                    @endforeach
                                                </select>
                                            </td>
                                            <td>
                                                <div class="input-group input-group-sm"><span class="input-group-text">$</span>
                                                    <input type="text" inputmode="decimal" class="form-control" name="benefits[{{ $service->value }}][copay]"
                                                           aria-label="{{ $service->label() }} copay" data-benefit-copay></div>
                                            </td>
                                            <td>
                                                <div class="input-group input-group-sm">
                                                    <input type="text" inputmode="decimal" class="form-control" name="benefits[{{ $service->value }}][coinsurance_pct]"
                                                           aria-label="{{ $service->label() }} coinsurance" placeholder="plan" data-benefit-coinsurance>
                                                    <span class="input-group-text">%</span></div>
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            @endforeach
                        </table>
                    </div>
                </fieldset>

                <div class="mb-1">
                    <label class="form-label fw-bold" for="healthPlanNote">Notes</label>
                    <textarea class="form-control" id="healthPlanNote" name="note" rows="2" maxlength="2000"></textarea>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary">Save</button>
            </div>
        </form>
    </div>
</div>
