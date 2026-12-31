{{--
    Keeping a broken-down deposit as a paycheck, for the split editor to show
    beside it (ledger-splits.js). Its fields post with the transaction, so Cancel
    keeps nothing. The paycheck rule in docs/bills-rules.md.
--}}
<fieldset class="border-top mt-2 pt-2 d-none" id="txnPaycheckSave" disabled>
    {{-- The saved paycheck these rows came from, or blank. --}}
    <input type="hidden" name="paycheck_id" id="txnPaycheckId">
    <div class="form-check">
        <input class="form-check-input" type="checkbox" id="txnSavePaycheck" name="save_paycheck" value="1">
        <label class="form-check-label" for="txnSavePaycheck" id="txnSavePaycheckLabel"
               data-new="Save as my paycheck" data-update="Save these amounts to my paycheck">Save as my paycheck</label>
    </div>
    <div class="d-none mt-2" id="txnPaycheckSchedule">
        <div class="row g-2">
            <div class="col-sm-6">
                <label class="form-label small mb-1" for="txnPaycheckFrequency">How often</label>
                <select class="form-select form-select-sm" id="txnPaycheckFrequency" name="paycheck_frequency">
                    @foreach (\App\Enums\BillFrequency::cases() as $frequency)
                        <option value="{{ $frequency->value }}" @selected($frequency === \App\Enums\BillFrequency::Biweekly)>{{ ucfirst($frequency->label()) }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-sm-6 d-none" id="txnPaycheckSecondDayField">
                <label class="form-label small mb-1" for="txnPaycheckSecondDay">The other payday</label>
                <select class="form-select form-select-sm" id="txnPaycheckSecondDay" name="paycheck_second_day">
                    @include('bills.partials._second-day-options')
                </select>
            </div>
        </div>
        <div class="form-text">Paydays are counted from this deposit's date. You can change them on the <a href="{{ route('bills.index') }}" target="_blank" rel="noopener">bills page</a>.</div>
    </div>
</fieldset>
