@props(['label'])
{{-- The grip on a row the reader can move; see resources/js/reorder-list.js for the
     markup around it. A span rather than a button: Firefox does not start a drag
     from a button. --}}
<span {{ $attributes->class('drag-handle') }} role="button" tabindex="0"
      aria-label="Move {{ $label }}. Use the up and down arrow keys."
      title="Drag to reorder"></span>
