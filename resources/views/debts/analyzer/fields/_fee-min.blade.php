<label class="form-label" for="anFeeMin">Minimum fee</label>
<div class="input-group"><span class="input-group-text">$</span>
    <input type="text" inputmode="decimal"
           @class(['form-control', 'money-input', 'is-invalid' => $errors->has('fee_min')])
           id="anFeeMin" name="fee_min" value="{{ $input['fee_min'] ?? '' }}"></div>
@include('debts.analyzer.fields._error', ['names' => 'fee_min'])
