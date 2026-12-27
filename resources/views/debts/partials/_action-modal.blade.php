{{--
    Add or edit a move on a plan. One modal for every action kind: the Kind
    picker swaps which fieldset is shown and which inputs are enabled, the
    insurance needs modal's syncItemFields() pattern.

    Editing reuses this form the way the plan modal reuses its own — the type
    picker is *disabled* in edit mode, because DebtPlanActionController::update()
    re-validates the posted params against the stored type and cannot change it.

    A transfer and a lump sum both take **several debts**: each row is a
    checkbox whose own name carries the debt id, so an unchecked row submits
    nothing at all, and its amount input is disabled alongside it. That is the
    whole of the multi-target machinery — no fieldset cloner, no array
    bookkeeping in JS beyond enabling a sibling.

    Disabling — not just hiding — the fieldsets that are not in play matters
    twice over: a disabled input is not submitted, so the posted params are
    exactly one action's shape, and a `required` field that is hidden but
    enabled makes the form permanently un-submittable with no visible cause.

    A transfer's promo is opt-in, the Edit Debt modal's shape: the APR is
    always asked for, and "Add promotional APR" opens the promo block. Plenty
    of transfers are a plain move to a cheaper card; the offer analyzer is
    where a promo offer gets weighed.

    The help text under the picker comes from the registry via data-description,
    so no copy of it lives in Blade or JS.
--}}
<div class="modal fade" id="actionModal" tabindex="-1" aria-hidden="true" data-bs-backdrop="static">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable modal-lg">
        <form class="modal-content" method="post" data-modal-form autocomplete="off" id="actionForm">
            @csrf
            <input type="hidden" name="_method" id="actionMethod" value="POST">
            <div class="modal-header">
                <h5 class="modal-title" id="actionModalTitle">Add Action</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="mb-3">
                    <label class="form-label fw-bold" for="actionType">Kind</label>
                    <select class="form-select" id="actionType" name="type" required>
                        @foreach ($actionTypes as $key => $action)
                            <option value="{{ $key }}" data-description="{{ $action->description() }}">{{ $action->label() }}</option>
                        @endforeach
                    </select>
                    <div class="form-text" id="actionTypeHelp"></div>
                </div>

                {{-- Balance transfer --}}
                <fieldset data-action-fields="balance_transfer" disabled class="d-none">
                    <div class="form-text mb-3">Weighing an offer you were actually sent?
                        <a href="{{ route('debt-advisor.analyzer') }}">Analyze it first</a> to see
                        whether it is worth taking, and can save the answer here as a plan.</div>
                    <div class="mb-3">
                        <label class="form-label fw-bold">Move balances from</label>
                        <div class="form-text mt-0 mb-2">One offer often clears several cards. Tick each one;
                            leave its amount blank to move the lot.</div>
                        @foreach ($debts as $debt)
                            <div class="row g-2 align-items-center mb-1" data-multi-row>
                                <div class="col" style="min-width: 0">
                                    <div class="form-check mb-0">
                                        <input class="form-check-input" type="checkbox" data-multi-check
                                               id="btSrc{{ $debt->id }}"
                                               name="params[sources][{{ $loop->index }}][debt_id]"
                                               value="{{ $debt->id }}"
                                               data-committed="{{ app(\App\Services\DebtPayoffCalculator::class)->committedPayment($debt) }}"
                                               data-balance="{{ \App\Support\Money::plain($debt->balance) }}"
                                               data-target="{{ \App\Support\Money::plain($debt->balance_target ?? 0) }}"
                                               data-required="{{ app(\App\Services\DebtPayoffCalculator::class)->payByRequirement($debt)['required'] }}">
                                        <label class="form-check-label d-flex align-items-center"
                                               style="min-width: 0" for="btSrc{{ $debt->id }}">
                                            <span class="text-truncate" style="min-width: 0">{{ $debt->name }}</span>
                                            <span class="flex-shrink-0 ms-1">({{ Illuminate\Support\Number::currency((float) $debt->balance) }})</span>
                                        </label>
                                    </div>
                                </div>
                                <div class="col-5">
                                    <div class="input-group input-group-sm"><span class="input-group-text">$</span>
                                        <input type="text" inputmode="decimal" class="form-control money-input"
                                               data-multi-amount aria-label="Amount to move from {{ $debt->name }}"
                                               placeholder="all of it" disabled
                                               name="params[sources][{{ $loop->index }}][amount]"></div>
                                </div>
                                {{-- Only while part of the balance stays: debt-advisor.js
                                     shows and enables it, and writes the share as a
                                     placeholder for the reason btMinimum's is one. --}}
                                <div class="col-12 d-none" data-stay-row>
                                    <div class="d-flex flex-wrap align-items-center gap-2 ps-4 pb-2">
                                        <label class="small mb-0" for="btStay{{ $debt->id }}">Still pay on {{ $debt->name }}</label>
                                        <div class="input-group input-group-sm flex-grow-0" style="width: 9rem;">
                                            <span class="input-group-text">$</span>
                                            <input type="text" inputmode="decimal" class="form-control money-input"
                                                   id="btStay{{ $debt->id }}" data-stay-payment disabled
                                                   name="params[sources][{{ $loop->index }}][stay_payment]"></div>
                                        <button type="button" class="btn btn-sm btn-outline-secondary"
                                                data-stay-keep>Keep {{ Illuminate\Support\Number::currency(app(\App\Services\DebtPayoffCalculator::class)->committedPayment($debt)) }}</button>
                                    </div>
                                </div>
                            </div>
                        @endforeach
                    </div>
                    <div class="mb-3">
                        <label class="form-label fw-bold" for="btName">New card's name</label>
                        <input type="text" class="form-control" id="btName" name="params[name]" maxlength="60"
                               value="Transferred balance">
                    </div>
                    <div class="row g-2 mb-3">
                        <div class="col-4">
                            <label class="form-label fw-bold" for="btFeePct">Fee</label>
                            <div class="input-group">
                                <input type="number" step="0.01" min="0" max="100" class="form-control"
                                       id="btFeePct" name="params[fee_pct]" value="3" required>
                                <span class="input-group-text">%</span>
                            </div>
                        </div>
                        <div class="col-4">
                            <label class="form-label" for="btFeeMin">Minimum fee</label>
                            <div class="input-group"><span class="input-group-text">$</span>
                                <input type="text" inputmode="decimal" class="form-control money-input"
                                       id="btFeeMin" name="params[fee_min]"></div>
                        </div>
                        <div class="col-4">
                            <label class="form-label" for="btFeeMax">Fee cap</label>
                            <div class="input-group"><span class="input-group-text">$</span>
                                <input type="text" inputmode="decimal" class="form-control money-input"
                                       id="btFeeMax" name="params[fee_max]"></div>
                        </div>
                    </div>
                    <div class="mb-3">
                        <div class="d-flex align-items-center gap-1 mb-2">
                            <label class="form-label fw-bold mb-0" for="btGotoApr" id="btGotoLabel">APR</label>
                            {{-- The analyzer's go-to-rate warning, folded into a
                                 popover: it only matters once there is a promo
                                 for the rate to come "after", so it shows only
                                 then (debt-advisor.js, setTransferPromo). --}}
                            <button type="button" class="btn btn-link btn-sm p-0 lh-1 text-body-secondary"
                                    id="btGotoInfo" hidden aria-label="Why the rate after the promotion matters"
                                    data-bs-content="This rate often decides whether the transfer pays off. On an otherwise identical offer, a go-to rate of 25% instead of 10% can turn a few hundred dollars saved into well over a thousand lost. It is in the offer's terms, not usually on the front of it.">
                                <x-icon-question width="14" height="14" />
                            </button>
                        </div>
                        <div class="input-group" style="max-width: 12rem">
                            <input type="number" step="0.0001" min="0" max="100" class="form-control"
                                   id="btGotoApr" name="params[goto_apr_pct]" required>
                            <span class="input-group-text">%</span>
                        </div>
                        {{-- Opt-in, the Edit Debt modal's promotional block. A
                             nested disabled fieldset keeps a closed promo from
                             posting, so its required fields cannot block the
                             save; an input is disabled if either fieldset is. --}}
                        <fieldset class="border rounded p-2 mt-2 d-none" id="btPromoFields" disabled>
                            <div class="d-flex justify-content-between align-items-center mb-2">
                                <span class="fw-bold">Promotional APR</span>
                                <button type="button" class="btn btn-sm btn-outline-danger" id="btPromoClear">Clear</button>
                            </div>
                            <div class="row g-2">
                                <div class="col-6">
                                    <label class="form-label small mb-1" for="btPromoApr">Promo APR</label>
                                    <div class="input-group">
                                        <input type="number" step="0.0001" min="0" max="100" class="form-control"
                                               id="btPromoApr" name="params[promo_apr_pct]" value="0" required>
                                        <span class="input-group-text">%</span>
                                    </div>
                                </div>
                                <div class="col-6">
                                    <label class="form-label small mb-1" for="btPromoMonths">Lasts</label>
                                    <div class="input-group">
                                        <input type="number" min="1" max="60" class="form-control"
                                               id="btPromoMonths" name="params[promo_months]" value="12" required>
                                        <span class="input-group-text">mo</span>
                                    </div>
                                </div>
                            </div>
                            <div class="form-check mt-2">
                                <input class="form-check-input" type="checkbox" id="btDeferred"
                                       name="params[deferred_interest]" value="1">
                                <label class="form-check-label" for="btDeferred">Interest is deferred, not waived</label>
                                <div class="form-text">If the balance is not cleared by the end of the promotion,
                                    every month of interest since the start is charged at once.</div>
                            </div>
                        </fieldset>
                        <button type="button" class="btn btn-sm btn-outline-secondary mt-2" id="btPromoAdd">Add promotional APR</button>
                    </div>
                    <div class="mb-3">
                        <label class="form-label fw-bold" for="btMinimum">Monthly payment you plan to make</label>
                        <div class="input-group"><span class="input-group-text">$</span>
                            <input type="text" inputmode="decimal" class="form-control money-input"
                                   id="btMinimum" name="params[minimum_payment]"></div>
                        <div class="fw-bold mt-1" data-transfer-total aria-live="polite"></div>
                        {{-- The grayed figure is a placeholder written by
                             debt-advisor.js, never a value: blank has to survive
                             the save for MinimumRule's fallback to stay live.
                             The old seed prefilled it, so "leave it blank" named
                             a state the form would not let you reach. --}}
                        <div class="form-text">What you intend to pay on the new card, not what it will demand.
                            Leave it blank to carry over what the balances you move already cost you each month
                            &mdash; worked out afresh as those change. When only part of a balance moves, that is
                            its share.</div>
                    </div>
                    @include('debts.partials._minimum-rule', ['prefix' => 'bt'])
                </fieldset>

                {{-- Lump sum --}}
                <fieldset data-action-fields="lump_sum" disabled class="d-none">
                    <div class="mb-3">
                        <label class="form-label fw-bold">Pay against</label>
                        <div class="form-text mt-0 mb-2">Tick each debt this money goes to. Anything left over
                            after they are cleared spills to the next debt in the plan's strategy order.</div>
                        @foreach ($debts as $debt)
                            <div class="row g-2 align-items-center mb-1" data-multi-row>
                                <div class="col" style="min-width: 0">
                                    <div class="form-check mb-0">
                                        <input class="form-check-input" type="checkbox" data-multi-check
                                               id="lsTgt{{ $debt->id }}"
                                               name="params[targets][{{ $loop->index }}][debt_id]"
                                               value="{{ $debt->id }}">
                                        <label class="form-check-label d-flex align-items-center"
                                               style="min-width: 0" for="lsTgt{{ $debt->id }}">
                                            <span class="text-truncate" style="min-width: 0">{{ $debt->name }}</span>
                                            <span class="flex-shrink-0 ms-1">({{ Illuminate\Support\Number::currency((float) $debt->balance) }})</span>
                                        </label>
                                    </div>
                                </div>
                                <div class="col-5">
                                    <div class="input-group input-group-sm"><span class="input-group-text">$</span>
                                        <input type="text" inputmode="decimal" class="form-control money-input"
                                               data-multi-amount data-lump-amount required disabled
                                               aria-label="Amount against {{ $debt->name }}"
                                               name="params[targets][{{ $loop->index }}][amount]"></div>
                                </div>
                            </div>
                        @endforeach
                        @if (! empty($goalSeeds))
                            <div class="form-text">
                                You have
                                @foreach ($goalSeeds as $seed)
                                    <button type="button" class="btn btn-link btn-sm p-0 align-baseline"
                                            data-seed-amount="{{ $seed['amount'] }}"
                                            data-seed-target="[data-lump-amount]">{{ $seed['name'] }}
                                        ({{ Illuminate\Support\Number::currency($seed['amount']) }})</button>@if (! $loop->last), @endif
                                @endforeach
                                saved. Using savings to clear high-rate debt usually wins on arithmetic —
                                keep enough back for emergencies, or the debt comes straight back.
                            </div>
                        @endif
                    </div>
                </fieldset>

                {{-- Rate change --}}
                <fieldset data-action-fields="rate_change" disabled class="d-none">
                    <div class="mb-3">
                        <label class="form-label fw-bold" for="rcDebt">Refinance</label>
                        <select class="form-select" id="rcDebt" name="params[debt_id]" required>
                            @foreach ($debts as $debt)
                                <option value="{{ $debt->id }}">{{ $debt->name }} —
                                    {{ rtrim(rtrim($debt->apr_pct, '0'), '.') }}%</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="row g-2 mb-3">
                        <div class="col-4">
                            <label class="form-label fw-bold" for="rcApr">New APR</label>
                            <div class="input-group">
                                <input type="number" step="0.0001" min="0" max="100" class="form-control"
                                       id="rcApr" name="params[apr_pct]" required>
                                <span class="input-group-text">%</span>
                            </div>
                        </div>
                        <div class="col-4">
                            <label class="form-label" for="rcMinimum">New minimum</label>
                            <div class="input-group"><span class="input-group-text">$</span>
                                <input type="text" inputmode="decimal" class="form-control money-input"
                                       id="rcMinimum" name="params[minimum_payment]"></div>
                        </div>
                        <div class="col-4">
                            <label class="form-label" for="rcFee">Fee</label>
                            <div class="input-group"><span class="input-group-text">$</span>
                                <input type="text" inputmode="decimal" class="form-control money-input"
                                       id="rcFee" name="params[fee]"></div>
                        </div>
                    </div>
                    <div class="form-text mb-3">A refinance replaces the old terms outright, any promotional
                        rate included.</div>
                </fieldset>

                {{-- New borrowing --}}
                <fieldset data-action-fields="new_debt" disabled class="d-none">
                    <div class="form-text mb-3">Weighing an offer you were actually sent?
                        <a href="{{ route('debt-advisor.analyzer') }}">Analyze it first</a> to see
                        whether it is worth taking, and can save the answer here as a plan.</div>
                    <div class="mb-3">
                        <label class="form-label fw-bold" for="ndName">Name</label>
                        <input type="text" class="form-control" id="ndName" name="params[name]" maxlength="60" required>
                    </div>
                    <div class="row g-2 mb-3">
                        <div class="col-4">
                            <label class="form-label fw-bold" for="ndBalance">Amount</label>
                            <div class="input-group"><span class="input-group-text">$</span>
                                <input type="text" inputmode="decimal" class="form-control money-input"
                                       id="ndBalance" name="params[balance]" required></div>
                        </div>
                        <div class="col-4">
                            <label class="form-label fw-bold" for="ndApr">APR</label>
                            <div class="input-group">
                                <input type="number" step="0.0001" min="0" max="100" class="form-control"
                                       id="ndApr" name="params[apr_pct]" required>
                                <span class="input-group-text">%</span>
                            </div>
                        </div>
                        <div class="col-4">
                            <label class="form-label fw-bold" for="ndMinimum">Monthly payment</label>
                            <div class="input-group"><span class="input-group-text">$</span>
                                <input type="text" inputmode="decimal" class="form-control money-input"
                                       id="ndMinimum" name="params[minimum_payment]" required></div>
                        </div>
                    </div>
                    <div class="mb-3">
                        <label class="form-label" for="ndFee">Origination fee
                            <span class="text-muted fw-normal">(optional)</span></label>
                        <div class="input-group"><span class="input-group-text">$</span>
                            <input type="text" inputmode="decimal" class="form-control money-input"
                                   id="ndFee" name="params[fee]"></div>
                    </div>
                    @include('debts.partials._minimum-rule', ['prefix' => 'nd'])
                    <div class="form-text mb-3">Add lump sums alongside this to spend what you borrow.</div>
                </fieldset>

                <div class="mb-3">
                    <label class="form-label fw-bold" for="actionNote">Note
                        <span class="text-muted fw-normal">(optional)</span></label>
                    <input type="text" class="form-control" id="actionNote" name="note" maxlength="255">
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary" id="actionSubmit">Add</button>
            </div>
        </form>
    </div>
</div>
