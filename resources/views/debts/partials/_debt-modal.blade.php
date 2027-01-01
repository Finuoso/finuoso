{{--
    Add/edit a debt. Lives on the Debts tab, which is the only place a debt is
    created or removed.

    Three fields are new. The category picker is what makes the budget
    reconciliation possible at all (see DebtBudgetReconciler) and is purely an
    input to it — it never overrides a payment. The deferred-interest checkbox
    sits inside the promotional block because it describes what the promo *is*,
    and it is the difference between a rate that is waived and one that is only
    postponed. The linked-account picker is the savings-goal modal's
    account-link pattern with one account instead of many: choosing an account
    locks Current balance to its live figure (readonly, not disabled, so the
    locked value still posts — the server re-derives it from the account
    regardless, the same trust boundary every other money field crosses at the
    request rather than the UI) rather than asking the user to keep two numbers
    in step by hand.
--}}
<div class="modal fade" id="debtModal" tabindex="-1" aria-hidden="true" data-bs-backdrop="static">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
        <form class="modal-content" method="post" data-modal-form id="debtForm" action="{{ route('debts.store') }}">
            @csrf
            <input type="hidden" name="_method" id="debtMethod" value="POST">
            <div class="modal-header">
                <h5 class="modal-title" id="debtModalTitle">Add Debt</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="mb-3">
                    <div class="form-text">Add your mortgage and car loan too, so your net worth, life insurance and
                        retirement plans can count them. If you don't plan to pay one off early, keep it to its
                        regular payment below.</div>
                </div>
                <div class="mb-3">
                    <label class="form-label fw-bold" for="debtName">Name</label>
                    <input type="text" class="form-control" id="debtName" name="name" maxlength="60" required>
                </div>
                @if ($accounts->isNotEmpty())
                    <div class="mb-3">
                        <label class="form-label fw-bold" for="debtAccount">Linked account
                            <span class="text-muted fw-normal">(optional)</span></label>
                        <select class="form-select" id="debtAccount" name="account_id">
                            <option value="">— none —</option>
                            @foreach ($accounts as $account)
                                <option value="{{ $account->id }}"
                                        data-balance="{{ $account->owedBalance() }}"
                                        @if ($account->type === App\Enums\AccountType::Loan) data-loan @endif
                                        @if ($account->debtAccount) data-linked-debt="{{ $account->debtAccount->id }}" @endif>
                                    {{ $account->name }}
                                </option>
                            @endforeach
                        </select>
                        <div class="form-text">If you already track this card or loan in your ledger, link
                            it here and its balance fills in on its own — no need to copy it over by hand.</div>
                    </div>
                @endif
                <div class="mb-3">
                    <label class="form-label fw-bold" for="debtBalance">Current balance</label>
                    <div class="input-group"><span class="input-group-text">$</span>
                        <input type="text" inputmode="decimal" class="form-control money-input" id="debtBalance" name="balance" required></div>
                    <div class="form-text d-none" id="debtBalanceHint">
                        Set by the linked account above &mdash; edit it there, or unlink to type a figure.
                    </div>
                </div>
                <div class="mb-3">
                    <label class="form-label fw-bold" for="debtApr">APR (%)</label>
                    <input type="number" step="0.0001" min="0" max="100" class="form-control" id="debtApr" name="apr_pct" required>
                    <div class="border rounded p-2 mt-2 d-none" id="promoFields">
                        <div class="d-flex justify-content-between align-items-center mb-2">
                            <span class="fw-bold">Promotional APR</span>
                            <button type="button" class="btn btn-sm btn-outline-danger" id="promoClear">Clear</button>
                        </div>
                        <div class="row g-2">
                            <div class="col-6">
                                <label class="form-label small mb-1" for="debtPromoApr">Promo APR (%)</label>
                                <input type="number" step="0.0001" min="0" max="100" class="form-control" id="debtPromoApr" name="promo_apr_pct">
                            </div>
                            <div class="col-6">
                                <label class="form-label small mb-1" for="debtPromoEnds">Ends on</label>
                                <input type="date" class="form-control" id="debtPromoEnds" name="promo_ends_on">
                            </div>
                        </div>
                        <div class="form-check mt-2">
                            <input type="hidden" name="deferred_interest" value="0">
                            <input class="form-check-input" type="checkbox" id="debtDeferred" name="deferred_interest" value="1">
                            <label class="form-check-label" for="debtDeferred">Interest is deferred, not waived</label>
                            <div class="form-text">Common on store and medical cards. If the balance is not cleared
                                by the end date, every month of interest since the start is charged at once.</div>
                        </div>
                        <div class="form-text text-danger d-none" id="promoExpiredNote">
                            This promotional rate has expired — the regular APR applies.</div>
                    </div>
                    <button type="button" class="btn btn-sm btn-outline-secondary mt-2" id="promoAdd">Add promotional APR</button>
                </div>
                <div class="mb-3">
                    <label class="form-label fw-bold" for="debtMinimum">Minimum monthly payment</label>
                    <div class="input-group"><span class="input-group-text">$</span>
                        <input type="text" inputmode="decimal" class="form-control money-input" id="debtMinimum" name="minimum_payment" required></div>
                </div>
                <div class="form-check mb-3">
                    <input type="hidden" name="regular_payment_only" value="0">
                    <input class="form-check-input" type="checkbox" id="debtRegularOnly" name="regular_payment_only" value="1">
                    <label class="form-check-label" for="debtRegularOnly">Keep this debt to its regular payment</label>
                    <div class="form-text">For a mortgage or car loan you'll pay on schedule. No extra goes to it, and its
                        payment is on top of your monthly amount for debt. When it ends, that payment can go to your
                        other debts.</div>
                </div>
                {{-- Ongoing charges, in the same disclosure shell the promotional
                     block and the payoff constraints use.

                     Shown only when an account is linked, because the whole
                     figure is derived from that ledger — there is nothing to
                     read without one, and a hand-typed "what I expect to
                     charge" with no reading behind it is a guess this app has
                     no business inviting.

                     The dial writes DOLLARS, not a percentage: charge_basis is
                     the ledger figure the percentage was taken of, charge_pct
                     is the choice, and the server stores their product. Both
                     are posted so re-opening can render the same dial against
                     the same basis — which is what stops "reduce to 40%" being
                     re-applied to an already-reduced figure on the next save.
                     See the charge-basis rule in docs/debt-rules.md.

                     The reading is fetched on show.bs.modal rather than
                     server-rendered, for the reason the account picker's
                     data-balance is read fresh: a stored figure is only as new
                     as the last save, and re-opening Edit is what surfaces
                     drift. --}}
                <div class="mb-3 d-none" id="chargeSection">
                    <div class="border rounded p-2 d-none" id="chargeFields">
                        <div class="d-flex justify-content-between align-items-center mb-2">
                            <span class="fw-bold">Ongoing charges</span>
                            <button type="button" class="btn btn-sm btn-outline-danger" id="chargeClear">Clear</button>
                        </div>
                        <p class="form-text mt-0 mb-2" id="chargeLoading">Reading this card's recent months…</p>

                        {{-- The month strip is the argument for choosing
                             between the two claims below: a flat run and a run
                             with one spike want different answers, and no
                             sentence makes that as quickly as the shape does.
                             Bar heights are written as inline percentages by
                             debt-advisor.js — the only thing in this block that
                             cannot be expressed as a class. --}}
                        <div class="charge-strip d-none" id="chargeStrip" aria-hidden="true"></div>
                        <p class="form-text mt-1 d-none" id="chargeRange"></p>

                        <div class="row g-2 d-none" id="chargeClaims">
                            <div class="col-6">
                                <button type="button" class="btn btn-outline-secondary w-100 text-start p-2"
                                        data-charge-claim="median">
                                    <span class="d-block small text-muted">Typical month</span>
                                    <span class="d-block fw-bold" data-charge-claim-value>—</span>
                                </button>
                            </div>
                            <div class="col-6">
                                <button type="button" class="btn btn-outline-secondary w-100 text-start p-2"
                                        data-charge-claim="mean">
                                    <span class="d-block small text-muted">Average month</span>
                                    <span class="d-block fw-bold" data-charge-claim-value>—</span>
                                </button>
                            </div>
                        </div>
                        <div class="form-text d-none" id="chargeClaimBlurb"></div>

                        <fieldset class="mt-2 d-none" id="chargeDial">
                            <legend class="form-label small fw-bold mb-1">How are you using this card?</legend>
                            <div class="form-check">
                                <input class="form-check-input" type="radio" name="charge_dial" id="chargeSame" value="100">
                                <label class="form-check-label" for="chargeSame">Same as recent</label>
                            </div>
                            <div class="form-check d-flex align-items-center gap-2">
                                <input class="form-check-input mt-0" type="radio" name="charge_dial" id="chargeReduced" value="custom">
                                <label class="form-check-label" for="chargeReduced">Reduced to</label>
                                <input type="number" min="1" max="99" step="1" value="50"
                                       class="form-control form-control-sm charge-pct-input" id="chargePct"
                                       aria-label="Percentage of recent charges">
                                <span>%</span>
                            </div>
                            <div class="form-check">
                                <input class="form-check-input" type="radio" name="charge_dial" id="chargeFrozen" value="0">
                                <label class="form-check-label" for="chargeFrozen">Frozen — no new charges</label>
                            </div>
                        </fieldset>

                        <p class="mt-2 mb-1 d-none" id="chargeResult"></p>

                        {{-- The escape hatch. The transactor finding narrows
                             what the app *offers* and decides nothing the user
                             cannot overrule, which only holds if there is a way
                             to overrule it — this is that way. A hand-typed
                             figure is its own basis at 100%, which is the
                             honest record of where it came from. --}}
                        <button type="button" class="btn btn-link btn-sm p-0" id="chargeManualToggle">Set the figure myself</button>
                        <div class="mt-2 d-none" id="chargeManual">
                            <label class="form-label small mb-1" for="chargeManualInput">New charges per month</label>
                            <div class="input-group input-group-sm"><span class="input-group-text">$</span>
                                <input type="text" inputmode="decimal" class="form-control money-input" id="chargeManualInput"></div>
                        </div>

                        <div class="form-text mt-2 d-none" id="chargeCategories"></div>
                        <div class="form-text text-warning-emphasis mt-1 d-none" id="chargeCaveat"></div>

                        <input type="hidden" name="charge_basis" id="chargeBasis" value="">
                        <input type="hidden" name="charge_pct" id="chargePctField" value="100">
                        <input type="hidden" name="charge_stat" id="chargeStat" value="median">
                    </div>
                    <button type="button" class="btn btn-sm btn-outline-secondary" id="chargeAdd">Account for ongoing charges</button>
                    <div class="form-text">Your payoff dates assume nothing new is charged to this card. If you're
                        still using it, say so here and every projection will account for it.</div>
                </div>
                <div class="mb-3">
                    <label class="form-label fw-bold" for="debtCategory">Budget category
                        <span class="text-muted fw-normal">(optional)</span></label>
                    <select data-category-picker class="form-select" id="debtCategory" name="category_id">
                        <x-category-options :categories="$categories" placeholder="— none —" />
                    </select>
                    <div class="form-text">Which budget line pays this. Linking it lets the advisor work out how
                        much you have budgeted for debt beyond the minimums.</div>
                </div>
                {{-- What this loan paid for: the home behind a mortgage, the car
                     behind a car loan. The disclosure shell the promo and the
                     payoff constraint use, so a credit card never shows more
                     than one button for it.

                     The asset is its own record, created here when "a new one"
                     is chosen and posted as asset_name/kind/value beside the
                     debt — one save, one transaction. It lives on /assets
                     afterwards, which is why paying this loan off leaves it in
                     net worth. See the asset rule in docs/asset-rules.md. --}}
                <div class="mb-3">
                    <div class="border rounded p-2 d-none" id="assetFields">
                        <div class="d-flex justify-content-between align-items-center mb-2">
                            <label class="fw-bold mb-0" for="debtAsset">What this loan pays for</label>
                            <button type="button" class="btn btn-sm btn-outline-danger" id="assetClear">Clear</button>
                        </div>
                        <select class="form-select" id="debtAsset" name="asset_id">
                            <option value="">— nothing —</option>
                            @foreach ($assets as $asset)
                                <option value="{{ $asset->id }}">{{ $asset->name }}</option>
                            @endforeach
                            <option value="new">A new one…</option>
                        </select>
                        {{-- Disabled unless "a new one" is chosen, so its required
                             fields neither post nor block the save (debt-advisor.js
                             syncAssetPicker, the transfer promo's fieldset trick). --}}
                        <fieldset class="row g-2 mt-1 d-none" id="assetNewFields" disabled>
                            <div class="col-12 col-sm-6">
                                <label class="form-label small mb-1" for="debtAssetName">Name</label>
                                <input type="text" class="form-control" id="debtAssetName" name="asset_name" maxlength="60"
                                       placeholder="Home, Car…" required>
                            </div>
                            <div class="col-12 col-sm-6">
                                <label class="form-label small mb-1" for="debtAssetKind">Kind</label>
                                <select class="form-select" id="debtAssetKind" name="asset_kind">
                                    @foreach (\App\Enums\AssetKind::cases() as $kind)
                                        <option value="{{ $kind->value }}">{{ $kind->label() }}</option>
                                    @endforeach
                                </select>
                            </div>
                            <div class="col-12">
                                <label class="form-label small mb-1" for="debtAssetValue">What it's worth</label>
                                <div class="input-group"><span class="input-group-text">$</span>
                                    <input type="text" inputmode="decimal" class="form-control money-input" id="debtAssetValue" name="asset_value" required></div>
                            </div>
                        </fieldset>
                        <div class="form-text">Counted in your net worth, and still counted once this loan is paid
                            off. A rough figure is fine.</div>
                    </div>
                    <button type="button" class="btn btn-sm btn-outline-secondary" id="assetAdd">Pays for a home or car?</button>
                </div>
                {{-- The two payoff constraints, in the promotional block's shell rather
                     than as a bare pair of optional boxes. They are not a pair: a balance
                     target is a *floor* that only ever lowers what gets paid, and a pay-by
                     date is a *deadline* and the one input in this app that raises a
                     payment. Both are optional and they compose, which is why this is a
                     disclosure over two independent fields rather than a mode selector —
                     a radio group would have to fake an exclusivity that does not exist.

                     The live sentence is the point of the block. A deadline's whole effect
                     is a payment figure the reader never saw until it silently changed
                     their plan, and two of the four combinations here used to do nothing
                     at all with nothing on screen to say so. Copy comes from the server
                     (App\Support\PayoffConstraintNotice) over the calculator's own
                     max(minimum, required), so the modal cannot quote a figure the engine
                     would not commit. --}}
                <div class="mb-3">
                    <div class="border rounded p-2 d-none" id="constraintFields">
                        <div class="d-flex justify-content-between align-items-center mb-2">
                            <span class="fw-bold">Payoff constraint</span>
                            <button type="button" class="btn btn-sm btn-outline-danger" id="constraintClear">Clear</button>
                        </div>
                        <p class="form-text mt-0">Without one, this debt is paid its minimum and the plan
                            decides what extra it gets.</p>
                        <div class="row g-2">
                            <div class="col-6">
                                <label class="form-label small mb-1" for="debtBalanceTarget">Stop at balance</label>
                                <div class="input-group"><span class="input-group-text">$</span>
                                    <input type="text" inputmode="decimal" class="form-control money-input" id="debtBalanceTarget" name="balance_target"></div>
                            </div>
                            <div class="col-6">
                                <label class="form-label small mb-1" for="debtPayBy">Reach it by</label>
                                <input type="date" class="form-control" id="debtPayBy" name="pay_by_date">
                            </div>
                        </div>
                        <div class="form-text mt-2" id="constraintNotice"></div>
                        <div class="form-text text-warning-emphasis d-none" id="constraintCaveat"></div>
                    </div>
                    <button type="button" class="btn btn-sm btn-outline-secondary" id="constraintAdd">Add a payoff constraint</button>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary">Save</button>
            </div>
        </form>
    </div>
</div>
