@extends('layouts.app')

@section('title', 'Finuoso: Set Up Needs Analysis')

@section('content')
{{-- The guided setup's first screen. Deliberately outside the tab strip — the
     insurance tabs rule makes those three one surface, and a flow you run once
     does not belong beside three live analysis screens. It opens with the same
     <x-page-header> the tabs and the Manage Scenarios list do, so the surface
     still reads as one thing. --}}
<x-page-header
    title="Life Insurance Planner"
    lead="Estimate how much coverage your family needs to stay financially secure" />

@include('insurance.wizard._progress')

<div class="card mb-4">
    <div class="card-header">Setting up “{{ $scenario->name }}”</div>
    <div class="card-body">
        <p>A needs analysis asks one question, once for every year between now and
            {{ $scenario->end_year }}: <strong>if the death happened in that year, how much money
            would the family need?</strong></p>

        <p>The answer is built from five kinds of thing. The next five screens take one kind each,
            explain what belongs in it, and offer rows built from what Finuoso already knows about
            you — your debts, your accounts, your budget, your retirement savings.</p>

        {{-- The teaching copy is the enum's own description() and effect(),
             never a second copy of either. That is what keeps the wizard, the
             line-item modal and the help topics saying the same thing about a
             kind: there is one place it is written down. --}}
        <ul class="list-group list-group-flush mb-3">
            @foreach (App\Enums\InsuranceLineItemKind::cases() as $itemKind)
                <li class="list-group-item px-0">
                    <span class="fw-semibold">{{ $itemKind->sectionHeading() }}</span>
                    <span class="d-block small text-body-secondary">{{ $itemKind->description() }}</span>
                    <span class="d-block small text-body-tertiary">{{ $itemKind->effect() }}</span>
                </li>
            @endforeach
        </ul>

        <div class="alert alert-secondary mb-0">
            <p class="mb-1"><strong>Nothing is saved until the end.</strong></p>
            <p class="mb-0 small">You can go back at any point, and leaving part-way through leaves
                nothing behind. Rows Finuoso cannot work a figure out for arrive blank with a note on
                what to think about — leaving one blank simply skips it.</p>
        </div>
    </div>
    <div class="card-footer d-flex flex-wrap justify-content-between align-items-center gap-2">
        <x-help-link key="insurance-needs-analysis" label="How the analysis works" />
        <form method="POST" action="{{ route('insurance.wizard.step', $scenario->id) }}">
            @csrf
            <input type="hidden" name="step" value="{{ $step->next()->index }}">
            @include('insurance.wizard._carry')
            <button type="submit" class="btn btn-primary">{{ $step->nextLabel() }}</button>
        </form>
    </div>
</div>
@endsection
