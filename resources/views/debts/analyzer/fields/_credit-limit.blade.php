<label class="form-label" for="anCreditLimit">Credit limit
    <span class="text-muted fw-normal">(optional)</span></label>
<div class="input-group"><span class="input-group-text">$</span>
    <input type="text" inputmode="decimal"
           @class(['form-control', 'money-input', 'is-invalid' => $errors->has('credit_limit')])
           id="anCreditLimit" name="credit_limit" value="{{ $input['credit_limit'] ?? '' }}"></div>
@include('debts.analyzer.fields._error', ['names' => 'credit_limit'])
<div class="form-text">The new card's limit. The balance and the fee both have to fit under it, so only
    that much moves.</div>
