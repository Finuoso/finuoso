<label class="form-label fw-bold" for="anPromoMonths">Promotion lasts</label>
<div class="input-group">
    <input type="number" min="1" max="60"
           @class(['form-control', 'is-invalid' => $errors->has('promo_months')])
           id="anPromoMonths" name="promo_months" value="{{ $input['promo_months'] ?? 12 }}">
    <span class="input-group-text">mo</span>
</div>
@include('debts.analyzer.fields._error', ['names' => 'promo_months'])
