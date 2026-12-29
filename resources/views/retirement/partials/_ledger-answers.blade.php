{{-- The two answers an unlinked investment ledger always has: it belongs in the
     planner and is not there yet, or it is not retirement money. Expects $ledger. --}}
<div class="d-flex flex-wrap gap-2">
    <button type="button" class="btn btn-sm btn-outline-primary"
            data-bs-toggle="modal" data-bs-target="#accountModal"
            data-mode="new" data-ledger="{{ $ledger->id }}"
            aria-label="Add {{ $ledger->name }} to the retirement planner">Add</button>
    <form method="post" action="{{ route('retirement.accounts.decline') }}">
        @csrf
        <input type="hidden" name="account_id" value="{{ $ledger->id }}">
        <button type="submit" class="btn btn-sm btn-outline-secondary"
                aria-label="{{ $ledger->name }} is not for retirement">Not for retirement</button>
    </form>
</div>
