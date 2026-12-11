{{--
    A widget's "nothing here yet" state.

    Renders its own card-body rather than sitting inside the caller's, because it
    has to *be* the flex container: .card is display:flex/column and .card-body is
    flex:1 1 auto, so this fills whatever height .h-100 stretched the card to and
    centers in it. Pinned to the top instead — which is what every one of these
    used to do — a lone placeholder reads as a truncated first row of data in a
    card that is mostly blank.

    $message: what is missing. $action + $href: optional, the way to fix it.
    $action + $choose (true): the "this thing no longer exists" states of a
    spotlight, whose fix is pointing it at another subject — a button the
    dashboard's script opens the change picker from, rather than a link.

    $beforeSetUp (from the controller, inherited through the includes): while the
    account has no categories, a link action is replaced by a muted line, so Next
    Steps is the one call to action. Next Steps' own empty states pass false,
    since theirs are not ways into setting up.
--}}
<div class="card-body d-flex flex-column align-items-center justify-content-center text-center gap-2">
    <p class="text-muted mb-0">{{ $message }}</p>
    @if (! empty($choose))
        <button type="button" class="btn btn-outline-primary widget-configure">{{ $action }}</button>
    @elseif (isset($href) && ($beforeSetUp ?? false))
        <p class="small text-body-secondary mb-0">Starts once your budget is set up</p>
    @elseif (isset($href))
        <a class="btn btn-outline-primary" href="{{ $href }}">{{ $action }}</a>
    @endif
</div>
