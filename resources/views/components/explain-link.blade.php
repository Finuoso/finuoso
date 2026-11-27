@props(['key', 'params' => [], 'label' => 'How is this worked out?'])

{{-- The quiet affordance beside a computed figure. One per card rather than one
     per figure — the modal's own footer reaches the siblings through the
     explainer's related() list, so a card carrying four numbers still costs the
     page one link.

     Whether it appears at all is the **caller's** business, the same rule
     x-toolbar-actions follows: a page with no figure to explain simply does not
     render this, so there is no `when` prop to get wrong and no way to offer a
     link whose explanation would 404.

     `params` are query parameters forwarded to GET /explain/{key} — the year on
     the insurance grid, the course on the simulation card. Live slider positions
     are **not** passed here: explain.js reads those off the page at the moment
     the dialog opens, because a value rendered into this attribute would be the
     one the page loaded with. --}}
{{-- class() rather than merge(), so a caller passing a utility class adds to
     these rather than emitting a second class attribute beside them. --}}
<button type="button"
        data-explain="{{ $key }}"
        @if ($params) data-explain-params="{{ json_encode($params) }}" @endif
        {{ $attributes->class(['btn', 'btn-link', 'explain-link']) }}>
    <x-icon-question class="explain-link-icon" />{{ $label }}
</button>
