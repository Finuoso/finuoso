{{-- Extracted from the old single-page planner when Accounts became its own
     tab. One modal serving both add and edit, per the modal form rule. --}}
<div class="modal fade" id="accountModal" tabindex="-1" aria-hidden="true" data-bs-backdrop="static">
    <div class="modal-dialog modal-dialog-centered">
        <form class="modal-content" method="post" data-modal-form id="accountForm" action="{{ route('retirement.accounts.store') }}">
            @csrf
            <input type="hidden" name="_method" id="accountMethod" value="POST">
            <div class="modal-header">
                <h5 class="modal-title" id="accountModalTitle">Add Account</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="mb-3">
                    <label class="form-label fw-bold" for="accountName">Name</label>
                    <input type="text" class="form-control" id="accountName" name="name" maxlength="60" required>
                </div>
                <div class="mb-3">
                    <label class="form-label fw-bold" for="accountBalance">Current balance</label>
                    <div class="input-group"><span class="input-group-text">$</span>
                        <input type="text" inputmode="decimal" class="form-control money-input" id="accountBalance" name="balance" required></div>
                </div>
                <div class="mb-3">
                    <label class="form-label fw-bold" for="accountContribution">Your monthly contribution</label>
                    <div class="input-group"><span class="input-group-text">$</span>
                        <input type="text" inputmode="decimal" class="form-control money-input" id="accountContribution" name="monthly_contribution" value="0" required></div>
                </div>
                {{-- Only rendered where there is something to pick. The link is
                     an input to RetirementBudgetReconciler and never a
                     contribution override, which is why it sits under the
                     contribution rather than beside the balance. --}}
                @if (($categories ?? collect())->isNotEmpty())
                    <div class="mb-3">
                        <label class="form-label fw-bold" for="accountCategory">Funded by
                            <span class="text-muted fw-normal">(optional)</span></label>
                        <select data-category-picker class="form-select" id="accountCategory" name="category_id">
                            <x-category-options :categories="$categories" placeholder="— not in my budget —" />
                        </select>
                        <div class="form-text">Which budget line this contribution comes out of —
                            the default set ships a <strong>To Retirement</strong> transfer for
                            exactly this. Leave it unset for a pre-tax payroll deduction, which
                            never touches the income your budget can see.</div>
                    </div>
                @endif
                <div class="mb-3">
                    <label class="form-label fw-bold" for="accountTax">Tax treatment</label>
                    <select class="form-select" id="accountTax" name="tax_treatment">
                        @foreach (\App\Enums\RetirementTaxTreatment::cases() as $treatment)
                            <option value="{{ $treatment->value }}">{{ $treatment->label() }}</option>
                        @endforeach
                    </select>
                    <div class="form-text">Withdrawals from a pre-tax account are taxed at your effective tax
                        rate in retirement, set on the Overview. Roth and taxable accounts are not.</div>
                </div>
                <div class="mb-3">
                    <label class="form-label fw-bold" for="accountMatch">Employer match (monthly)</label>
                    <div class="input-group"><span class="input-group-text">$</span>
                        <input type="text" inputmode="decimal" class="form-control money-input" id="accountMatch" name="employer_match_monthly" value="0" required></div>
                    <div class="form-text">A fixed monthly figure. It does not scale with what you contribute.</div>
                </div>
                {{-- How the money is invested, which is what the return is
                     supposed to follow from. The markup is the shared
                     allocation-input component; its docblock carries why three
                     coarse classes rather than holdings. --}}
                <x-allocation-input id-prefix="account"
                    help="Roughly what this account holds — a fund fact sheet states it, and a target-date fund publishes its current split. The three must add up to 100." />
                {{-- Blank on purpose, with the derived figure as the
                     placeholder. Pre-filling it is what silently froze the
                     derived retirement target into an override every time
                     somebody opened the form to change something else — see the
                     derived-target rule, whose lesson this inherits. --}}
                <div class="mb-3">
                    <label class="form-label fw-bold" for="accountReturn">Expected annual return (%)</label>
                    <input type="number" step="0.0001" min="0" max="30" class="form-control"
                        id="accountReturn" name="expected_return_pct"
                        data-return-check
                        data-allocation-group="account"
                        data-ceiling="{{ \App\Support\MarketAssumptions::ceiling() }}"
                        {{-- The floor of the "possible, but only just" band, read at
                             this reader's own distance from retiring — the aggressive
                             mix is a point on a glide path now, not a fixed 8.5%. With
                             no situation stored there is no horizon, so it falls back
                             to the ceiling and only the impossible is flagged, which is
                             the one claim the app can still make. --}}
                        data-aggressive="{{ $plan ? \App\Support\MarketAssumptions::returnFor(\App\Enums\RiskProfile::Aggressive->allocation(\App\Support\Glidepath::yearsToRetirement($plan))) : \App\Support\MarketAssumptions::ceiling() }}"
                        placeholder="Worked out from the mix above">
                    <div class="form-text" data-return-note>
                        Leave it blank and the mix above answers. Fill it in only to override that —
                        a zero makes the projection add up contributions and nothing else.
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary">Save</button>
            </div>
        </form>
    </div>
</div>
