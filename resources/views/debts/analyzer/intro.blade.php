@extends('layouts.app')

@section('title', 'Finuoso: Offer Analyzer')

@section('content')
{{-- The walk-through's first screen: what the analyzer answers, and which kind
     of offer it is. The kind comes first because it decides what the later
     screens ask (OfferWizard::sequence()). See the transfer analyzer rule in
     docs/debt-rules.md and docs/wizard-rules.md. --}}
@include('debts.partials._header', ['carryStaleNudge' => false])

<h2 class="h5 mb-3">Offer analyzer</h2>

@include('debts.analyzer._progress')

<form method="POST" action="{{ route('debt-advisor.analyzer.step') }}">
    @csrf
    @include('wizards._next-step')
    @include('wizards._carry', ['fields' => $carry])

    <div class="card mb-4">
        <div class="card-header">Is this offer worth taking?</div>
        <div class="card-body">
            <p>A balance transfer or a consolidation loan promises to cost less than the debt it replaces.
                The next few screens ask for its terms, then set two courses side by side: staying where
                you are, and taking the offer, each paid the same every month.</p>

            <fieldset class="mb-3">
                <legend class="form-label fw-bold fs-6">What kind of offer is it?</legend>
                @foreach (App\Enums\OfferKind::cases() as $case)
                    <div class="form-check mb-2">
                        <input class="form-check-input" type="radio" name="offer_kind" id="anKind{{ $loop->index }}"
                               value="{{ $case->value }}" @checked($kind === $case)>
                        <label class="form-check-label" for="anKind{{ $loop->index }}">
                            <span class="fw-semibold">{{ $case->label() }}</span>
                            <span class="d-block small text-body-secondary">
                                @if ($case === App\Enums\OfferKind::ConsolidationLoan)
                                    A new loan pays the balances off, and you repay it over a fixed term at its own rate.
                                @else
                                    A new card takes the balances at a promotional rate, usually for a fee, until the promotion ends.
                                @endif
                            </span>
                        </label>
                    </div>
                @endforeach
            </fieldset>

            <div class="alert alert-secondary mb-0">
                <p class="mb-1"><strong>Nothing is saved.</strong></p>
                <p class="mb-0 small">You can go back at any point. The answer comes with an option to keep the
                    offer as a plan, and only that writes anything.</p>
            </div>
        </div>
        <div class="card-footer d-flex flex-wrap justify-content-between align-items-center gap-2">
            <a href="{{ route('debt-advisor.analyzer', ['form' => 1]) }}">Show every field on one page</a>
            <button type="submit" class="btn btn-primary">{{ $step->nextLabel() }}</button>
        </div>
    </div>
</form>
@endsection
