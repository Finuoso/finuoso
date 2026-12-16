<label class="form-label fw-bold" for="anName">Name it
    <span class="text-muted fw-normal">(optional)</span></label>
<input type="text" @class(['form-control', 'is-invalid' => $errors->has('name')]) id="anName" name="name"
       maxlength="60" value="{{ $input['name'] ?? '' }}"
       placeholder="{{ $isLoan ? 'Consolidation loan' : 'Transferred balance' }}">
@include('debts.analyzer.fields._error', ['names' => 'name'])
