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
     visible Next. Include this partial before any other button in the form. --}}
<input type="hidden" name="step" value="{{ $step->next()->index }}">
<button type="submit" class="visually-hidden" tabindex="-1" aria-hidden="true">{{ $step->nextLabel() }}</button>
