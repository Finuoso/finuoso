{{--
    One modal for every milestone kind.

    The debts action-modal arrangement, and for the same two reasons: each kind
    is a sibling fieldset that the Kind picker shows *and enables*, and a
    fieldset that is only hidden would still submit its fields and could still
    hold a required control the reader cannot see to fill in. The picker is
    disabled in edit mode, because the controller re-validates against the
    stored type and cannot change it.

    Help text comes from the registry through data-description, so no copy of a
    kind's description lives here or in JS.

    Ids are prefixed `milestone*` — the page-module rule. This modal is wired
    from a module app.js loads on every page, and an unprefixed id is how that
    module once found a different page's modal and took every window.* export
    down with it.
--}}
<div class="modal fade" id="milestoneModal" tabindex="-1" aria-labelledby="milestoneModalTitle" aria-hidden="true" data-bs-backdrop="static">
    <div class="modal-dialog modal-lg modal-dialog-scrollable">
        <form class="modal-content" method="post" data-modal-form id="milestoneForm" action="">
            @csrf
            <input type="hidden" name="_method" id="milestoneMethod" value="POST">

            <div class="modal-header">
                <h5 class="modal-title" id="milestoneModalTitle">Add Milestone</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>

            <div class="modal-body">
                <div class="mb-3">
                    <label for="milestoneType" class="form-label">Kind</label>
                    <select class="form-select" id="milestoneType" name="type" required>
                        @foreach ($milestoneTypes as $key => $kind)
                            <option value="{{ $key }}" data-description="{{ $kind->description() }}">{{ $kind->label() }}</option>
                        @endforeach
                    </select>
                    <div class="form-text" id="milestoneTypeHelp"></div>
                </div>

                <div class="row g-2 mb-3">
                    <div class="col-sm-7">
                        <label for="milestoneAnchor" class="form-label">When</label>
                        <select class="form-select" id="milestoneAnchor" name="anchor" required>
                            @foreach (\App\Enums\MilestoneAnchor::cases() as $anchor)
                                <option value="{{ $anchor->value }}"
                                        data-offset-label="{{ $anchor->offsetLabel() }}"
                                        data-min="{{ $anchor->bounds()['min'] }}"
                                        data-max="{{ $anchor->bounds()['max'] }}">{{ $anchor->label() }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-sm-5">
                        <label for="milestoneOffset" class="form-label" id="milestoneOffsetLabel">Age</label>
                        <input type="number" class="form-control" id="milestoneOffset" name="anchor_offset"
                               step="1" required>
                    </div>
                </div>

                {{-- Move money between accounts ------------------------------- --}}
                <fieldset data-milestone-fields="allocation_shift" disabled class="d-none">
                    <div class="mb-3">
                        <label for="asFrom" class="form-label">Move money out of</label>
                        <select class="form-select" id="asFrom" name="params[from_account_id]">
                            @foreach ($accounts as $account)
                                <option value="{{ $account->id }}">{{ $account->name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="mb-3">
                        <label for="asPercent" class="form-label">How much of it</label>
                        <div class="input-group">
                            <input type="text" inputmode="decimal" class="form-control money-input"
                                   id="asPercent" name="params[percent]">
                            <span class="input-group-text">%</span>
                        </div>
                        <div class="form-text">
                            A share rather than a dollar figure, so it means the same thing whatever
                            the account is worth by then.
                        </div>
                    </div>
                    <div class="mb-3">
                        <label for="asTo" class="form-label">Into</label>
                        <select class="form-select" id="asTo" name="params[to_account_id]" data-milestone-destination>
                            @foreach ($accounts as $account)
                                <option value="{{ $account->id }}">{{ $account->name }}</option>
                            @endforeach
                            <option value="">A new account…</option>
                        </select>
                    </div>
                    <div class="row g-2 d-none" data-milestone-new-account>
                        <div class="col-sm-7">
                            <label for="asToName" class="form-label">New account name</label>
                            <input type="text" class="form-control" id="asToName" name="params[to_name]" maxlength="60">
                        </div>
                        <div class="col-sm-5">
                            <label for="asToReturn" class="form-label">Expected return</label>
                            <div class="input-group">
                                <input type="text" inputmode="decimal" class="form-control money-input"
                                       id="asToReturn" name="params[to_return_pct]">
                                <span class="input-group-text">%</span>
                            </div>
                        </div>
                    </div>
                </fieldset>

                {{-- Change a rate of return ----------------------------------- --}}
                <fieldset data-milestone-fields="return_change" disabled class="d-none">
                    <div class="mb-3">
                        <label for="rcAccount" class="form-label">What changes</label>
                        <select class="form-select" id="rcAccount" name="params[account_id]">
                            <option value="">Everything</option>
                            @foreach ($accounts as $account)
                                <option value="{{ $account->id }}">{{ $account->name }}</option>
                            @endforeach
                        </select>
                        <div class="form-text">
                            After you retire the accounts are drawn down as one pot, so a rate change
                            dated then sets the pot's rate whichever account is named.
                        </div>
                    </div>
                    <div class="mb-3">
                        <label for="rcReturn" class="form-label">Earns</label>
                        <div class="input-group">
                            <input type="text" inputmode="decimal" class="form-control money-input"
                                   id="rcReturn" name="params[return_pct]">
                            <span class="input-group-text">%</span>
                        </div>
                    </div>
                </fieldset>

                {{-- One-off amount -------------------------------------------- --}}
                <fieldset data-milestone-fields="one_off" disabled class="d-none">
                    <div class="mb-3">
                        <label for="ooAmount" class="form-label">Amount</label>
                        <div class="input-group">
                            <span class="input-group-text">$</span>
                            <input type="text" inputmode="decimal" class="form-control money-input"
                                   id="ooAmount" name="params[amount]">
                        </div>
                        <div class="form-text">Negative for money going out — a repair, a wedding, a car.</div>
                    </div>
                    <div class="mb-3">
                        <label for="ooAccount" class="form-label">To or from</label>
                        <select class="form-select" id="ooAccount" name="params[account_id]">
                            <option value="">Split across your accounts</option>
                            @foreach ($accounts as $account)
                                <option value="{{ $account->id }}">{{ $account->name }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="form-check mb-0">
                        <input type="hidden" name="params[inflate]" value="0">
                        <input class="form-check-input" type="checkbox" id="ooInflate" name="params[inflate]" value="1">
                        <label class="form-check-label" for="ooInflate">
                            Let it keep pace with prices between now and then
                        </label>
                        <div class="form-text mt-0">Ticked, the amount is in today's money. Unticked, it is the
                            exact sum on that date.</div>
                    </div>
                </fieldset>

                {{-- Income in retirement --------------------------------------- --}}
                <fieldset data-milestone-fields="income_stream" disabled class="d-none">
                    <div class="row g-2 mb-3">
                        <div class="col-sm-5">
                            <label for="isAmount" class="form-label">Every month</label>
                            <div class="input-group">
                                <span class="input-group-text">$</span>
                                <input type="text" inputmode="decimal" class="form-control money-input"
                                       id="isAmount" name="params[monthly_amount]">
                            </div>
                        </div>
                        <div class="col-sm-7">
                            <label for="isRises" class="form-label">Rising each year</label>
                            <select class="form-select" id="isRises" name="params[rises]" data-milestone-rises>
                                <option value="inflation">With prices, at your plan's inflation</option>
                                <option value="rate">At its own rate</option>
                                <option value="none">Never, it is a fixed amount</option>
                            </select>
                        </div>
                        <div class="col-sm-5 d-none" data-milestone-rate>
                            <label for="isGrowth" class="form-label">Its own rate</label>
                            <div class="input-group">
                                <input type="text" inputmode="decimal" class="form-control money-input"
                                       id="isGrowth" name="params[growth_pct]">
                                <span class="input-group-text">%</span>
                            </div>
                        </div>
                        <div class="form-text">
                            An amount that rises is in today's money. A fixed one is the sum that arrives, and
                            buys less each year.
                        </div>
                    </div>
                    <div class="row g-2">
                        <div class="col-sm-7">
                            <label for="isEndAnchor" class="form-label">Until</label>
                            <select class="form-select" id="isEndAnchor" name="params[end_anchor]" data-milestone-end>
                                <option value="">It never stops</option>
                                @foreach (\App\Enums\MilestoneAnchor::cases() as $anchor)
                                    <option value="{{ $anchor->value }}">{{ $anchor->label() }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="col-sm-5 d-none" data-milestone-end-offset>
                            <label for="isEndOffset" class="form-label">Then</label>
                            <input type="number" class="form-control" id="isEndOffset"
                                   name="params[end_offset]" step="1">
                        </div>
                    </div>
                    <div class="form-text">
                        Income pays for spending the pot would otherwise cover, so it only counts once
                        you have retired.
                    </div>
                </fieldset>

                {{-- Change retirement spending --------------------------------- --}}
                <fieldset data-milestone-fields="spend_change" disabled class="d-none">
                    <div class="mb-3">
                        <label for="scMode" class="form-label">Say it as</label>
                        <select class="form-select" id="scMode" name="params[mode]" data-milestone-spend-mode>
                            <option value="share">A share of what you planned</option>
                            <option value="amount">A flat monthly amount</option>
                        </select>
                    </div>
                    <div class="mb-0" data-milestone-spend="share">
                        <label for="scShare" class="form-label">Spend</label>
                        <div class="input-group">
                            <input type="text" inputmode="decimal" class="form-control money-input"
                                   id="scShare" name="params[share_pct]">
                            <span class="input-group-text">% of plan</span>
                        </div>
                        <div class="form-text">
                            Absolute, not compounding: a later change of 70% means 70% of the plan, not
                            70% of an earlier 85%.
                        </div>
                    </div>
                    <div class="mb-0 d-none" data-milestone-spend="amount">
                        <label for="scAmount" class="form-label">Spend this much more each month</label>
                        <div class="input-group">
                            <span class="input-group-text">$</span>
                            <input type="text" inputmode="decimal" class="form-control money-input"
                                   id="scAmount" name="params[amount_monthly]">
                        </div>
                        <div class="form-text">In today's money, rising with your plan's inflation. Negative to
                            spend less.</div>
                    </div>
                </fieldset>

                {{-- Change contributions --------------------------------------- --}}
                <fieldset data-milestone-fields="contribution_change" disabled class="d-none">
                    <div class="mb-0">
                        <label for="ccPercent" class="form-label">Contribute</label>
                        <div class="input-group">
                            <input type="text" inputmode="decimal" class="form-control money-input"
                                   id="ccPercent" name="params[percent]" required>
                            <span class="input-group-text">% of the monthly contribution</span>
                        </div>
                        <div class="form-text">
                            A share of whatever the contribution slider says, so it moves with the slider:
                            0% to stop, 150% to put in half as much again. Absolute, not compounding. Any employer
                            match falls with a cut and rises with a raise, up to its limit.
                        </div>
                    </div>
                </fieldset>

                <div class="mt-3">
                    <label for="milestoneNote" class="form-label">Note <span class="text-body-secondary">(optional)</span></label>
                    <textarea class="form-control" id="milestoneNote" name="note" rows="2" maxlength="2000"></textarea>
                </div>
            </div>

            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary" id="milestoneSubmit">Add Milestone</button>
            </div>
        </form>
    </div>
</div>
