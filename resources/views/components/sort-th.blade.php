@props(['type' => 'text'])
{{-- A heading that sorts its table's rows on click; see resources/js/sortable-table.js.
     The table carries data-sortable and each cell carries data-sort-value. --}}
<th data-sort-type="{{ $type }}" {{ $attributes }}><button type="button" class="sort-btn">{{ $slot }}</button></th>
