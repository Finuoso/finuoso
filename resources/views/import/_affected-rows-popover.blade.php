{{-- The "N rows" affordance shared by both preview category cards — a
     focus-triggered Bootstrap popover naming which payees a picker's choice
     would touch, so a card that fans a choice out to many rows is not asking
     the reader to trust a bare number. Payee only (no date/amount) and
     deduped server-side (ImportController::affectedPayees()) to keep the
     popover as small as the information actually needs — a repeat merchant
     is most of why a row count runs high. `.rows-popover` (app.scss) grows
     then scrolls rather than a "+N more" tail, the same treatment the
     note-popover rule gives a long note. `trigger: focus` (wired in
     import-preview.js) needs no dismiss logic of its own — there is nothing
     clickable inside the popover to fight it, unlike the note-popover rule's
     case. --}}
@php
    $summary = collect($payees)->implode("\n");
@endphp

<button type="button" class="btn btn-link btn-sm p-0 align-baseline text-body-secondary fw-normal"
        data-bs-toggle="popover" data-bs-trigger="focus" data-bs-custom-class="rows-popover"
        data-bs-content="{{ $summary }}">
    {{ $count }} {{ Str::plural('row', $count) }}
</button>
