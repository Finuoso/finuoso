@extends('layouts.app')

@section('title', 'Finuoso: '.$account->name.' · Portfolio Management')
@section('main-class', 'container-fluid container-grid')

@section('content')
@php($fmt = \App\Portfolio\Format::class)
@php($r = $rebalance)
@php($bySleeve = collect($r->lines)->reject->selling->groupBy('sleeve'))
@php($holdings = $account->holdings->keyBy('id'))
@include('portfolio.partials._header')

<x-flash-errors />

<div class="section-head mb-3">
    <h2 class="h4 mb-0">{{ $account->name }}
        @if ($account->group_name)<span class="badge text-bg-light border fw-normal">{{ $account->group_name }}</span>@endif
    </h2>
    <a href="{{ route('portfolio.accounts') }}" class="btn btn-sm btn-outline-secondary">All accounts</a>
</div>

<div class="row g-3 mb-4">
    <div class="col-6 col-md-3"><div class="card h-100"><div class="card-body">
        <div class="small text-muted">Account total</div><div class="fs-5 fw-semibold"><x-money :amount="$r->total" /></div>
    </div></div></div>
    <div class="col-6 col-md-3"><div class="card h-100"><div class="card-body">
        <div class="small text-muted">Cash</div><div class="fs-5 fw-semibold"><x-money :amount="$r->cash" /></div>
        <div class="small text-muted">{{ $fmt::pct($r->cashActual) }} against {{ $fmt::pct($r->cashTarget) }}</div>
    </div></div></div>
    <div class="col-6 col-md-3"><div class="card h-100"><div class="card-body">
        <div class="small text-muted">Threshold</div><div class="fs-5 fw-semibold">{{ $fmt::input($account->trade_threshold_pct) }} pts</div>
    </div></div></div>
    <div class="col-6 col-md-3"><div class="card h-100"><div class="card-body">
        <div class="small text-muted">Trades to make</div><div class="fs-5 fw-semibold">{{ count($r->trades()) }}</div>
    </div></div></div>
</div>

@if ($r->overTarget())
    <div class="alert alert-warning">Your targets in this account add up to {{ $fmt::pct($r->targetsTotal) }}, more than the whole account.
        The trades below would need more money than the account has.</div>
@endif

@if ($r->trades() !== [])
    <div class="card mb-4">
        <div class="card-header">To get back to your targets</div>
        <ul class="list-group list-group-flush">
            @foreach ($r->trades() as $line)
                <li class="list-group-item d-flex flex-wrap justify-content-between gap-2">
                    <span>
                        @if ($line->selling)
                            Sell all {{ $fmt::shares($line->shares) }} shares of <span class="fw-semibold">{{ $line->label() }}</span>
                            <span class="text-muted">(no longer in your targets)</span>
                        @elseif ($line->wholeShares !== 0)
                            {{ $line->tradeAmount > 0 ? 'Buy' : 'Sell' }} {{ number_format(abs($line->wholeShares)) }} {{ abs($line->wholeShares) === 1 ? 'share' : 'shares' }}
                            of <span class="fw-semibold">{{ $line->label() }}</span>
                        @else
                            {{ $line->tradeAmount > 0 ? 'Buy' : 'Sell' }} <x-money :amount="abs($line->tradeAmount)" /> of <span class="fw-semibold">{{ $line->label() }}</span>
                        @endif
                    </span>
                    <span class="text-muted text-nowrap">about <x-money :amount="abs($line->tradeAmount)" :precision="0" /> at <x-money :amount="$line->price" /></span>
                </li>
            @endforeach
        </ul>
        <div class="card-footer small text-muted">
            Buys come to <x-money :amount="$r->buys" :precision="0" /> and sales to <x-money :amount="$r->sells" :precision="0" />,
            @if ($r->cashAfter >= 0)
                leaving about <x-money :amount="$r->cashAfter" :precision="0" /> in cash.
            @else
                which is <x-money :amount="abs($r->cashAfter)" :precision="0" /> more than your cash and sales provide.
            @endif
            Prices are the ones you typed; check them before you place an order. This is arithmetic, not advice.
        </div>
    </div>
@endif

<div class="card mb-4">
    <div class="card-header">What it holds</div>
    @if ($account->holdings->isEmpty())
        <div class="card-body text-muted">Nothing listed yet. Add the first holding below.</div>
    @else
        <div class="table-responsive">
            <table class="table mb-0 align-middle">
                <thead>
                    <tr>
                        <th>Holding</th>
                        <th class="text-end">Shares</th>
                        <th class="text-end">Price</th>
                        <th class="text-end">Value</th>
                        <th class="text-end">Gain</th>
                        <th class="text-end">Actual</th>
                        <th class="text-end">Target</th>
                        <th class="text-end">Drift</th>
                    </tr>
                </thead>
                @foreach ($bySleeve as $sleeve => $lines)
                    @php($s = $r->sleeves[$sleeve])
                    <tbody>
                        <tr class="table-light fw-semibold">
                            <td>{{ $sleeve }}</td>
                            <td></td><td></td>
                            <td class="text-end"><x-money :amount="$s['value']" /></td>
                            <td></td>
                            <td class="text-end">{{ $fmt::pct($s['actual']) }}</td>
                            <td class="text-end">{{ $fmt::pct($s['target']) }}</td>
                            <td class="text-end">{{ $fmt::points($s['target'] - $s['actual']) }}</td>
                        </tr>
                        @foreach ($lines as $line)
                            @php($model = $holdings[$line->id] ?? null)
                            <tr>
                                <td>
                                    @if ($line->symbol)<span class="fw-semibold">{{ $line->symbol }}</span> @endif{{ $line->name }}
                                    <div class="small text-muted">{{ \App\Enums\AssetClass::from($line->assetClass)->label() }}</div>
                                </td>
                                <td class="text-end">{{ $fmt::shares($line->shares) }}</td>
                                <td class="text-end text-nowrap"><x-money :amount="$line->price" />
                                    @if ($model?->price_on)<div class="small text-muted">{{ $model->price_on->format('M j, Y') }}</div>@endif</td>
                                <td class="text-end"><x-money :amount="$line->value" /></td>
                                <td class="text-end text-nowrap">@if ($line->gain !== null)<x-money :amount="$line->gain" />@if ($line->gainPct !== null)<div class="small text-muted">{{ $fmt::signedPct($line->gainPct) }}</div>@endif @else<span class="text-muted">&mdash;</span>@endif</td>
                                <td class="text-end">{{ $fmt::pct($line->actual) }}</td>
                                <td class="text-end">{{ $fmt::pct($line->target) }}</td>
                                <td @class(['text-end', 'fw-semibold text-warning-emphasis' => $line->trade])>{{ $fmt::points($line->drift) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                @endforeach
                @if ($r->sellList() !== [])
                    <tbody>
                        <tr class="table-light fw-semibold"><td colspan="8">Sell list: no longer in your targets</td></tr>
                        @foreach ($r->sellList() as $line)
                            <tr>
                                <td>@if ($line->symbol)<span class="fw-semibold">{{ $line->symbol }}</span> @endif{{ $line->name }}</td>
                                <td class="text-end">{{ $fmt::shares($line->shares) }}</td>
                                <td class="text-end"><x-money :amount="$line->price" /></td>
                                <td class="text-end"><x-money :amount="$line->value" /></td>
                                <td class="text-end">@if ($line->gain !== null)<x-money :amount="$line->gain" />@else<span class="text-muted">&mdash;</span>@endif</td>
                                <td class="text-end">{{ $fmt::pct($line->actual) }}</td>
                                <td class="text-end">0.00%</td>
                                <td class="text-end">{{ $fmt::points($line->drift) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                @endif
                <tfoot class="table-group-divider">
                    <tr>
                        <td>Cash</td><td></td><td></td>
                        <td class="text-end"><x-money :amount="$r->cash" /></td><td></td>
                        <td class="text-end">{{ $fmt::pct($r->cashActual) }}</td>
                        <td class="text-end">{{ $fmt::pct($r->cashTarget) }}</td>
                        <td class="text-end">{{ $fmt::points($r->cashTarget - $r->cashActual) }}</td>
                    </tr>
                    <tr class="fw-semibold">
                        <td>Total</td><td></td><td></td>
                        <td class="text-end"><x-money :amount="$r->total" /></td><td></td>
                        <td class="text-end">100.00%</td>
                        <td class="text-end">{{ $fmt::pct($r->targetsTotal + $r->cashTarget) }}</td>
                        <td></td>
                    </tr>
                </tfoot>
            </table>
        </div>
        <div class="card-footer small text-muted">Drift is target less actual, in percentage points of the whole account. Past the threshold it is in bold, and the holding is on the list of trades above.</div>
    @endif
</div>

@if ($account->holdings->isNotEmpty())
    <div class="card mb-4">
        <div class="card-header">Edit holdings</div>
        <div class="table-responsive">
            <table class="table table-sm mb-0 align-middle table-stack-lg">
                <thead>
                    {{-- A field takes no width of its own, so each heading sets its column's. Stacked, the headings go and so do the widths. --}}
                    <tr>
                        <th style="min-width: 7.5rem;">Sleeve</th>
                        <th style="min-width: 6.5rem;">Class</th>
                        <th style="min-width: 6rem;">Symbol</th>
                        <th style="min-width: 13rem;">Name</th>
                        <th style="min-width: 6rem;">Shares</th>
                        <th style="min-width: 6rem;">Price</th>
                        <th style="min-width: 9rem;">Price date</th>
                        <th style="min-width: 6rem;">Cost per share</th>
                        <th style="min-width: 5.5rem;">Target %</th>
                        <th class="text-end">Actions</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($account->holdings as $holding)
                        @php($f = 'portfolioHolding'.$holding->id)
                        <tr>
                            <td class="stack-half" data-label="Sleeve"><input type="text" class="form-control form-control-sm" name="sleeve" form="{{ $f }}" value="{{ $holding->sleeve }}" maxlength="40" required list="portfolioSleeves" aria-label="Sleeve"></td>
                            <td class="stack-half" data-label="Class"><select class="form-select form-select-sm" name="asset_class" form="{{ $f }}" aria-label="Class">
                                @foreach ($classes as $class)<option value="{{ $class->value }}" @selected($holding->asset_class === $class)>{{ $class->label() }}</option>@endforeach
                            </select></td>
                            <td data-label="Symbol"><input type="text" class="form-control form-control-sm" name="symbol" form="{{ $f }}" value="{{ $holding->symbol }}" maxlength="16" aria-label="Symbol" data-allow-digits></td>
                            <td data-label="Name"><input type="text" class="form-control form-control-sm" name="name" form="{{ $f }}" value="{{ $holding->name }}" maxlength="80" required aria-label="Name"></td>
                            <td class="stack-half" data-label="Shares"><input type="text" inputmode="decimal" class="form-control form-control-sm text-end" name="shares" form="{{ $f }}" value="{{ $fmt::input($holding->shares) }}" required aria-label="Shares"></td>
                            <td class="stack-half" data-label="Price"><input type="text" inputmode="decimal" class="form-control form-control-sm text-end" name="price" form="{{ $f }}" value="{{ $fmt::input($holding->price) }}" required aria-label="Price"></td>
                            <td class="stack-half" data-label="Price date"><input type="date" class="form-control form-control-sm" name="price_on" form="{{ $f }}" value="{{ $holding->price_on?->toDateString() }}" aria-label="Price date"></td>
                            <td class="stack-half" data-label="Cost per share"><input type="text" inputmode="decimal" class="form-control form-control-sm text-end" name="cost_per_share" form="{{ $f }}" value="{{ $fmt::input($holding->cost_per_share) }}" aria-label="Cost per share"></td>
                            <td class="stack-half" data-label="Target %"><input type="text" inputmode="decimal" class="form-control form-control-sm text-end" name="target_pct" form="{{ $f }}" value="{{ $fmt::input($holding->target_pct) }}" required aria-label="Target percent"></td>
                            <td class="text-end text-nowrap stack-actions">
                                <form method="post" id="{{ $f }}" class="d-inline" action="{{ route('portfolio.holdings.update', $holding) }}">
                                    @csrf @method('PUT')
                                    <button type="submit" class="btn btn-sm btn-outline-primary">Save</button>
                                </form>
                                <form method="post" class="d-inline" action="{{ route('portfolio.holdings.destroy', $holding) }}"
                                      data-confirm="Remove {{ $holding->symbol ?: $holding->name }} from {{ $account->name }}? To show it as sold out of, set its target to 0 instead.">
                                    @csrf @method('DELETE')
                                    <button type="submit" class="btn btn-sm btn-outline-danger">Remove</button>
                                </form>
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <div class="card-footer small text-muted">A target of 0 puts a holding on the sell list. Targets are shares of the whole account, cash included, and whatever they leave is your cash target.</div>
    </div>
@endif

<datalist id="portfolioSleeves">
    @foreach (array_unique(array_merge(['Stocks', 'Bonds'], $book->sleeves())) as $sleeveName)
        <option value="{{ $sleeveName }}"></option>
    @endforeach
</datalist>

<div class="row g-4">
    <div class="col-lg-7">
        <div class="card h-100">
            <div class="card-header">Add a holding</div>
            <div class="card-body">
                <form method="post" action="{{ route('portfolio.holdings.store', $account) }}" class="row g-2">
                    @csrf
                    <div class="col-sm-4">
                        <label class="form-label fw-bold" for="holdingSleeve">Sleeve</label>
                        <input type="text" class="form-control" id="holdingSleeve" name="sleeve" maxlength="40" required list="portfolioSleeves" value="{{ old('sleeve', 'Stocks') }}">
                    </div>
                    <div class="col-sm-4">
                        <label class="form-label fw-bold" for="holdingClass">Class</label>
                        <select class="form-select" id="holdingClass" name="asset_class">
                            @foreach ($classes as $class)<option value="{{ $class->value }}" @selected(old('asset_class') === $class->value)>{{ $class->label() }}</option>@endforeach
                        </select>
                    </div>
                    <div class="col-sm-4">
                        <label class="form-label fw-bold" for="holdingSymbol">Symbol</label>
                        <input type="text" class="form-control" id="holdingSymbol" name="symbol" maxlength="16" placeholder="Optional" value="{{ old('symbol') }}" data-allow-digits>
                    </div>
                    <div class="col-12">
                        <label class="form-label fw-bold" for="holdingName">Name</label>
                        <input type="text" class="form-control" id="holdingName" name="name" maxlength="80" required placeholder="e.g. Total Stock Market Index Fund" value="{{ old('name') }}">
                    </div>
                    <div class="col-sm-3">
                        <label class="form-label fw-bold" for="holdingShares">Shares</label>
                        <input type="text" inputmode="decimal" class="form-control" id="holdingShares" name="shares" required value="{{ old('shares') }}">
                    </div>
                    <div class="col-sm-3">
                        <label class="form-label fw-bold" for="holdingPrice">Price</label>
                        <input type="text" inputmode="decimal" class="form-control money-input" id="holdingPrice" name="price" required value="{{ old('price') }}">
                    </div>
                    <div class="col-sm-3">
                        <label class="form-label fw-bold" for="holdingCost">Cost per share</label>
                        <input type="text" inputmode="decimal" class="form-control money-input" id="holdingCost" name="cost_per_share" placeholder="Optional" value="{{ old('cost_per_share') }}">
                    </div>
                    <div class="col-sm-3">
                        <label class="form-label fw-bold" for="holdingTarget">Target %</label>
                        <input type="text" inputmode="decimal" class="form-control" id="holdingTarget" name="target_pct" required value="{{ old('target_pct') }}">
                    </div>
                    <div class="col-sm-4">
                        <label class="form-label fw-bold" for="holdingPriceOn">Price date</label>
                        <input type="date" class="form-control" id="holdingPriceOn" name="price_on" value="{{ old('price_on', \App\Support\UserClock::today()->toDateString()) }}">
                    </div>
                    <div class="col-sm-8 d-flex align-items-end justify-content-end">
                        <button type="submit" class="btn btn-primary">Add holding</button>
                    </div>
                    <div class="col-12 form-text">A workplace plan fund with no price per share can use a price of 1 and its dollar value as the shares.</div>
                </form>
            </div>
        </div>
    </div>
    <div class="col-lg-5">
        <div class="card h-100">
            <div class="card-header">Account settings</div>
            <div class="card-body">
                <form method="post" action="{{ route('portfolio.accounts.update', $account) }}" class="row g-2">
                    @csrf @method('PUT')
                    <div class="col-12">
                        <label class="form-label fw-bold" for="accountName">Name</label>
                        <input type="text" class="form-control" id="accountName" name="name" maxlength="80" required value="{{ old('name', $account->name) }}">
                    </div>
                    <div class="col-sm-6">
                        <label class="form-label fw-bold" for="accountGroup">Group</label>
                        <input type="text" class="form-control" id="accountGroup" name="group_name" maxlength="40" placeholder="Optional" value="{{ old('group_name', $account->group_name) }}">
                    </div>
                    <div class="col-sm-3">
                        <label class="form-label fw-bold" for="accountThreshold">Threshold</label>
                        <input type="text" inputmode="decimal" class="form-control" id="accountThreshold" name="trade_threshold_pct" value="{{ old('trade_threshold_pct', $fmt::input($account->trade_threshold_pct)) }}">
                    </div>
                    <div class="col-sm-3">
                        <label class="form-label fw-bold" for="accountCash">Cash</label>
                        <input type="text" inputmode="decimal" class="form-control money-input" id="accountCash" name="cash" value="{{ old('cash', number_format((float) $account->cash, 2, '.', '')) }}">
                    </div>
                    <div class="col-12">
                        <label class="form-label fw-bold" for="accountNote">How you trade this account</label>
                        <textarea class="form-control" id="accountNote" name="note" rows="3" maxlength="5000" placeholder="Optional notes to yourself">{{ old('note', $account->note) }}</textarea>
                    </div>
                    <div class="col-12 d-flex flex-wrap justify-content-between gap-2 mt-3">
                        <button type="submit" class="btn btn-primary">Save settings</button>
                    </div>
                </form>
                <form method="post" class="mt-2 text-end" action="{{ route('portfolio.accounts.destroy', $account) }}"
                      data-confirm="Delete {{ $account->name }} and its {{ $account->holdings->count() }} holdings?">
                    @csrf @method('DELETE')
                    <button type="submit" class="btn btn-sm btn-outline-danger">Delete account</button>
                </form>
            </div>
        </div>
    </div>
</div>
@endsection
