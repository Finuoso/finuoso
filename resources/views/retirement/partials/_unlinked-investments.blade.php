{{-- Investment ledgers no retirement account is linked to, each with a picker.
     The reader chooses: every select opens on its placeholder, and nothing here
     may preselect, sort or mark an account by its name or balance. See the ledger
     link rule in docs/retirement-rules.md. --}}
<div class="card mb-4" id="unlinkedInvestments">
    <div class="card-header">Investment accounts not linked to a retirement account</div>
    <div class="card-body">
        <p class="mb-2">
            An account you entered both as an investment account and here counts twice in your net worth
            until you link the two. If one of these is also in the table above, choose which one it is.
            If it is not, leave it as it is.
        </p>
        <p class="mb-0 small text-body-secondary">
            Once linked, the retirement account takes its balance from the investment account’s ledger, in
            place of the one you typed. To undo it, edit the retirement account and choose none.
        </p>
    </div>
    <ul class="list-group list-group-flush" data-unlinked-investments>
        @foreach ($unlinkedLedgers as $ledger)
            <li class="list-group-item d-flex flex-column flex-md-row justify-content-md-between align-items-md-center gap-2 gap-md-3">
                <span>{{ $ledger->name }}
                    <span class="d-block small text-body-secondary"><x-money :amount="$ledger->heldBalance()" /></span></span>
                <form class="d-flex gap-2" method="post" action="{{ route('retirement.accounts.link') }}">
                    @csrf
                    <input type="hidden" name="account_id" value="{{ $ledger->id }}">
                    <select class="form-select form-select-sm" name="retirement_account_id" required
                            aria-label="Retirement account that is the same as {{ $ledger->name }}">
                        <option value="">Choose an account</option>
                        @foreach ($unlinkedRetirement as $account)
                            <option value="{{ $account->id }}">{{ $account->name }} (<x-money :amount="$account->balance" />)</option>
                        @endforeach
                    </select>
                    <button type="submit" class="btn btn-sm btn-outline-primary" aria-label="Link {{ $ledger->name }}">Link</button>
                </form>
            </li>
        @endforeach
    </ul>
</div>
