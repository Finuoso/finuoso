@extends('layouts.app')

@section('title', 'Finuoso: Investment Performance')
@section('main-class', 'container-fluid container-cards')

@section('content')
@php($pct = fn (?float $r) => \App\InvestmentPerformance\Percent::format($r))
@include('investment-performance.partials._header')

<x-flash-errors />

@if ($account === null)
    <div class="card">
        <div class="card-body text-center py-5">
            <h2 class="h5">No accounts yet</h2>
            <p class="text-muted mb-3">Add an account first, then come back here to record its months.</p>
            <a href="{{ route('investment-performance.accounts', $year) }}" class="btn btn-primary">Add an account</a>
        </div>
    </div>
@else
    @if ($choices->count() > 1 || ! $choices->contains('id', $account->id))
        <ul class="nav nav-pills mb-3 flex-wrap gap-1" aria-label="Choose an account">
            @foreach ($choices as $choice)
                <li class="nav-item">
                    <a @class(['nav-link', 'active' => $choice->id === $account->id])
                       href="{{ route('investment-performance.months', ['year' => $year, 'account' => $choice->id]) }}"
                       @if ($choice->id === $account->id) aria-current="page" @endif>{{ $choice->name }}</a>
                </li>
            @endforeach
        </ul>
    @endif

    <form method="post" action="{{ route('investment-performance.months.update', ['year' => $year, 'account' => $account->id]) }}">
        @csrf @method('PUT')
        <div class="card">
            <div class="card-header section-head">
                <span>{{ $account->name }} in {{ $year }}
                    @if ($account->is_benchmark)<span class="badge text-bg-light border">Benchmark</span>@endif
                    @if ($account->isArchived())<span class="badge text-bg-light border">Archived</span>@endif
                </span>
                <button type="submit" class="btn btn-sm btn-primary">Save {{ $year }}</button>
            </div>
            <div class="table-responsive">
                <table class="table mb-0 align-middle">
                    <thead>
                        <tr>
                            <th>Month</th>
                            <th class="text-end">Starting balance</th>
                            <th class="text-end">Contributions</th>
                            <th class="text-end">Fees</th>
                            <th class="text-end">Withdrawals</th>
                            <th class="text-end">Ending balance</th>
                            <th class="text-end">Gain</th>
                            <th class="text-end">Return</th>
                            <th class="text-end">Year so far</th>
                        </tr>
                    </thead>
                    <tbody>
                        @php($carry = $carried)
                        @foreach (range(1, 12) as $m)
                            @php($row = $result->months[$m] ?? null)
                            @php($label = \Carbon\Carbon::create($year, $m, 1)->format('F'))
                            <tr>
                                <th scope="row" class="fw-normal">{{ $label }}</th>
                                @foreach ([
                                    'start' => $row && $row->startTyped ? $row->start : null,
                                    'contributions' => $row && $row->contributions != 0 ? $row->contributions : null,
                                    'fees' => $row && $row->fees != 0 ? $row->fees : null,
                                    'withdrawals' => $row && $row->withdrawals != 0 ? $row->withdrawals : null,
                                    'end' => $row?->end,
                                ] as $field => $value)
                                    <td>
                                        <input type="text" inputmode="decimal" class="form-control form-control-sm text-end money-input"
                                               name="months[{{ $m }}][{{ $field }}]"
                                               aria-label="{{ $label }} {{ ['start' => 'starting balance', 'contributions' => 'contributions', 'fees' => 'fees', 'withdrawals' => 'withdrawals', 'end' => 'ending balance'][$field] }}"
                                               value="{{ old("months.$m.$field", $value === null ? '' : number_format((float) $value, 2, '.', '')) }}"
                                               @if ($field === 'start') placeholder="{{ number_format($carry, 2) }}" title="Leave blank to start where the month before ended" @endif>
                                    </td>
                                @endforeach
                                <td class="text-end text-nowrap">@if ($row && $row->gain !== null)<x-money :amount="$row->gain" />@else<span class="text-muted">&mdash;</span>@endif</td>
                                <td class="text-end text-nowrap">{{ $pct($row?->return) }}</td>
                                <td class="text-end text-nowrap">{{ $pct($result->cumulative[$m] ?? null) }}</td>
                            </tr>
                            @if ($row && $row->end !== null)
                                @php($carry = $row->end)
                            @endif
                        @endforeach
                    </tbody>
                    <tfoot class="table-group-divider">
                        <tr class="fw-semibold">
                            <td>{{ $year }}</td>
                            <td class="text-end">@if ($result->start !== null)<x-money :amount="$result->start" />@else&mdash;@endif</td>
                            <td class="text-end"><x-money :amount="$result->contributions" /></td>
                            <td class="text-end"><x-money :amount="$result->fees" /></td>
                            <td class="text-end"><x-money :amount="$result->withdrawals" /></td>
                            <td class="text-end">@if ($result->end !== null)<x-money :amount="$result->end" />@else&mdash;@endif</td>
                            <td class="text-end">@if ($result->gain !== null)<x-money :amount="$result->gain" />@else&mdash;@endif</td>
                            <td class="text-end">{{ $pct($result->timeWeighted) }}</td>
                            <td></td>
                        </tr>
                    </tfoot>
                </table>
            </div>
            <div class="card-footer section-head small text-muted">
                <span>Leave a starting balance blank and the month starts where the one before it ended.
                    A month left entirely blank is not counted.
                    @if ($result->onTotals !== null)
                        Read from the year's totals alone, {{ $year }} comes to {{ $pct($result->onTotals) }}.
                    @endif
                </span>
                <button type="submit" class="btn btn-sm btn-primary">Save {{ $year }}</button>
            </div>
        </div>
    </form>
@endif
@endsection
