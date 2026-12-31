@extends('layouts.app')

@section('title', 'Finuoso: How Much to Give')

@section('content')
@include('giving.partials._header')

<x-flash-errors />

@php($source = old('pool_source', $plan?->pool_source?->value ?? 'income_share'))
@php($base = old('base', $plan?->incomeBase()->value ?? ($budgetIncome ? 'budget' : 'gross')))
@php($pct = old('pct', $plan?->pct() ?? ($lastYear['share'] ?? 5)))
@php($gross = old('gross', $plan?->gross()))
@php($fixed = old('amount', $plan && $plan->pool_source === \App\Enums\GivingPoolSource::Fixed ? (float) $plan->pool_amount : null))
{{-- A refused save comes back with its own lines, even when that is none. --}}
@php($rows = session()->hasOldInput('pool_source') ? array_values((array) old('lines', [])) : $rows)

{{-- The reference points are facts set side by side, never ranked and never a
     recommendation (the neutral reference rule). Each names the base it is a
     share of. giving.js draws the live figures from the data attributes and
     computes only the preview; the saved pool is worked out by the server. --}}
<form method="post" action="{{ route('giving.plan.update', $year) }}" id="givingAmountForm" class="mx-auto giving-amount"
      data-budget-income="{{ $budgetIncome ?? '' }}" data-take-home="{{ $takeHome ?? '' }}" data-remaining="{{ $budgetRemaining }}">
    @csrf @method('PUT')

    <div class="card mb-4">
        <div class="card-header">How would you like to set your {{ $year }} giving?</div>
        <div class="card-body">
            @foreach (\App\Enums\GivingPoolSource::cases() as $option)
                <div class="form-check">
                    <input class="form-check-input" type="radio" name="pool_source" id="poolSource{{ $loop->index }}"
                           value="{{ $option->value }}" @checked($source === $option->value) data-giving-source>
                    <label class="form-check-label" for="poolSource{{ $loop->index }}">{{ $option->label() }}</label>
                </div>
            @endforeach

            {{-- Which income, for the plan or for any line that is a share of one --}}
            <fieldset class="mt-3" data-giving-income>
                <legend class="form-label fw-bold fs-6">Income to take a share of</legend>
                <div class="form-check">
                    <input class="form-check-input" type="radio" name="base" id="baseBudget" value="budget"
                           @checked($base === 'budget') @disabled(! $budgetIncome) data-giving-base>
                    <label class="form-check-label" for="baseBudget">
                        Your budgeted income for {{ $year }}:
                        @if ($budgetIncome)<x-money :amount="$budgetIncome" :precision="0" />@else<span class="text-muted">none budgeted yet</span>@endif
                    </label>
                </div>
                @if ($takeHome || $base === 'take_home')
                    <div class="form-check">
                        <input class="form-check-input" type="radio" name="base" id="baseTakeHome" value="take_home"
                               @checked($base === 'take_home') @disabled(! $takeHome) data-giving-base>
                        <label class="form-check-label" for="baseTakeHome">
                            Your take-home pay for {{ $year }}:
                            @if ($takeHome)<x-money :amount="$takeHome" :precision="0" />@else<span class="text-muted">none budgeted yet</span>@endif
                        </label>
                    </div>
                @endif
                <div class="form-check">
                    <input class="form-check-input" type="radio" name="base" id="baseGross" value="gross"
                           @checked($base === 'gross') data-giving-base>
                    <label class="form-check-label" for="baseGross">Your gross income, before tax</label>
                </div>
                <div class="input-group mt-2 giving-narrow" data-giving-panel-base="gross">
                    <span class="input-group-text">$</span>
                    <input type="text" inputmode="decimal" class="form-control money-input" name="gross" id="givingGross"
                           value="{{ $gross }}" placeholder="e.g. 95,000" aria-label="Gross income">
                </div>
                <div class="form-text">{{ $takeHome ? 'Take-home pay is your budgeted income less the lines marked as taken out of your paycheck.' : "Your budget's income is usually take-home pay." }} Giving is often talked about as a share of gross income instead; either is fine.</div>
            </fieldset>

            {{-- A share of income --}}
            <div class="mt-3" data-giving-panel="income_share">
                <label class="form-label fw-bold" for="givingPct">Share to give</label>
                <div class="d-flex align-items-center gap-3">
                    <input type="range" class="form-range flex-grow-1" min="0" max="20" step="0.5" id="givingPctRange"
                           value="{{ min(20, (float) $pct) }}" aria-label="Share to give" data-giving-pct-range>
                    <div class="input-group giving-pct">
                        <input type="text" inputmode="decimal" class="form-control text-end" name="pct" id="givingPct"
                               value="{{ rtrim(rtrim(number_format((float) $pct, 2), '0'), '.') }}" data-giving-pct>
                        <span class="input-group-text">%</span>
                    </div>
                </div>

                <ul class="list-unstyled small text-muted mt-2 mb-0 giving-references">
                    <li><button type="button" class="btn btn-link btn-sm p-0" data-giving-ref="{{ $benchmarks['typical'] }}">{{ $benchmarks['typical'] }}%</button>
                        &mdash; what US households gave in {{ $benchmarks['typicalYear'] }}, as a share of income after tax</li>
                    @if ($lastYear)
                        <li><button type="button" class="btn btn-link btn-sm p-0" data-giving-ref="{{ $lastYear['share'] }}">{{ $lastYear['share'] }}%</button>
                            &mdash; what you gave in {{ $year - 1 }}: <x-money :amount="$lastYear['given']" :precision="0" /> of <x-money :amount="$lastYear['income']" :precision="0" /> tracked income</li>
                    @endif
                    <li><button type="button" class="btn btn-link btn-sm p-0" data-giving-ref="{{ $benchmarks['tithe'] }}">{{ (int) $benchmarks['tithe'] }}%</button>
                        &mdash; a tithe, which some households give, usually as a share of gross income</li>
                </ul>
            </div>

            {{-- A fixed amount --}}
            <div class="mt-3" data-giving-panel="fixed">
                <label class="form-label fw-bold" for="givingFixed">Amount for the year</label>
                <div class="input-group giving-narrow">
                    <span class="input-group-text">$</span>
                    <input type="text" inputmode="decimal" class="form-control money-input" name="amount" id="givingFixed"
                           value="{{ $fixed }}" placeholder="e.g. 3,000" data-giving-fixed>
                </div>
            </div>

            {{-- The budget lines, all alike: usually one that takes all of it (the lines rule). --}}
            <div class="mt-4">
                <div class="fw-bold" id="givingLinesTitle">Budget lines your giving comes out of</div>
                <div class="form-text mt-0 mb-2">The Overview sets each line beside its budget. Nothing in your budget changes unless you ask it to.</div>
                <table class="table table-stack align-middle mb-2 giving-lines" aria-labelledby="givingLinesTitle">
                    <thead>
                        <tr>
                            <th>Budget line</th>
                            <th data-giving-takes>Takes</th>
                            <th class="text-end">In your budget</th>
                            <th class="text-end">Planned</th>
                            <th class="position-relative"><span class="visually-hidden">Remove</span></th>
                        </tr>
                    </thead>
                    <tbody data-giving-lines data-next="{{ count($rows) }}">
                        @foreach ($rows as $i => $row)
                            @include('giving.partials._line-row')
                        @endforeach
                    </tbody>
                </table>
                <template id="givingLineTemplate">@include('giving.partials._line-row', ['i' => '__i__', 'row' => []])</template>
                <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
                    <button type="button" class="btn btn-sm btn-outline-primary" data-giving-line-add>Add a budget line</button>
                    <span class="small" data-giving-lines-status></span>
                </div>
            </div>
        </div>
    </div>

    <div class="card mb-4">
        <div class="card-body text-center">
            <div class="text-muted small">Your {{ $year }} giving</div>
            <div class="fs-3 fw-semibold" data-giving-preview="pool">&mdash;</div>
            <div class="text-muted small" data-giving-preview="monthly"></div>
            <p class="mb-0 mt-2" data-giving-preview="remaining"></p>
        </div>
    </div>

    <div class="text-center mb-4">
        <button type="submit" class="btn btn-primary">{{ $plan ? 'Save my plan' : 'Set as my '.$year.' giving plan' }}</button>
    </div>
</form>

<div class="mx-auto giving-amount small text-muted">
    <p class="mb-1"><strong>On taxes.</strong>
        @if ($tax)
            @if (isset($tax['carried_from']))Under the rules in force since {{ $tax['carried_from'] }}, @else For {{ $year }}, @endif
            if you take the standard deduction you can still deduct up to
            <x-money :amount="$tax['non_itemizer_cash'][$filing?->isJoint() ? 1 : 0]" :precision="0" /> of cash gifts to qualifying charities
            {{-- Both limits until the reader says how they file. --}}
            @if ($filing === null)
                (<x-money :amount="$tax['non_itemizer_cash'][1]" :precision="0" /> filing jointly).
            @else
                {{ $filing->isJoint() ? 'on your joint return.' : 'on your return.' }}
            @endif
            If you itemize, only giving above
            {{ $tax['itemizer_floor_pct'] }}% of your adjusted gross income counts. Gifts to a person are never deductible.
            Finuoso does not work out your own tax; a tax professional can.
        @else
            Finuoso does not carry the charitable deduction rules for {{ $year }}.
        @endif
    </p>
    @if ($tax)
        <x-situation-ask id="askFiling" :small="false" class="mb-1" title="How you file"
            :facts="[\App\Situation\SituationFact::FilingStatus]">
            Say how you file your taxes to see only the limit that applies to you.
        </x-situation-ask>
    @endif
    <p class="mb-0">Sources: {{ $benchmarks['typicalSource'] }}@if ($tax); {{ $tax['source'] }}@endif.</p>
</div>
@endsection
