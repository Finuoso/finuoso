<label class="form-label fw-bold" for="anPromoApr">Promotional APR</label>
<div class="input-group">
    <input type="number" step="0.0001" min="0" max="100"
           @class(['form-control', 'is-invalid' => $errors->has('promo_apr_pct')])
           id="anPromoApr" name="promo_apr_pct" value="{{ $input['promo_apr_pct'] ?? 0 }}">
    <span class="input-group-text">%</span>
</div>
@include('debts.analyzer.fields._error', ['names' => 'promo_apr_pct'])
