@extends('layouts.app')

@section('title', 'Finuoso: '.$kind->sectionHeading())

@section('content')
{{-- One kind per screen: what it is, how it is counted, then the rows.

     The teaching copy is read off the enum — description() and effect() — and
     never restated here. effect() is itself derived from isCumulative() and
     isSubtracted(), so the sentence under the heading cannot disagree with what
     the projector actually does with the row.

     Rows for *this* kind render as real inputs; every other kind's rows ride
     along as hidden fields (_carry, with $skip set) so nothing entered on an
     earlier screen is lost and the later screens' seeds survive to be seen. --}}
<x-page-header
    title="Life Insurance Planner"
    lead="Estimate how much coverage your family needs to stay financially secure" />

@include('insurance.wizard._progress')

@php($mine = collect($rows)->filter(fn ($row) => $row['kind'] === $kind))

<form method="POST" action="{{ route('insurance.wizard.step', $scenario->id) }}">
    @csrf
    @include('wizards._next-step')
    @include('insurance.wizard._carry', ['skip' => $kind])

    <div class="card mb-4">
        <div class="card-header">
            <span class="fw-semibold">{{ $kind->sectionHeading() }}</span>
            <span class="d-block small text-body-secondary">{{ $kind->description() }}</span>
            <span class="d-block small text-body-tertiary">{{ $kind->effect() }}</span>
        </div>

        <div class="card-body">
            <div data-wizard-rows data-next-row="{{ count($rows) }}">
                @if ($mine->isEmpty())
                    <p class="text-muted mb-0" data-wizard-empty>Nothing to suggest here. Add a row if you have
                        something of this kind, or go on to the next step.</p>
                @endif
                @foreach ($mine as $i => $row)
                    @include('insurance.wizard._row', ['i' => $i, 'row' => $row])
                @endforeach
            </div>
            {{-- A row of the reader's own. Cloned in the browser with the next free
                 key (resources/js/needs-wizard.js), and posted like any other. --}}
            <template data-wizard-row-template>
                @include('insurance.wizard._row', ['i' => '__i__', 'row' => [
                    'name' => '', 'kind' => $kind, 'amount' => null, 'growth_pct' => App\Models\InsuranceLineItem::DEFAULT_GROWTH_PCT,
                    'apr_pct' => null, 'monthly_payment' => null, 'link' => null, 'link_id' => null,
                    'source' => null, 'prompt' => null, 'checked' => true,
                ]])
            </template>
            <button type="button" class="btn btn-outline-primary btn-sm mt-3" data-wizard-add-row>&plus; Add a row</button>
        </div>

        <div class="card-footer d-flex flex-wrap justify-content-between align-items-center gap-2">
            <span class="d-flex align-items-center gap-2">
                @include('wizards._back')
                <x-help-link :key="'insurance-kind-'.str_replace('_', '-', $kind->value)" label="Tell me more" />
            </span>
            <button type="submit" class="btn btn-primary">{{ $step->nextLabel() }}</button>
        </div>
    </div>
</form>
@endsection
