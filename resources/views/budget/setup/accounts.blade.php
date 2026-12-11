@extends('layouts.app')

@section('title', 'Finuoso: Set up — accounts')

@section('content')
{{-- Up to StarterSetup::ACCOUNT_ROWS accounts, each a name, a type and what it
     holds today. Each row's placeholder comes from that constant, the same entry
     its type starts on. Optional: a row left unnamed is not created, and the Accounts
     page adds more, an institution and a different start date. --}}
@include('budget.setup._frame')

<form method="POST" action="{{ route('budget.setup.step') }}">
    @csrf
    @include('wizards._next-step')
    @include('wizards._carry', ['fields' => $carry])

    <h2 class="h5">Your accounts</h2>
    <p class="text-body-secondary">Add the accounts you want a ledger of transactions for, such as your main
        checking account and a credit card. There is room for three here; if you have more, start with
        these and add the rest from the Accounts page once you finish. This is optional, so leave it blank
        to skip.</p>

    <div class="card mb-3">
        <ul class="list-group list-group-flush">
            @foreach ($state['accounts'] as $row => $account)
                <li class="list-group-item">
                    <div class="row g-2 align-items-end">
                        <div class="col-md-5">
                            <label class="form-label small mb-1" for="account{{ $row }}name">Name</label>
                            <input type="text" class="form-control" id="account{{ $row }}name" maxlength="60"
                                   name="accounts[{{ $row }}][name]" value="{{ $account['name'] }}"
                                   placeholder="{{ App\BudgetPlanning\StarterSetup::ACCOUNT_ROWS[$row]['placeholder'] }}">
                        </div>
                        <div class="col-6 col-md-3">
                            <label class="form-label small mb-1" for="account{{ $row }}type">Type</label>
                            <select class="form-select" id="account{{ $row }}type" name="accounts[{{ $row }}][type]">
                                @foreach (App\Enums\AccountType::cases() as $type)
                                    <option value="{{ $type->value }}" @selected($account['type'] === $type)>{{ $type->label() }}</option>
                                @endforeach
                            </select>
                        </div>
                        <div class="col-6 col-md-4">
                            <label class="form-label small mb-1" for="account{{ $row }}balance">Balance today</label>
                            <div class="input-group">
                                <span class="input-group-text">$</span>
                                <input type="text" inputmode="decimal" class="form-control" id="account{{ $row }}balance"
                                       name="accounts[{{ $row }}][balance]" value="{{ $account['balance'] }}">
                            </div>
                        </div>
                    </div>
                </li>
            @endforeach
        </ul>
    </div>
    <p class="small text-body-secondary">For a credit card, enter what you owe today, as the Accounts page asks
        for it; enter it as negative if the card is in credit instead.</p>
    {{-- Not "it can fill these ledgers": a feed's first link pre-picks only a
         ledger of the same name, and a first feed into a ledger opened at
         today's balance brings its history in on top of that balance (ROADMAP,
         bank sync). Creating its own ledger is the path that agrees with the bank. --}}
    @if (\App\Support\CurrentUser::canConnectBank())
        <p class="small text-body-secondary" id="setupBankHint">Prefer your transactions to arrive on their own?
            Connect a bank from Accounts once you finish; it can make its own ledgers.</p>
    @endif

    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 my-4">
        @include('wizards._back')
        <button type="submit" class="btn btn-primary">{{ $step->nextLabel() }}</button>
    </div>
</form>
@endsection
