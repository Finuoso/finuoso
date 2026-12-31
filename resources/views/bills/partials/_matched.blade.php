{{-- The transaction that paid a date, for its last answer's line. --}}
@if ($answered->transaction && $accounts->contains($answered->transaction->account_id))
    <a href="{{ route('ledger.index', [$answered->transaction->account_id, 'highlight' => $answered->transaction_id]) }}"
       aria-label="See the transaction for {{ $bill->name }}">See it</a>
@endif
