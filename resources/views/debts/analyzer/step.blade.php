@extends('layouts.app')

@section('title', 'Finuoso: Offer Analyzer — '.$screen->heading($kind))

@section('content')
{{-- One question per screen. Fields on this screen render as real inputs from
     the single form's own partials; everything else rides along as hidden
     fields (wizards/_carry), so nothing typed earlier is lost. The last screen
     posts straight to the analysis, which is the flow's review, and its Back
     returns here through formaction. The form keeps the single form's id so
     debt-advisor.js serves the ticked minimums and the savings buttons. --}}
@include('debts.partials._header', ['carryStaleNudge' => false])

<h2 class="h5 mb-3">Offer analyzer</h2>

@include('debts.analyzer._progress')

@php($isLoan = $kind === App\Enums\OfferKind::ConsolidationLoan)
@php($final = $step->next()->isReview())
@php($nextLabel = $final ? 'Analyze this offer' : $step->nextLabel())

<form method="POST" id="offerForm"
      action="{{ $final ? route('debt-advisor.analyzer.analyze').'#analysis-results' : route('debt-advisor.analyzer.step') }}">
    @csrf
    @include('wizards._next-step', ['nextLabel' => $nextLabel])
    @include('wizards._carry', ['fields' => $carry])

    <div class="card mb-4">
        <div class="card-header fw-semibold">{{ $screen->heading($kind) }}</div>
        <div class="card-body">
            @include('debts.analyzer.steps.'.$screen->value)
        </div>
        <div class="card-footer d-flex flex-wrap justify-content-between align-items-center gap-2">
            @include('wizards._back', $final ? ['formaction' => route('debt-advisor.analyzer.step')] : [])
            <button type="submit" class="btn btn-primary">{{ $nextLabel }}</button>
        </div>
    </div>
</form>
@endsection
