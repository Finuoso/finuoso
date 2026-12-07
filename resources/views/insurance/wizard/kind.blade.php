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
    {{-- The default destination, overridden by whichever button was pressed:
         a submit button's own name/value is appended *after* this field, and
         PHP takes the last of a repeated key. That ordering is load-bearing and
         is why this field is here rather than the buttons carrying the only
         answer.

         The nameless button is what Enter presses. Enter in a text field does
         not submit "with no button", as this comment used to assume: the
         browser clicks the form's default button, the first submit button in
         it, and below that is Back — so Enter in a figure box went backwards.
         This one comes first, carries no name, and so submits only the hidden
         field above it: forward. Visually hidden rather than display:none,
         since an unrendered default button is not reliably clicked, and out of
         the tab order and the accessibility tree, since it duplicates the
         visible Next. Keep it before every other button in the form. --}}
    <input type="hidden" name="step" value="{{ $step->next()->index }}">
    <button type="submit" class="visually-hidden" tabindex="-1" aria-hidden="true">{{ $step->nextLabel() }}</button>
    @include('insurance.wizard._carry', ['skip' => $kind])

    <div class="card mb-4">
        <div class="card-header">
            <span class="fw-semibold">{{ $kind->sectionHeading() }}</span>
            <span class="d-block small text-body-secondary">{{ $kind->description() }}</span>
            <span class="d-block small text-body-tertiary">{{ $kind->effect() }}</span>
        </div>

        <div class="card-body">
            @if ($mine->isEmpty())
                <p class="text-muted mb-0">Nothing to suggest here. You can add rows of this kind
                    later from the grid.</p>
            @else
                @foreach ($mine as $i => $row)
                    <div class="wizard-row {{ $loop->last ? '' : 'mb-4 pb-3 border-bottom' }}">
                        <div class="form-check mb-2">
                            {{-- The 0 before it is what makes an unticked box post
                                 a value: a bare checkbox posts nothing when off,
                                 and the row would then read as ticked from its
                                 seed on the way back. --}}
                            <input type="hidden" name="rows[{{ $i }}][checked]" value="0">
                            <input class="form-check-input" type="checkbox" value="1"
                                   name="rows[{{ $i }}][checked]" id="row{{ $i }}check"
                                   @checked($row['checked'])>
                            <label class="form-check-label fw-semibold" for="row{{ $i }}check">
                                Include this
                            </label>
                        </div>

                        <input type="hidden" name="rows[{{ $i }}][kind]" value="{{ $row['kind']->value }}">
                        <input type="hidden" name="rows[{{ $i }}][link]" value="{{ $row['link']?->value }}">
                        <input type="hidden" name="rows[{{ $i }}][link_id]" value="{{ $row['link_id'] }}">
                        <input type="hidden" name="rows[{{ $i }}][source]" value="{{ $row['source'] }}">
                        <input type="hidden" name="rows[{{ $i }}][prompt]" value="{{ $row['prompt'] }}">

                        <div class="row g-2">
                            <div class="col-12 col-md-5">
                                <label class="form-label small" for="row{{ $i }}name">Name</label>
                                <input type="text" class="form-control" id="row{{ $i }}name"
                                       name="rows[{{ $i }}][name]" maxlength="60" value="{{ $row['name'] }}">
                            </div>

                            <div class="col-7 col-md-4">
                                <label class="form-label small" for="row{{ $i }}amount">
                                    {{ $kind === App\Enums\InsuranceLineItemKind::Liability ? 'Balance today' : 'Amount in the first year' }}
                                </label>
                                <div class="input-group">
                                    <span class="input-group-text">$</span>
                                    <input type="text" inputmode="decimal" class="form-control money-input"
                                           id="row{{ $i }}amount" name="rows[{{ $i }}][amount]"
                                           value="{{ $row['amount'] }}"
                                           @if ($row['link']) readonly @endif>
                                </div>
                            </div>

                            {{-- Growth is hidden for exactly the rows the writer
                                 would discard it for — a liability, or anything
                                 linked — rather than being shown and ignored.
                                 Same rule the line-item modal follows. --}}
                            @if ($kind !== App\Enums\InsuranceLineItemKind::Liability && ! $row['link'])
                                <div class="col-5 col-md-3">
                                    <label class="form-label small" for="row{{ $i }}growth">Growth</label>
                                    <div class="input-group">
                                        <input type="text" inputmode="decimal" class="form-control"
                                               id="row{{ $i }}growth" name="rows[{{ $i }}][growth_pct]"
                                               value="{{ $row['growth_pct'] }}">
                                        <span class="input-group-text">%</span>
                                    </div>
                                </div>
                            @else
                                <input type="hidden" name="rows[{{ $i }}][growth_pct]" value="{{ $row['growth_pct'] }}">
                            @endif
                        </div>

                        @if ($row['source'])
                            <p class="small text-body-secondary mb-0 mt-2">{{ $row['source'] }}</p>
                        @endif
                        @if ($row['prompt'])
                            <p class="small text-body-tertiary mb-0 mt-2">{{ $row['prompt'] }}</p>
                        @endif
                    </div>
                @endforeach
            @endif
        </div>

        <div class="card-footer d-flex flex-wrap justify-content-between align-items-center gap-2">
            <span class="d-flex align-items-center gap-2">
                {{-- Back posts the same form to the same action; only the step
                     number differs, which is why the controller needs no branch.
                     formnovalidate so going back is never blocked by something
                     half-typed on the way forward. --}}
                <button type="submit" class="btn btn-outline-secondary" formnovalidate
                        name="step" value="{{ $step->previous()->index }}">Back</button>
                <x-help-link :key="'insurance-kind-'.str_replace('_', '-', $kind->value)" label="Tell me more" />
            </span>
            <button type="submit" class="btn btn-primary">{{ $step->nextLabel() }}</button>
        </div>
    </div>
</form>
@endsection
