@props(['key', 'label' => 'What is this?', 'collapse' => null])

{{-- The quiet affordance beside something the reader may not know the name of.

     Sibling to x-explain-link, and the difference between them is the whole
     reason both exist: that one says "how was this number reached", this one
     says "what is this thing for". A page may carry both, and a reader who
     presses the wrong one is not badly served by either.

     Whether it appears at all is the caller's business, the rule x-explain-link
     and x-toolbar-actions both follow — there is no `when` prop to get wrong and
     no way to offer a link whose topic would 404.

     class() rather than merge(), so a caller passing a utility class adds to
     these rather than emitting a second class attribute beside them. --}}
{{-- `collapse` (sm, md or lg) is for a link in a header: below that breakpoint the
     label is visually hidden and the ? stands alone, with the label as its title
     and still read aloud. Measured per caller, like x-toolbar-actions' prop; left
     null, nothing changes. A link inside a sentence never takes it, since there
     the label is the text. --}}
<button type="button"
        data-help="{{ $key }}"
        @if ($collapse) title="{{ $label }}" @endif
        {{ $attributes->class(['btn', 'btn-link', 'explain-link', 'explain-link-collapse-'.$collapse => $collapse]) }}>
    <x-icon-question class="explain-link-icon" /><span class="explain-link-label">{{ $label }}</span>
</button>
