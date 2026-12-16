{{-- A payee rule's fields, shared by the edit dialog's rule section and the bulk
     Categorize dialog's "From now on" tick (the ledger-rule rule in
     docs/csv-import-rules.md). The category is not here: a rule files into
     whatever the dialog's own picker holds.

     $prefix makes the ids, per the page-module rule. $named gives the fields
     their rule[...] names, for the edit dialog, whose fields post with its form;
     the bulk dialog posts through apiFetch and reads them by element instead.

     The reach line under the pattern is what the pattern would claim in this
     ledger, read from GET rules/reach as the reader types, and the checkbox under
     it appears only when that reach holds uncategorized rows. --}}
<div data-rule-fields data-reach-url="{{ route('ledger.rules.reach', $account, false) }}">
    <label class="form-label small fw-semibold mb-1" for="{{ $prefix }}Pattern">Text to look for</label>
    <div class="input-group input-group-sm">
        <input type="text" class="form-control" id="{{ $prefix }}Pattern" maxlength="100" autocomplete="off"
               @if ($named) name="rule[pattern]" @endif
               aria-describedby="{{ $prefix }}Reach" data-rule-pattern>
        <select class="form-select flex-grow-0 w-auto" id="{{ $prefix }}MatchField" aria-label="Look in"
                @if ($named) name="rule[match_field]" @endif data-rule-match-field>
            @foreach (\App\Enums\RuleMatchField::cases() as $field)
                <option value="{{ $field->value }}">in {{ Str::lower($field->label()) }}</option>
            @endforeach
        </select>
    </div>
    <div class="form-text" id="{{ $prefix }}Reach" aria-live="polite" data-rule-reach></div>
    <div class="form-check mt-1 d-none" data-rule-waiting>
        @if ($named)
            <input type="hidden" name="rule[file_waiting]" value="0">
        @endif
        <input class="form-check-input" type="checkbox" id="{{ $prefix }}FileWaiting" value="1" checked
               @if ($named) name="rule[file_waiting]" @endif data-rule-file-waiting>
        <label class="form-check-label small" for="{{ $prefix }}FileWaiting" data-rule-waiting-label></label>
    </div>
</div>
