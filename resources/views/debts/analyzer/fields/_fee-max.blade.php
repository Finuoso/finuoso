<label class="form-label" for="anFeeMax">Fee cap</label>
<div class="input-group"><span class="input-group-text">$</span>
    <input type="text" inputmode="decimal"
           @class(['form-control', 'money-input', 'is-invalid' => $errors->has('fee_max')])
           id="anFeeMax" name="fee_max" value="{{ $input['fee_max'] ?? '' }}"></div>
@include('debts.analyzer.fields._error', ['names' => 'fee_max'])
