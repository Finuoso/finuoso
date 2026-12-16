<label class="form-label fw-bold" for="anTermMonths">Loan term</label>
<div class="input-group">
    <input type="number" min="1" max="480"
           @class(['form-control', 'is-invalid' => $errors->has('term_months')])
           id="anTermMonths" name="term_months" value="{{ $input['term_months'] ?? 36 }}">
    <span class="input-group-text">mo</span>
</div>
@include('debts.analyzer.fields._error', ['names' => 'term_months'])
