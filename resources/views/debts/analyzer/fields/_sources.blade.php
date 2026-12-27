{{-- A checkbox per debt carrying the id in its own name, with its amount
     disabled alongside, so an unticked row submits nothing at all. The action
     modal's contract verbatim: no fieldset cloner, no array bookkeeping. The
     row index is the debt's place in the list, which OfferWizard::read() keys
     carried rows by too. A fresh form ticks nothing: this weighs an offer against
     balances the reader chooses, not a default guess. $bare drops the label where a screen's heading
     already asks the question. --}}
@php($ticked = collect($input['sources'] ?? [])
    ->filter(fn ($row) => is_array($row) && isset($row['debt_id']))
    ->mapWithKeys(fn ($row) => [(int) $row['debt_id'] => $row['amount'] ?? null]))
@unless ($bare ?? false)
    <label class="form-label fw-bold">Balances to move</label>
@endunless
<div class="form-text mt-0 mb-2">One offer often clears several balances — a consolidation loan always
    does. Tick each one and leave its amount blank to move the lot; a partial move leaves you with two
    balances to pay.</div>
@foreach ($debts as $debt)
    @php($on = $ticked->has($debt->id))
    <div class="d-flex flex-wrap align-items-center gap-2 mb-1" data-multi-row>
        <div class="form-check mb-0">
            <input class="form-check-input" type="checkbox" data-multi-check
                   id="anSrc{{ $debt->id }}"
                   name="sources[{{ $loop->index }}][debt_id]"
                   value="{{ $debt->id }}"
                   data-committed="{{ app(\App\Services\DebtPayoffCalculator::class)->committedPayment($debt) }}"
                   data-balance="{{ \App\Support\Money::plain($debt->balance) }}"
                   @checked($on)>
            <label class="form-check-label" for="anSrc{{ $debt->id }}">
                {{ $debt->name }} —
                {{ Illuminate\Support\Number::currency((float) $debt->balance) }}
                at {{ rtrim(rtrim($debt->apr_pct, '0'), '.') }}%
            </label>
        </div>
        <div class="input-group input-group-sm flex-grow-0" style="width: 9rem;">
            <span class="input-group-text">$</span>
            <input type="text" inputmode="decimal" class="form-control money-input"
                   data-multi-amount placeholder="all of it"
                   aria-label="Amount to move from {{ $debt->name }}"
                   name="sources[{{ $loop->index }}][amount]"
                   value="{{ $ticked[$debt->id] ?? '' }}" @disabled(! $on)>
        </div>
    </div>
@endforeach
<div class="form-text" data-source-minimums></div>
@include('debts.analyzer.fields._error', ['names' => ['sources', 'sources.*', 'sources.*.debt_id', 'sources.*.amount']])
