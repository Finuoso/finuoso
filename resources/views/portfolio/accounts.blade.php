@extends('layouts.app')

@section('title', 'Finuoso: Portfolio Management')
@section('main-class', 'container-fluid container-cards')

@section('content')
@php($fmt = \App\Portfolio\Format::class)
@include('portfolio.partials._header')

<x-flash-errors />

<div class="card mb-4">
    <div class="card-header">Your accounts</div>
    @if ($book->accounts->isEmpty())
        <div class="card-body text-muted">No accounts yet. Add your first one below.</div>
    @else
        <div class="table-responsive">
            <table class="table mb-0 align-middle">
                <thead>
                    <tr><th>Account</th><th>Group</th><th class="text-end">Holdings</th><th class="text-end">Total</th><th class="text-end">Threshold</th><th class="text-end">Trades to make</th></tr>
                </thead>
                <tbody>
                    @foreach ($book->accounts as $account)
                        @php($r = $book->rebalances[$account->id])
                        <tr>
                            <td><a href="{{ route('portfolio.accounts.show', $account) }}">{{ $account->name }}</a></td>
                            <td>{{ $account->group_name ?? "\u{2014}" }}</td>
                            <td class="text-end">{{ $account->holdings->count() }}</td>
                            <td class="text-end"><x-money :amount="$r->total" /></td>
                            <td class="text-end">{{ $fmt::input($account->trade_threshold_pct) }} pts</td>
                            <td class="text-end">{{ count($r->trades()) ?: "\u{2014}" }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>

<div class="card">
    <div class="card-header">Add an account</div>
    <div class="card-body">
        <form method="post" action="{{ route('portfolio.accounts.store') }}" class="row g-3 align-items-end">
            @csrf
            <div class="col-md-4">
                <label class="form-label fw-bold" for="portfolioAccountName">Name</label>
                <input type="text" class="form-control" id="portfolioAccountName" name="name" maxlength="80"
                       placeholder="e.g. Brokerage A" value="{{ old('name') }}" required>
            </div>
            <div class="col-md-3">
                <label class="form-label fw-bold" for="portfolioAccountGroup">Group</label>
                <input type="text" class="form-control" id="portfolioAccountGroup" name="group_name" maxlength="40"
                       placeholder="Optional, e.g. Retirement" value="{{ old('group_name') }}" list="portfolioGroups">
                <datalist id="portfolioGroups">
                    @foreach ($book->accounts->pluck('group_name')->filter()->unique() as $group)
                        <option value="{{ $group }}"></option>
                    @endforeach
                </datalist>
            </div>
            <div class="col-md-2">
                <label class="form-label fw-bold" for="portfolioAccountThreshold">Threshold</label>
                <div class="input-group">
                    <input type="text" inputmode="decimal" class="form-control" id="portfolioAccountThreshold" name="trade_threshold_pct"
                           value="{{ old('trade_threshold_pct', '2') }}">
                    <span class="input-group-text">pts</span>
                </div>
            </div>
            <div class="col-md-2">
                <label class="form-label fw-bold" for="portfolioAccountCash">Cash</label>
                <input type="text" inputmode="decimal" class="form-control money-input" id="portfolioAccountCash" name="cash"
                       value="{{ old('cash') }}" placeholder="0.00">
            </div>
            <div class="col-md-1 text-end">
                <button type="submit" class="btn btn-primary">Add</button>
            </div>
            <div class="col-12 form-text mt-1">The threshold is how far, in percentage points of the account, a holding may drift from its target before it is worth a trade.
                A higher one means fewer, larger trades. Cash is money in the account that is not invested.</div>
        </form>
    </div>
</div>
@endsection
