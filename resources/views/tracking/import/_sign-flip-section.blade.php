{{-- One cash-flow section's sign-convention state and its one control. Shared
     by _sign-banner.blade.php, which @includes this twice — once for Cash
     Out/Transfer, once for Cash In — because the two sections carry
     independent flip decisions (see the sign-convention rule in
     docs/csv-import-rules.md) and the five-branch logic below would otherwise
     be duplicated whole.

     The control is a submit that re-previews, deliberately not a checkbox,
     for the same reason as the Apply-mappings formaction: a checkbox could be
     toggled and then committed with no round trip, leaving the grid showing
     figures that are not the ones being written, while a submit keeps the
     rendered grid and the hidden field in lockstep by construction and needs
     no JS.

     Parameters:
       $label                     heading text for this section
       $fieldName                 the field this section's button submits
                                   ('set_flip' | 'set_flip_income')
       $flip                      the flip this section's grid was built with
       $autoFlipped               nobody asked and the census decided for them
       $signed / $negative        this section's own tally
       $readsAsInverted           this section's own "wants flipping" verdict
       $readsAsWorksheetSigned    this section's own "already correct" verdict
       $normalNoun                what an ordinary amount is called here
                                   ("spending" for Cash Out, "income" for Cash In)
       $creditNoun                what a corrected one is called here
                                   ("refunds" for Cash Out, "clawbacks" for Cash In) --}}

@php($positive = $signed - $negative)
@php($counts = $negative.' of '.$signed.' amounts under '.$label.' in this file are negative')

@if ($autoFlipped)
    <div class="alert alert-warning d-flex flex-column flex-sm-row align-items-sm-center gap-3">
        <div class="flex-grow-1">
            <strong>These signs look inverted &mdash; flipped for you.</strong>
            {{ $counts }}. The signs under {{ $label }} have been flipped, so the figures
            below are the ones that will be written.
        </div>
        <button type="submit" name="{{ $fieldName }}" value="0" class="btn btn-sm btn-outline-secondary text-nowrap flex-shrink-0"
                formaction="{{ route('tracking.import.preview', $year) }}">Use the file's signs as written</button>
    </div>
@elseif ($flip && $readsAsWorksheetSigned)
    <div class="alert alert-warning d-flex flex-column flex-sm-row align-items-sm-center gap-3">
        <div class="flex-grow-1">
            <strong>This file may not need flipping.</strong>
            {{ $positive }} of {{ $signed }} amounts under {{ $label }} are already positive, so
            flipping them records that many credits rather than that many months of {{ $normalNoun }}.
        </div>
        <button type="submit" name="{{ $fieldName }}" value="0" class="btn btn-sm btn-warning text-nowrap flex-shrink-0"
                formaction="{{ route('tracking.import.preview', $year) }}">Use the file's signs as written</button>
    </div>
@elseif ($flip)
    <div class="alert alert-info py-2 small d-flex flex-column flex-sm-row align-items-sm-center gap-3">
        <div class="flex-grow-1">
            Signs flipped under {{ $label }}.
        </div>
        <button type="submit" name="{{ $fieldName }}" value="0" class="btn btn-sm btn-outline-secondary text-nowrap flex-shrink-0"
                formaction="{{ route('tracking.import.preview', $year) }}">Use the file's signs as written</button>
    </div>
@elseif ($readsAsInverted)
    {{-- Reachable only from an explicit choice — the button above, or the
         upload box deliberately left off after seeing this. Say it again, but
         change nothing: the user has answered this question once already. --}}
    <div class="alert alert-warning d-flex flex-column flex-sm-row align-items-sm-center gap-3">
        <div class="flex-grow-1">
            <strong>These signs still look inverted.</strong>
            {{ $counts }}. Imported as written, those become credits &mdash; {{ $creditNoun }} &mdash;
            rather than {{ $normalNoun }}.
        </div>
        <button type="submit" name="{{ $fieldName }}" value="1" class="btn btn-sm btn-warning text-nowrap flex-shrink-0"
                formaction="{{ route('tracking.import.preview', $year) }}">Flip the signs</button>
    </div>
@else
    <div class="alert alert-secondary py-2 small d-flex flex-column flex-sm-row align-items-sm-center gap-3">
        <div class="flex-grow-1">
            Signs under {{ $label }} are being taken from the file exactly as written.
            A negative imports as a credit.
        </div>
        <button type="submit" name="{{ $fieldName }}" value="1" class="btn btn-sm btn-outline-secondary text-nowrap flex-shrink-0"
                formaction="{{ route('tracking.import.preview', $year) }}">Flip {{ $label }}</button>
    </div>
@endif
