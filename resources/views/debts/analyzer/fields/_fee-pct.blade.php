<label class="form-label fw-bold" for="anFeePct">Fee</label>
<div class="input-group">
    <input type="number" step="0.01" min="0" max="100"
           @class(['form-control', 'is-invalid' => $errors->has('fee_pct')])
           id="anFeePct" name="fee_pct" value="{{ $input['fee_pct'] ?? 3 }}" required>
    <span class="input-group-text">%</span>
</div>
@include('debts.analyzer.fields._error', ['names' => 'fee_pct'])
<div class="form-text">Charged up front, to both courses — it is a percentage of what moves, so paying
    down first is cheaper.</div>
