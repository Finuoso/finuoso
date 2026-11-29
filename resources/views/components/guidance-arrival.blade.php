@props(['arrival' => null])

{{--
    Why the reader is here, when a nudge's button sent them — the arrival rule in
    docs/guidance-framework.md. Null is the ordinary visit and renders nothing.

    About one record, the note is a template rather than markup on the page:
    resources/js/guidance-arrival.js presses that record's own modal trigger
    (the row button marked data-guidance-arrival) and moves the note into the
    modal it opened, along with the two hidden fields App\Guidance\FollowThrough
    reads after the save. The help link inside it is a plain link aimed at the
    pop-out window's name rather than the help-link component, because that one
    opens a modal and Bootstrap cannot stack a second one over the first.

    About several records, nothing opens: the note is a visible strip and the
    page highlights the rows it named.

    The title is the nudge's own, read from the snapshot. Nothing in the URL
    becomes text on this page.
--}}
@if ($arrival)
    @if ($arrival->target !== null)
        <template id="guidanceArrivalNote">
            <div class="alert alert-info small py-2 mb-3 d-flex flex-wrap align-items-center gap-2" data-guidance-arrival-note>
                <span class="flex-grow-1">From your suggestions: <strong>{{ $arrival->title }}</strong></span>
                @if ($arrival->helpUrl())
                    <a class="btn btn-link btn-sm p-0 explain-link" href="{{ $arrival->helpUrl() }}"
                       target="finuoso-help"><x-icon-question class="explain-link-icon" />What is this?</a>
                @endif
                <input type="hidden" name="{{ \App\Guidance\FollowThrough::KEY }}" value="{{ $arrival->key }}">
                <input type="hidden" name="{{ \App\Guidance\FollowThrough::TARGET }}" value="{{ $arrival->target }}">
            </div>
        </template>
    @else
        <div class="alert alert-info d-flex flex-wrap align-items-center gap-2" role="status" data-guidance-arrival-strip>
            <span class="flex-grow-1">From your suggestions: <strong>{{ $arrival->title }}</strong>. They are highlighted below.</span>
            @if ($arrival->helpKey)
                <x-help-link :key="$arrival->helpKey" class="btn-sm p-0" />
            @endif
        </div>
    @endif
@endif
