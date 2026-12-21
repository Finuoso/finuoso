@extends('layouts.app')

@section('title', 'Finuoso: Set up')

@section('content')
{{-- The first-run setup's first screen. See App\BudgetPlanning\StarterSetup
     and the first-run setup rule in docs/budget-planner-rules.md. --}}
@include('budget.setup._frame')

@php $accountsOn = in_array(App\BudgetPlanning\StarterStep::Accounts, $setup->steps->payloads(), true); @endphp

<div class="card mb-4">
    <div class="card-header">Getting set up</div>
    <div class="card-body">
        <p>Everything in Finuoso stands on a few things only you can tell it. The next screens ask for them:</p>
        <ol>
            <li><strong>Categories</strong>, the rows of your budget and tracking worksheet. Start from a
                common set of {{ count($setup->categories) }} and untick any that do not apply.</li>
            @if ($accountsOn)
                <li><strong>Accounts</strong>, where your money is kept, if you want to keep a ledger of
                    transactions. You can skip this.</li>
            @endif
            <li><strong>A first budget</strong>: what a typical month looks like for each category.
                Leave any you are unsure of blank.</li>
            @if (in_array(App\BudgetPlanning\StarterStep::Tools, $setup->steps->payloads(), true))
                <li><strong>Planning tools</strong>: optional extras such as
                    {{ collect($setup->modules)->map->label()->join(', ', ' and ') }}. Turn on any you want, or none.</li>
            @endif
        </ol>
        <p>Then a review, and nothing is created until you press Create there. Everything can be renamed
            or changed afterwards on the planner.</p>
        <p class="small text-body-secondary mb-0">Would rather build categories from scratch?
            <a href="{{ route('budget.index') }}#edit-categories">Open the planner in Edit Categories mode</a>.</p>
        {{-- Deliberately a quiet line, never a choice beside the setup: most
             people never need it, and those who do arrive looking for it. --}}
        @unless (config('finuoso.demo.snapshot'))
            <p class="small text-body-secondary mb-0">Moving here from another Finuoso?
                <a href="{{ route('settings.data') }}#restore">Restore from an export</a>.</p>
        @endunless
    </div>
    <div class="card-footer d-flex justify-content-end">
        <form method="POST" action="{{ route('budget.setup.step') }}">
            @csrf
            @include('wizards._next-step')
            @include('wizards._carry', ['fields' => $carry])
            <button type="submit" class="btn btn-primary">{{ $step->nextLabel() }}</button>
        </form>
    </div>
</div>
@endsection
