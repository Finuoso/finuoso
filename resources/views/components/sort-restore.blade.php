@props(['for', 'manual' => false])
{{-- The way back from a column sort: put it in the card header of the table whose id
     is `for`. Hidden until resources/js/sortable-table.js sorts that table. `manual`
     is for a list the reader puts in order themselves. --}}
<button type="button" {{ $attributes->class('btn btn-link btn-sm p-0') }} data-sort-restore="{{ $for }}" hidden>{{ $manual ? 'Back to my order' : 'Original order' }}</button>
