@extends('layouts.app')

@section('title', 'Finuoso: Plan '.$plan->year.' — Review')

@section('content')
{{-- What the year will be before it is written: each section's total beside
     the year before's budget, Budget Remaining as planned (the planner's own
     in − out − transfers, tinted the same way), and every line whose figure
     moves. The only screen that writes, and only on Create. --}}
<x-page-header title="Budget Planner" lead="Plan {{ $plan->year }} line by line, from what {{ $plan->basisYear() }} shows" />

@include('budget.plan._progress')

@php
    $basis = $plan->basisYear();
    $how = [
        'suggested' => 'the suggestion',
        'own' => 'your own figure',
    ];
@endphp

<form method="POST" action="{{ route('budget.plan.save', $plan->year) }}">
    @csrf
    @include('wizards._carry', ['fields' => $carry])

    <div class="card mb-4">
        <div class="card-header">The {{ $plan->year }} budget</div>
        <div class="table-responsive">
            <table class="table table-sm align-middle mb-0">
                <thead>
                    <tr>
                        <th scope="col">Section</th>
                        <th scope="col" class="text-end">{{ Str::ucfirst($plan->startingLabel()) }}</th>
                        <th scope="col" class="text-end">{{ $plan->year }} planned</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach (App\Enums\CashFlow::cases() as $sectionFlow)
                        @continue(! isset($summary['totals'][$sectionFlow->value]))
                        <tr>
                            <td>{{ $sectionFlow->totalLabel() }}</td>
                            <td class="text-end"><x-money :amount="$summary['totals'][$sectionFlow->value]['budget']" /></td>
                            <td class="text-end fw-semibold"><x-money :amount="$summary['totals'][$sectionFlow->value]['planned']" /></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <div class="card-body border-top text-center">
            <div class="text-secondary small">Left over in {{ $plan->year }} as planned</div>
            <div class="fs-3 fw-semibold {{ $summary['remaining']['tint'] }}">
                <x-money :amount="$summary['remaining']['amount']" />
            </div>
            <div class="small text-secondary">
                <x-money :amount="$summary['remaining']['amount'] / 12" /> a month
            </div>
        </div>
    </div>

    <div class="card mb-4">
        <div class="card-header">
            @if ($summary['changes'] === [])
                Every line keeps its {{ $plan->startingLabel() }}
            @else
                {{ count($summary['changes']) }} {{ Str::plural('line', count($summary['changes'])) }} change from {{ $plan->replacing ? 'the starting budget' : $basis }}
            @endif
        </div>
        @if ($summary['changes'] === [])
            <div class="card-body">
                @if ($plan->replacing)
                    <p class="mb-0 small text-body-secondary">Saving now leaves {{ $plan->year }} as setup wrote it.</p>
                @else
                    <p class="mb-0 small text-body-secondary">Creating {{ $plan->year }} now makes the same
                        budget a copy of {{ $basis }} would.</p>
                @endif
            </div>
        @else
            <ul class="list-group list-group-flush">
                @foreach ($summary['changes'] as $change)
                    <li class="list-group-item d-flex flex-wrap justify-content-between gap-2">
                        <span><span class="fw-semibold">{{ $change['name'] }}</span><span class="small text-body-secondary">, {{ $how[$change['choice']->value] ?? 'as chosen' }}</span></span>
                        <span class="text-nowrap">
                            <x-money :amount="$change['budget']" /> → <span class="fw-semibold"><x-money :amount="$change['planned']" /></span>
                        </span>
                    </li>
                @endforeach
            </ul>
        @endif
    </div>

    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
        @include('wizards._back', ['formaction' => route('budget.plan.step', $plan->year)])
        <button type="submit" class="btn btn-primary">{{ $plan->replacing ? 'Save' : 'Create' }} the {{ $plan->year }} budget</button>
    </div>
</form>
@endsection
