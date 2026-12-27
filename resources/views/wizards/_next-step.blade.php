{{-- Where a submit goes when no button says otherwise, and what Enter presses.

     The hidden field is the default destination; a pressed button's own
     name/value is appended after it and PHP takes the last of a repeated key,
     which is how Back overrides it.

     The nameless button is the half that was missing until 2026-11-29. Pressing
     Enter in a text field does not submit "with no button" as was long assumed
     here: the browser clicks the form's *default button*, the first submit
     button in the form, and in a wizard that is Back. So Enter in a figure box
     went backwards. This button comes first, carries no name, and so submits
     only the hidden field above it: forward. Visually hidden rather than
     display:none, since an unrendered default button is not reliably clicked,
     and out of the tab order and the accessibility tree, since it duplicates the
     visible Next. Include this partial before any other button in the form.

     Not on the intro: it has no Back, so its visible Next is already the first
     submit button and a second one is only a stray for a tool to find.

     $nextLabel is for a screen whose visible button says something other than
     the step's own label, so the two never disagree about where forward goes. --}}
<input type="hidden" name="step" value="{{ $step->next()->index }}">
@unless ($step->isIntro())
    <button type="submit" class="visually-hidden" tabindex="-1" aria-hidden="true">{{ $nextLabel ?? $step->nextLabel() }}</button>
@endunless
