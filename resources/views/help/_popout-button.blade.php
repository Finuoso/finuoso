{{-- Opens this help page in a small window of its own, so it can sit beside the
     page it describes. Never drawn inside that window — the caller checks
     $popout — since a pop-out offering to pop out is a loop.

     An ordinary link to the same page with popout=1, aimed at a named window, so
     it still works with scripting off; resources/js/help-popout.js upgrades it to
     a minimal popup and sends this tab back to where the reader was, so the same
     article is not left open twice. $return is the topic's call to action, the
     destination once the reader has browsed around Help rather than arriving
     here straight from a page — see the pop-out rule in docs/help-rules.md.

     Hidden below md: a phone opens a "popup" as an ordinary tab, and this tab
     navigating away behind it would read as a bug rather than a convenience. --}}
<a href="{{ request()->fullUrlWithQuery(['popout' => 1]) }}"
   target="finuoso-help"
   class="btn btn-sm btn-outline-secondary help-popout-button d-none d-md-inline-flex align-items-center"
   data-help-popout
   @if (! empty($return)) data-popout-return="{{ $return }}" @endif
   title="Open help in its own window"
   aria-label="Open help in its own window">
    <x-icon-popout width="14" height="14" />
</a>
