{{--
    Marking a debt paid off.

    The mirror of the savings page's finish modal and deliberately the same
    shape, down to the data-closeout-* contract resources/js/closeout.js reads —
    one module serves both, so the two dialogs cannot drift into behaving
    differently about the same question.

    The goal picker is what makes this the fifth debt–savings contact. It is a
    moment rather than a link: this writes both records once and neither
    recomputes from the other afterwards, which is why it owes AccountLinkReleaser
    nothing. The list comes from App\Support\CloseoutPartners, never from reading
    SavingsGoal here — no debt page may do that. See the debt–savings contact rule.
--}}
<div class="modal fade" id="debtCloseoutModal" tabindex="-1" aria-hidden="true" data-bs-backdrop="static">
    <div class="modal-dialog modal-dialog-centered">
        <form class="modal-content" method="post" data-modal-form id="debtCloseoutForm"
              data-closeout="debt"
              data-preview-template="{{ route('debts.close.preview', ['debt' => '__ID__']) }}"
              data-action-template="{{ route('debts.close', ['debt' => '__ID__']) }}">
            @csrf
            <div class="modal-header">
                <h5 class="modal-title"><span data-closeout-subject>This debt</span> is paid off</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="mb-3" data-closeout-amount-field>
                    <label class="form-label fw-bold" for="debtCloseoutAmount">How much cleared it</label>
                    <div class="input-group">
                        <span class="input-group-text">$</span>
                        <input type="text" inputmode="decimal" class="form-control money-input"
                               id="debtCloseoutAmount" name="amount" data-closeout-amount required>
                    </div>
                </div>

                @if ($closeoutGoals !== [])
                    <div class="mb-3">
                        <label class="form-label fw-bold" for="debtCloseoutGoal">Where did it come from?</label>
                        <select class="form-select" id="debtCloseoutGoal" name="goal_id" data-closeout-goal>
                            <option value="">Somewhere Finuoso does not track</option>
                            @foreach ($closeoutGoals as $goal)
                                <option value="{{ $goal['id'] }}" data-saved="{{ \App\Support\Money::plain($goal['amount']) }}">
                                    {{ $goal['name'] }} &mdash; {{ Number::currency($goal['amount']) }}
                                </option>
                            @endforeach
                        </select>
                        {{-- Naming a goal finishes it too, which is the whole
                             point of asking: the money left it, and a goal that
                             went on reporting it would have Finuoso banding
                             savings that are gone. --}}
                        <div class="form-text">Choosing one finishes that goal as well.</div>
                    </div>
                @endif

                {{-- Always shown here: a debt close-out always has a counterparty,
                     which is exactly the condition the savings-side modal has to
                     check for. See App\Enactment\CloseoutEnactment. --}}
                <fieldset class="mb-3" data-closeout-timing>
                    <legend class="form-label fw-bold fs-6">Has the payment already gone out?</legend>
                    <div class="form-check">
                        <input class="form-check-input" type="radio" name="already_paid" id="debtCloseoutPaidYes"
                               value="1" data-closeout-paid checked>
                        <label class="form-check-label" for="debtCloseoutPaidYes">
                            Yes &mdash; I am recording what happened
                        </label>
                    </div>
                    <div class="form-check">
                        <input class="form-check-input" type="radio" name="already_paid" id="debtCloseoutPaidNo"
                               value="0" data-closeout-paid>
                        <label class="form-check-label" for="debtCloseoutPaidNo">
                            Not yet &mdash; I am about to make it
                        </label>
                    </div>
                </fieldset>

                <div class="border rounded p-3 bg-body-tertiary" data-closeout-preview hidden>
                    <p class="fw-bold mb-2">Finuoso will write</p>
                    <ul class="list-unstyled mb-0 small" data-closeout-lines></ul>
                    <p class="small text-body-secondary mb-0 mt-2" data-closeout-notes></p>
                </div>

                {{-- Filled from the row's data-debt-asset-note when this loan
                     paid for a home or car. Closing the debt does not touch the
                     asset, and this is the moment a reader would wonder. --}}
                <p class="small mb-0 mt-3" data-closeout-asset hidden></p>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-success">Mark it paid off</button>
            </div>
        </form>
    </div>
</div>
