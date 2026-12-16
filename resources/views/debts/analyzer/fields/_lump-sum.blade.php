<label class="form-label" for="anLumpSum">Cash you would put in now
    <span class="text-muted fw-normal">(optional)</span></label>
<div class="input-group"><span class="input-group-text">$</span>
    <input type="text" inputmode="decimal"
           @class(['form-control', 'money-input', 'is-invalid' => $errors->has('lump_sum')])
           id="anLumpSum" name="lump_sum" value="{{ ($input['lump_sum'] ?? null) ?: '' }}"></div>
@include('debts.analyzer.fields._error', ['names' => 'lump_sum'])
@if ($goalSeeds)
    <div class="form-text">
        From savings:
        @foreach ($goalSeeds as $seed)
            <button type="button" class="btn btn-link btn-sm p-0 align-baseline"
                    data-seed-amount="{{ $seed['amount'] }}"
                    data-seed-target="#anLumpSum">{{ $seed['name'] }}
                ({{ Illuminate\Support\Number::currency($seed['amount']) }})</button>@if (! $loop->last),@endif
        @endforeach
    </div>
@endif
<div class="form-text">Keep enough back for emergencies, or the debt comes straight back.</div>
