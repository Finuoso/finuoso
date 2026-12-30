@extends('layouts.app')

@section('title', 'Finuoso: Giving')

@section('content')
@php($year = $giving->year)
@php($plan = $giving->plan)
@php($summary = $giving->summary)
@include('giving.partials._header')

<x-flash-errors />

@if ($plan === null && $hasPreviousPlan)
    <div class="alert alert-info d-flex flex-wrap justify-content-between align-items-center gap-2">
        <span>You have a giving plan for {{ $year - 1 }}. Start {{ $year }} from it &mdash; the same recipe and the same causes, which you can then change.</span>
        <form method="post" action="{{ route('giving.copy', $year) }}">
            @csrf
            <button type="submit" class="btn btn-sm btn-primary">Start {{ $year }} from {{ $year - 1 }}</button>
        </form>
    </div>
@endif

@include('giving.partials._summary')

@if ($plan)
    <div class="row g-4">
        <div @class(['col-lg-5' => $giving->lines->isSimple(), 'col-12' => ! $giving->lines->isSimple()])>
            <div class="card h-100">
                <div class="card-header">Your plan</div>
                <div class="card-body">
                    <p class="mb-2">
                        <x-money :amount="$plan->pool_amount" :precision="0" /> for {{ $year }},
                        @switch($plan->pool_source)
                            @case(\App\Enums\GivingPoolSource::IncomeShare)
                                {{ rtrim(rtrim(number_format($plan->pct(), 2), '0'), '.') }}% of your {{ strtolower($plan->incomeBase()->label()) }}.
                                @break
                            @case(\App\Enums\GivingPoolSource::Budget)
                                what your budget gives {{ collect($giving->lines->lines)->map(fn ($line) => $line->category->name)->join(', ', ' and ') ?: 'the linked line' }}.
                                @break
                            @default
                                a fixed amount.
                        @endswitch
                    </p>
                    @if ($drift !== null)
                        <div class="alert alert-light border d-flex flex-wrap justify-content-between align-items-center gap-2 py-2 mb-2">
                            <span class="small">Your budget has changed since you set this. The same recipe now gives <x-money :amount="$drift" :precision="0" />.</span>
                            <form method="post" action="{{ route('giving.plan.refresh', $year) }}">
                                @csrf @method('PUT')
                                <button type="submit" class="btn btn-sm btn-outline-primary">Update to <x-money :amount="$drift" :precision="0" /></button>
                            </form>
                        </div>
                    @endif
                    <a href="{{ route('giving.amount', $year) }}" class="btn btn-sm btn-outline-primary">Change how much</a>
                </div>
            </div>
        </div>
        @unless ($giving->lines->isSimple())
        <div class="col-12">
            <div class="card">
                <div class="card-header">Your plan and your budget</div>
                @include('giving.partials._lines')
            </div>
        </div>
        @else
        @php($budgetRow = $budgetRows->get($plan->category_id))
        <div class="col-lg-7">
            <div class="card h-100">
                <div class="card-header">Your plan and your budget</div>
                <div class="card-body">
                    @if ($plan->category === null)
                        <p class="mb-0">This plan is not linked to a budget line. <a href="{{ route('giving.amount', $year) }}">Choose the line your giving comes out of</a> to see the two side by side.</p>
                    @else
                        <dl class="row mb-2">
                            <dt class="col-7 fw-normal text-muted">Giving plan</dt>
                            <dd class="col-5 text-end mb-1"><x-money :amount="$plan->pool_amount" :precision="0" /></dd>
                            <dt class="col-7 fw-normal text-muted">{{ $plan->category->name }} in your {{ $year }} budget</dt>
                            <dd class="col-5 text-end mb-1">@if ($budgetRow)<x-money :amount="$budgetRow->amount" :precision="0" />@else&mdash;@endif</dd>
                        </dl>
                        @php($gap = round((float) $plan->pool_amount - (float) ($budgetRow?->amount ?? 0), 2))
                        @if (abs($gap) < 0.01)
                            <p class="mb-0 text-success">Your budget and your plan agree.</p>
                        @elseif ($plan->pool_source === \App\Enums\GivingPoolSource::Budget)
                            <p class="mb-0 small text-muted">Your plan follows this line, so it moves when the line does.</p>
                        @else
                            <p class="mb-2">Your plan is <x-money :amount="abs($gap)" :precision="0" /> {{ $gap > 0 ? 'more' : 'less' }} than your budget sets aside.</p>
                            @if ($budgetRow?->items_exists)
                                <p class="mb-0 small text-muted">{{ $plan->category->name }} is itemized in your budget, so its amount is the sum of its items.
                                    <a href="{{ route('budget.index', $year) }}">Change the items in the planner</a>.</p>
                            @else
                                <form method="post" action="{{ route('giving.budget', $year) }}"
                                      data-confirm="Set {{ $plan->category->name }} in your {{ $year }} budget to {{ \Illuminate\Support\Number::currency((float) $plan->pool_amount, precision: 0) }}? Your Budget Remaining will change by the difference.">
                                    @csrf @method('PUT')
                                    <button type="submit" class="btn btn-sm btn-outline-primary">Set as my budget</button>
                                </form>
                            @endif
                        @endif
                    @endif
                </div>
            </div>
        </div>
        @endunless
    </div>
@endif

@if ($giving->causes->isNotEmpty())
    <div class="card mt-4">
        <div class="card-header section-head">
            <span>Causes in {{ $year }}</span>
            <a href="{{ route('giving.causes', $year) }}" class="btn btn-sm btn-outline-primary">Edit causes</a>
        </div>
        <div class="table-responsive">
            <table class="table mb-0 align-middle">
                <thead><tr><th>Cause</th><th class="text-end">Over the year</th><th class="text-end">Share of plan</th></tr></thead>
                <tbody>
                    @foreach ($giving->causes as $cause)
                        @php($row = $summary->row($cause->id))
                        <tr>
                            <td>{{ $cause->name }} <span class="text-muted small">{{ $cause->kind->label() }}</span></td>
                            <td class="text-end">@if ($row)<x-money :amount="$row['annual']" :precision="0" />@else<span class="text-muted">&mdash;</span>@endif</td>
                            <td class="text-end">@if ($row && $row['share'] !== null){{ $row['share'] }}%@else<span class="text-muted">&mdash;</span>@endif</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    </div>
@elseif ($plan)
    <p class="text-center mt-4"><a href="{{ route('giving.causes', $year) }}" class="btn btn-primary">Add the causes you give to</a></p>
@endif
@endsection
