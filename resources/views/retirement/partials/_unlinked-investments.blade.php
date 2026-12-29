{{-- Investment ledgers no retirement account is linked to, each with the three
     things it can be, and what each does to the figures. The reader chooses:
     every select opens on its placeholder, and nothing here may preselect, sort
     or mark an account by its name or balance. See the ledger link rule in
     docs/retirement-rules.md. --}}
<div class="card mb-4" id="unlinkedInvestments">
    <div class="card-header">Investment accounts not linked to a retirement account</div>
    <div class="card-body">
        <p class="mb-2">
            An account you entered both as an investment account and here counts twice in your net worth
            until you link the two. Say what each of these is:
        </p>
        <ul class="mb-0">
            <li><strong>Already in the table above:</strong> choose which one, and link it. Net worth counts it
                once, under Retirement. Its balance comes from the ledger, in place of the one you typed.</li>
            <li><strong>For retirement, but not in the table:</strong> add it. Net worth counts it once, under
                Retirement, and your projections include it.</li>
            <li><strong>Not for retirement:</strong> net worth counts it once, under Accounts, and your
                projections leave it out.</li>
        </ul>
    </div>
    <ul class="list-group list-group-flush" data-unlinked-investments>
        @foreach ($unlinkedLedgers as $ledger)
            <li class="list-group-item d-flex flex-column flex-lg-row justify-content-lg-between align-items-lg-center gap-2 gap-lg-3">
                <span>{{ $ledger->name }}
                    <span class="d-block small text-body-secondary"><x-money :amount="$ledger->heldBalance()" /></span></span>
                <div class="d-flex flex-column flex-md-row gap-2">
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
                    @include('retirement.partials._ledger-answers')
                </div>
            </li>
        @endforeach
    </ul>
</div>
