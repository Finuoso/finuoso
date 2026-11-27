{{--
    Finishing a savings goal.

    Three questions and a preview. The preview is *fetched* rather than computed
    here, the POST /debts/requirement arrangement: the endpoint that answers is
    the same service that does the writing, so the confirm cannot quote a figure
    the commit would not honour. resources/js/closeout.js owns the round trip.

    It is a data-modal-form, so a rejection paints onto the fields of the
    still-open dialog rather than reloading the page and discarding everything
    typed. The action is set per goal from the Finish button's data attributes.
--}}
<div class="modal fade" id="goalFinishModal" tabindex="-1" aria-hidden="true" data-bs-backdrop="static">
    <div class="modal-dialog modal-dialog-centered">
        <form class="modal-content" method="post" data-modal-form id="goalFinishForm"
              data-closeout="goal"
              data-preview-template="{{ route('savings-goals.close.preview', ['goal' => '__ID__']) }}"
              data-action-template="{{ route('savings-goals.close', ['goal' => '__ID__']) }}">
            @csrf
            <div class="modal-header">
                <h5 class="modal-title">Finish <span data-closeout-subject>this goal</span></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <fieldset class="mb-3">
                    <legend class="form-label fw-bold fs-6">What happened to the money?</legend>

                    <div class="form-check">
                        <input class="form-check-input" type="radio" name="outcome" id="goalFinishDebt"
                               value="debt" data-closeout-outcome>
                        <label class="form-check-label" for="goalFinishDebt">It paid off a debt</label>
                    </div>
                    <div class="form-check">
                        <input class="form-check-input" type="radio" name="outcome" id="goalFinishSpent"
                               value="spent" data-closeout-outcome checked>
                        <label class="form-check-label" for="goalFinishSpent">It was spent on what it was for</label>
                    </div>
                    <div class="form-check">
                        <input class="form-check-input" type="radio" name="outcome" id="goalFinishNothing"
                               value="none" data-closeout-outcome>
                        <label class="form-check-label" for="goalFinishNothing">
                            Nothing &mdash; I am just closing this goal
                        </label>
                    </div>
                </fieldset>

                {{-- `outcome` carries no name: it is a UI mode, and what the
                     server reads is the presence of debt_id and the amount. A
                     second flag able to disagree with them is the trap the
                     ongoing-goal checkbox rule already records. --}}

                <div class="mb-3 d-none" data-closeout-debt-field>
                    <label class="form-label fw-bold" for="goalFinishDebtId">Which debt</label>
                    <select class="form-select" id="goalFinishDebtId" name="debt_id" data-closeout-debt>
                        <option value="">Choose a debt</option>
                        @foreach ($closeoutDebts as $debt)
                            <option value="{{ $debt['id'] }}" data-owed="{{ \App\Support\Money::plain($debt['amount']) }}">
                                {{ $debt['name'] }} &mdash; {{ Number::currency($debt['amount']) }}
                            </option>
                        @endforeach
                    </select>
                    @if ($closeoutDebts === [])
                        <div class="form-text">You are not tracking any debts with a balance.</div>
                    @endif
                </div>

                <div class="mb-3" data-closeout-amount-field>
                    <label class="form-label fw-bold" for="goalFinishAmount">How much left this goal</label>
                    <div class="input-group">
                        <span class="input-group-text">$</span>
                        <input type="text" inputmode="decimal" class="form-control money-input"
                               id="goalFinishAmount" name="amount" data-closeout-amount required>
                    </div>
                </div>

                {{-- Only asked when a debt is named, because that is the only
                     branch with a counterparty. A goal spent on its own purpose
                     has nobody to settle with, so there is nothing a follow-up
                     could honestly say — see App\Enactment\CloseoutEnactment. --}}
                <fieldset class="mb-3 d-none" data-closeout-timing>
                    <legend class="form-label fw-bold fs-6">Has the payment already gone out?</legend>
                    <div class="form-check">
                        <input class="form-check-input" type="radio" name="already_paid" id="goalFinishPaidYes"
                               value="1" data-closeout-paid checked>
                        <label class="form-check-label" for="goalFinishPaidYes">
                            Yes &mdash; I am recording what happened
                        </label>
                    </div>
                    <div class="form-check">
                        <input class="form-check-input" type="radio" name="already_paid" id="goalFinishPaidNo"
                               value="0" data-closeout-paid>
                        <label class="form-check-label" for="goalFinishPaidNo">
                            Not yet &mdash; I am about to make it
                        </label>
                    </div>
                </fieldset>

                @if ($leftoverTargets !== [])
                    <div class="mb-3 d-none" data-closeout-leftover-field>
                        <label class="form-label fw-bold" for="goalFinishLeftover">
                            Move what is left over into
                        </label>
                        <select class="form-select" id="goalFinishLeftover" name="leftover_to">
                            <option value="">Leave it where it is</option>
                            @foreach ($leftoverTargets as $target)
                                <option value="{{ $target['id'] }}">{{ $target['name'] }}</option>
                            @endforeach
                        </select>
                        {{-- Linked goals are absent from this list on purpose:
                             their "saved so far" is a live SUM over accounts and
                             ignores the column this would write, so choosing one
                             would change nothing the reader can see. --}}
                        <div class="form-text">
                            Goals tracked by hand only &mdash; Finuoso cannot move money between
                            real accounts.
                        </div>
                    </div>
                @endif

                {{-- The confirm, in the same dialog rather than a handoff: the
                     figures move as the fields do, so a second modal would be
                     showing a snapshot of a form still being typed into. --}}
                <div class="border rounded p-3 bg-body-tertiary" data-closeout-preview hidden>
                    <p class="fw-bold mb-2">Finuoso will write</p>
                    <ul class="list-unstyled mb-0 small" data-closeout-lines></ul>
                    <p class="small text-body-secondary mb-0 mt-2" data-closeout-notes></p>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-success">Finish this goal</button>
            </div>
        </form>
    </div>
</div>
