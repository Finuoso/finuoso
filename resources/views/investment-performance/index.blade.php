@extends('layouts.app')

@section('title', 'Finuoso: Investment Performance')
@section('main-class', 'container-fluid container-cards')

@section('content')
@php($pct = fn (?float $r) => \App\InvestmentPerformance\Percent::format($r))
@php($benchmark = $book->benchmark())
@include('investment-performance.partials._header')

<x-flash-errors />

@if ($book->isEmpty())
    <div class="card">
        <div class="card-body text-center py-5">
            <h2 class="h5">No accounts yet</h2>
            <p class="text-muted mb-3">Add the investment accounts you want to follow, and a benchmark to compare them with if you like.
                Then record each month's ending balance and the money you put in or took out.</p>
            <a href="{{ route('investment-performance.accounts', $year) }}" class="btn btn-primary">Add an account</a>
        </div>
    </div>
@else
    <div class="card mb-4">
        <div class="card-header section-head">
            <span>{{ $year }} by account</span>
            <a href="{{ route('investment-performance.months', $year) }}" class="btn btn-sm btn-outline-primary">Enter monthly figures</a>
        </div>
        <div class="table-responsive">
            <table class="table mb-0 align-middle">
                <thead>
                    <tr>
                        <th>Account</th>
                        <th class="text-end">Starting balance</th>
                        <th class="text-end">Contributions</th>
                        <th class="text-end">Fees</th>
                        <th class="text-end">Withdrawals</th>
                        <th class="text-end">Ending balance</th>
                        <th class="text-end">Gain</th>
                        <th class="text-end">Return</th>
                        @if ($benchmark)<th class="text-end">vs {{ $benchmark->name }}</th>@endif
                    </tr>
                </thead>
                <tbody>
                    @foreach ($book->accounts as $account)
                        @php($r = $book->results[$account->id])
                        <tr>
                            <td>
                                <a href="{{ route('investment-performance.months', ['year' => $year, 'account' => $account->id]) }}">{{ $account->name }}</a>
                                @if ($account->strategy)<div class="small text-muted">{{ $account->strategy }}</div>@endif
                            </td>
                            @if ($r->isEmpty())
                                <td colspan="{{ $benchmark ? 8 : 7 }}" class="text-muted">Nothing recorded for {{ $year }}.</td>
                            @else
                                <td class="text-end">@if ($r->start !== null)<x-money :amount="$r->start" />@else&mdash;@endif</td>
                                <td class="text-end"><x-money :amount="$r->contributions" /></td>
                                <td class="text-end"><x-money :amount="$r->fees" /></td>
                                <td class="text-end"><x-money :amount="$r->withdrawals" /></td>
                                <td class="text-end">@if ($r->end !== null)<x-money :amount="$r->end" />@else&mdash;@endif</td>
                                <td class="text-end">@if ($r->gain !== null)<x-money :amount="$r->gain" />@else&mdash;@endif</td>
                                <td class="text-end fw-semibold">{{ $pct($r->timeWeighted) }}</td>
                                @if ($benchmark)<td class="text-end">{{ $pct($book->versusBenchmark($account)) }}</td>@endif
                            @endif
                        </tr>
                    @endforeach
                </tbody>
                @if ($book->accounts->count() > 1 && ! $book->combined->isEmpty())
                    @php($c = $book->combined)
                    <tfoot class="table-group-divider">
                        <tr class="fw-semibold">
                            <td>All accounts</td>
                            <td class="text-end">@if ($c->start !== null)<x-money :amount="$c->start" />@else&mdash;@endif</td>
                            <td class="text-end"><x-money :amount="$c->contributions" /></td>
                            <td class="text-end"><x-money :amount="$c->fees" /></td>
                            <td class="text-end"><x-money :amount="$c->withdrawals" /></td>
                            <td class="text-end">@if ($c->end !== null)<x-money :amount="$c->end" />@else&mdash;@endif</td>
                            <td class="text-end">@if ($c->gain !== null)<x-money :amount="$c->gain" />@else&mdash;@endif</td>
                            <td class="text-end">{{ $pct($c->timeWeighted) }}</td>
                            @if ($benchmark)
                                @php($b = $book->results[$benchmark->id]->timeWeighted)
                                <td class="text-end">{{ $pct($c->timeWeighted !== null && $b !== null ? $c->timeWeighted - $b : null) }}</td>
                            @endif
                        </tr>
                    </tfoot>
                @endif
            </table>
        </div>
        <div class="card-footer small text-muted">
            Return chains each month's return, so money you add or take out does not count as growth.
            Fees are shown for reference; your ending balance already has them taken out.
        </div>
    </div>

    @if ($book->benchmarks->isNotEmpty())
        <div class="card mb-4">
            <div class="card-header">Benchmarks in {{ $year }}</div>
            <div class="table-responsive">
                <table class="table mb-0 align-middle">
                    <thead><tr><th>Benchmark</th><th class="text-end">Starting value</th><th class="text-end">Ending value</th><th class="text-end">Return</th></tr></thead>
                    <tbody>
                        @foreach ($book->benchmarks as $mark)
                            @php($r = $book->results[$mark->id])
                            <tr>
                                <td><a href="{{ route('investment-performance.months', ['year' => $year, 'account' => $mark->id]) }}">{{ $mark->name }}</a></td>
                                <td class="text-end">@if ($r->start !== null)<x-money :amount="$r->start" />@else&mdash;@endif</td>
                                <td class="text-end">@if ($r->end !== null)<x-money :amount="$r->end" />@else&mdash;@endif</td>
                                <td class="text-end fw-semibold">{{ $pct($r->timeWeighted) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
    @endif

    @if (count($book->years) > 0)
        @php($rows = $book->accounts->concat($book->benchmarks))
        <div class="card mb-4">
            <div class="card-header">Year over year</div>
            <div class="table-responsive">
                <table class="table mb-0 align-middle">
                    <thead>
                        <tr>
                            <th>Account</th>
                            @foreach ($book->years as $y)<th class="text-end">{{ $y }}</th>@endforeach
                            <th class="text-end">All years</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($rows as $account)
                            @php($h = $book->histories[$account->id])
                            <tr>
                                <td>{{ $account->name }}@if ($account->is_benchmark) <span class="badge text-bg-light border">Benchmark</span>@endif</td>
                                @foreach ($book->years as $y)
                                    <td class="text-end">{{ $pct($h['years'][$y] ?? null) }}</td>
                                @endforeach
                                <td class="text-end fw-semibold">{{ $pct($h['overall']) }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                    @if ($book->accounts->count() > 1)
                        <tfoot class="table-group-divider">
                            <tr class="fw-semibold">
                                <td>All accounts</td>
                                @foreach ($book->years as $y)
                                    <td class="text-end">{{ $pct($book->combinedHistory['years'][$y] ?? null) }}</td>
                                @endforeach
                                <td class="text-end">{{ $pct($book->combinedHistory['overall']) }}</td>
                            </tr>
                        </tfoot>
                    @endif
                </table>
            </div>
            <div class="card-footer small text-muted">Only accounts shown in {{ $year }} are listed. Archived accounts with nothing in {{ $year }} are on the Accounts tab.</div>
        </div>

        <div class="card">
            <div class="card-header">{{ $year }} so far, month by month</div>
            <div class="table-responsive">
                <table class="table mb-0 align-middle">
                    <thead>
                        <tr>
                            <th>Month</th>
                            @foreach ($rows as $account)<th class="text-end">{{ $account->name }}</th>@endforeach
                        </tr>
                    </thead>
                    <tbody>
                        @foreach (range(1, 12) as $m)
                            <tr>
                                <td>{{ \Carbon\Carbon::create($year, $m, 1)->format('M') }}</td>
                                @foreach ($rows as $account)
                                    <td class="text-end">{{ $pct($book->results[$account->id]->cumulative[$m] ?? null) }}</td>
                                @endforeach
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <div class="card-footer small text-muted">Each figure is the account's return from the start of {{ $year }} to the end of that month.</div>
        </div>
    @endif
@endif
@endsection
