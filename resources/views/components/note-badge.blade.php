{{-- The note icon on a card or a table row: click it to read the note in a
     popover, whose Edit button goes on to the record's own edit modal.

     `edit` is a selector for that button — see the note popover rule. Renders
     nothing at all without a note, which is what makes it a drop-in for the
     `@if ($thing->note)` blocks it replaced. --}}
@props(['note', 'edit' => null, 'label' => 'note', 'size' => 13])

@if (filled($note))
    <button type="button" {{ $attributes->merge(['class' => 'note-badge']) }}
            data-note-popover
            data-note="{{ $note }}"
            @if ($edit) data-note-edit="{{ $edit }}" @endif
            aria-expanded="false"
            aria-label="Show {{ $label }}">
        <x-icon-notepad :width="$size" :height="$size" />
    </button>
@endif
