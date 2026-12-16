{{-- Both labels are always drawn, one hidden, so the single form's kind
     switch can swap them without a round trip. --}}
<label class="form-label fw-bold" for="anGotoApr">
    <span data-offer-label="balance_transfer" @if ($isLoan) hidden @endif>Rate after the promotion</span>
    <span data-offer-label="consolidation_loan" @unless ($isLoan) hidden @endunless>Loan APR</span>
</label>
<div class="input-group">
    <input type="number" step="0.0001" min="0" max="100"
           @class(['form-control', 'is-invalid' => $errors->has('goto_apr_pct')])
           id="anGotoApr" name="goto_apr_pct" value="{{ $input['goto_apr_pct'] ?? '' }}" required>
    <span class="input-group-text">%</span>
</div>
@include('debts.analyzer.fields._error', ['names' => 'goto_apr_pct'])
