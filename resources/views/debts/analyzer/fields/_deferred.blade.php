{{-- The 0 before it is what makes an unticked box post a value, so a carried
     tick can be taken back (the wizard rule on checkboxes). The single form
     disables the whole fieldset for a loan, which drops both. --}}
<input type="hidden" name="deferred_interest" value="0">
<div class="form-check">
    <input class="form-check-input" type="checkbox" id="anDeferred"
           name="deferred_interest" value="1" @checked(filter_var($input['deferred_interest'] ?? false, FILTER_VALIDATE_BOOLEAN))>
    <label class="form-check-label fw-bold" for="anDeferred">Interest is deferred, not waived</label>
    <div class="form-text">Store and medical cards, typically. Miss the deadline and every month of
        interest since the start is charged at once.</div>
</div>
