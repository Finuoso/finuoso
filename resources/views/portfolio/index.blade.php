@extends('layouts.app')

@section('title', 'Finuoso: Portfolio Management')
@section('main-class', 'container-fluid container-cards')

@section('content')
@php($fmt = \App\Portfolio\Format::class)
@php($overview = $book->overview)
@include('portfolio.partials._header')

<x-flash-errors />

@if ($book->accounts->isEmpty())
    <div class="card">
        <div class="card-body text-center py-5">
            <h2 class="h5">No accounts yet</h2>
            <p class="text-muted mb-3">Add an investment account, list what it holds and the share of the account you want in each,
                and this page shows how far each one has drifted.</p>
            <a href="{{ route('portfolio.accounts') }}" class="btn btn-primary">Add an account</a>
        </div>
    </div>
@else
    <div class="row g-4 mb-4">
        <div class="col-lg-4">
            <div class="card h-100">
                <div class="card-header">Your target mix</div>
                <div class="card-body">
                    <form method="post" action="{{ route('portfolio.target') }}">
                        @csrf @method('PUT')
                        <label class="form-label fw-bold" for="portfolioTargetStocks">Stocks, across every account</label>
                        <div class="input-group">
                            <input type="text" inputmode="decimal" class="form-control" id="portfolioTargetStocks" name="stocks_pct"
                                   value="{{ old('stocks_pct', $fmt::input($book->target?->stocks_pct)) }}" placeholder="e.g. 80">
                            <span class="input-group-text">%</span>
                            <button type="submit" class="btn btn-outline-primary">Save</button>
                        </div>
                        <div class="form-text">Bonds and cash are the rest. Leave it blank to see your mix without a target.</div>
                    </form>
                </div>
            </div>
        </div>
        <div class="col-lg-8">
            <div class="card h-100">
                <div class="card-header">Where you stand</div>
                <div class="card-body">
                    <dl class="row mb-2">
                        <dt class="col-7 fw-normal text-muted">Across every account</dt>
                        <dd class="col-5 text-end mb-1"><x-money :amount="$overview->total" /></dd>
                        <dt class="col-7 fw-normal text-muted">In stocks</dt>
                        <dd class="col-5 text-end mb-1">{{ $fmt::pct($overview->actual) }}</dd>
                        @if ($overview->target !== null)
                            <dt class="col-7 fw-normal text-muted">Your target</dt>
                            <dd class="col-5 text-end mb-1">{{ $fmt::pct($overview->target) }}</dd>
                        @endif
                    </dl>
                    @if ($overview->stocksToMove !== null && $overview->total > 0)
                        @if (abs($overview->stocksToMove) < 1)
                            <p class="mb-0 text-success">Your mix is on target.</p>
                        @else
                            <p class="mb-0">To reach your target, you would {{ $overview->stocksToMove > 0 ? 'buy' : 'sell' }} about
                                <x-money :amount="abs($overview->stocksToMove)" :precision="0" /> of stocks across your accounts
                                ({{ $fmt::points(abs($overview->gap)) }} {{ $overview->gap > 0 ? 'under' : 'over' }}).
                                Each account's own targets decide which holdings.</p>
                        @endif
                    @endif
                </div>
            </div>
        </div>
    </div>

    <div class="card mb-4">
        <div class="card-header section-head">
            <span>Stocks and bonds by account</span>
            <a href="{{ route('portfolio.accounts') }}" class="btn btn-sm btn-outline-primary">Manage accounts</a>
        </div>
        <div class="table-responsive">
            <table class="table mb-0 align-middle">
                <thead>
                    <tr>
                        <th>Account</th>
                        <th class="text-end">Stocks</th>
                        <th class="text-end">Bonds and cash</th>
                        <th class="text-end">Total</th>
                        <th class="text-end">% stocks</th>
                        <th class="text-end">% bonds and cash</th>
                        <th class="text-end">Trades to make</th>
                    </tr>
                </thead>
                @foreach ($overview->groups as $group => $info)
                    <tbody>
                        @if ($overview->hasGroups())
                            <tr class="table-light"><th colspan="7">{{ $group === '' ? 'No group' : $group }}</th></tr>
                        @endif
                        @foreach ($info['accounts'] as $row)
                            @php($r = $row['rebalance'])
                            @php($model = $book->accounts->firstWhere('name', $row['name']))
                            <tr>
                                <td><a href="{{ route('portfolio.accounts.show', $model) }}">{{ $row['name'] }}</a></td>
                                <td class="text-end"><x-money :amount="$r->stocks" /></td>
                                <td class="text-end"><x-money :amount="$r->bondsAndCash" /></td>
                                <td class="text-end"><x-money :amount="$r->total" /></td>
                                <td class="text-end">{{ $fmt::pct($r->total > 0 ? $r->stocks / $r->total : null) }}</td>
                                <td class="text-end">{{ $fmt::pct($r->total > 0 ? $r->bondsAndCash / $r->total : null) }}</td>
                                <td class="text-end">{{ count($r->trades()) ?: "\u{2014}" }}</td>
                            </tr>
                        @endforeach
                        @if ($overview->hasGroups() && count($info['accounts']) > 1)
                            <tr class="fw-semibold">
                                <td>{{ $group === '' ? 'No group' : $group }} total</td>
                                <td class="text-end"><x-money :amount="$info['stocks']" /></td>
                                <td class="text-end"><x-money :amount="$info['total'] - $info['stocks']" /></td>
                                <td class="text-end"><x-money :amount="$info['total']" /></td>
                                <td class="text-end">{{ $fmt::pct($info['total'] > 0 ? $info['stocks'] / $info['total'] : null) }}</td>
                                <td class="text-end">{{ $fmt::pct($info['total'] > 0 ? 1 - $info['stocks'] / $info['total'] : null) }}</td>
                                <td></td>
                            </tr>
                        @endif
                    </tbody>
                @endforeach
                <tfoot class="table-group-divider">
                    <tr class="fw-semibold">
                        <td>All accounts</td>
                        <td class="text-end"><x-money :amount="$overview->stocks" /></td>
                        <td class="text-end"><x-money :amount="$overview->total - $overview->stocks" /></td>
                        <td class="text-end"><x-money :amount="$overview->total" /></td>
                        <td class="text-end">{{ $fmt::pct($overview->actual) }}</td>
                        <td class="text-end">{{ $fmt::pct($overview->actual === null ? null : 1 - $overview->actual) }}</td>
                        <td></td>
                    </tr>
                </tfoot>
            </table>
        </div>
        <div class="card-footer small text-muted">Cash in an account counts with bonds. A holding's class is whatever you set on it.</div>
    </div>

    @if ($book->repeated !== [])
        <div class="card">
            <div class="card-header">Held in more than one account</div>
            <ul class="list-group list-group-flush">
                @foreach ($book->repeated as $symbol => $where)
                    <li class="list-group-item"><span class="fw-semibold">{{ $symbol }}</span> is in {{ implode(', ', $where) }}.</li>
                @endforeach
            </ul>
            <div class="card-footer small text-muted">Worth a look if you mean each account to hold different things: the same holding in several places is one bet made several times.</div>
        </div>
    @endif
@endif
@endsection
