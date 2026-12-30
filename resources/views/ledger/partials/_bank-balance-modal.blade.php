{{-- "Doesn't match your bank?": the bank's figure in, the starting balance moved to
     fit (the set-from-bank rule in docs/bank-sync-rules.md). bank-balance.js fetches
     what it compares as it opens and says what will change before the save. --}}
@php($cash = $account->type === \App\Enums\AccountType::Cash)
<div class="modal fade" id="bankBalanceModal" tabindex="-1" aria-hidden="true" aria-labelledby="bankBalanceTitle"
     data-url="{{ route('ledger.balance.show', $account) }}" data-owed="{{ $account->type->isLiability() ? '1' : '' }}">
    <div class="modal-dialog modal-dialog-centered">
        <form class="modal-content" method="post" data-modal-form id="bankBalanceForm" action="{{ route('ledger.balance.update', $account) }}">
            @csrf @method('PUT')
            <input type="hidden" name="cleared" id="bankBalanceCleared">
            <div class="modal-header">
                <h5 class="modal-title" id="bankBalanceTitle">{{ $cash ? 'Doesn’t match your cash?' : 'Doesn’t match your bank?' }}</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <p class="mb-0" id="bankBalanceNotice" role="status"></p>
                <div class="d-none" id="bankBalanceFields">
                    <p class="small d-none" id="bankBalanceHeld">
                        <span></span> <a href="{{ route('bank-review.index') }}">Review them first</a>. Adding a transaction later can count it twice if the bank balance already includes it.
                    </p>
                    <label class="form-label fw-bold" for="bankBalance">{{ $cash ? 'Cash you have' : ($account->type->isLiability() ? 'What your bank says you owe' : 'Your bank’s balance') }}
                        <span id="bankBalanceDay">today</span></label>
                    <div class="input-group"><span class="input-group-text">$</span>
                        <input type="text" inputmode="decimal" class="form-control money-input" id="bankBalance" name="bank_balance"
                               autocomplete="off" required aria-describedby="bankBalanceEffect"></div>
                    <button type="button" class="btn btn-sm btn-link p-0 mt-1 d-none" id="bankBalanceUse"></button>
                    <div class="mt-3" id="bankBalanceEffect" aria-live="polite"></div>
                    <p class="small text-body-secondary mt-3 mb-0">If a transaction is missing or entered twice, fix that first. Setting the balance doesn’t add or remove transactions.</p>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary" id="bankBalanceSave" disabled>Set Balance</button>
            </div>
        </form>
    </div>
</div>
