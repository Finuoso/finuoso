{{--
    A sign-in prompt: one message, shown once (docs/prompt-rules.md).

    $promptKey and $promptMessage arrive from the view composer in
    AppServiceProvider, which is where the gating lives — the flag, the sign-in
    marker, and whether any prompt is due. Null far more often than not, and null
    renders nothing, so the layout includes this unconditionally.

    A card in the page rather than a modal, so it can never stack on a modal a
    page opens by itself (the category setup a new account meets first). Drawn
    apart from the guidance banner on purpose — a prompt is not a suggestion
    about the data, and it answers to Dismiss and Remind me later, not to
    /guidance.

    The buttons sit beside the text while it runs to three lines or fewer, and
    drop beneath it past that: they cannot shrink, so the text took all of the
    squeeze. Which one applies depends on the width, so prompts.js measures it.
--}}
@if ($promptMessage)
    <div class="card border-primary-subtle mt-3" role="status" data-prompt="{{ $promptKey }}">
        <div class="card-body d-flex flex-column flex-sm-row align-items-sm-center gap-3" data-prompt-layout>
            <div class="flex-grow-1">
                <h2 class="h6 mb-1">{{ $promptMessage->title }}</h2>
                <p class="mb-0 small" data-prompt-body>{{ $promptMessage->body }}</p>
            </div>

            <div class="d-flex flex-wrap align-items-center gap-2 flex-shrink-0">
                <a class="btn btn-sm btn-primary" href="{{ $promptMessage->ctaUrl }}"
                   data-prompt-action="acted">{{ $promptMessage->ctaLabel }}</a>
                <button type="button" class="btn btn-sm btn-link text-body-secondary text-decoration-none"
                        data-prompt-action="later">Remind me later</button>
                <button type="button" class="btn btn-sm btn-link text-body-secondary text-decoration-none"
                        data-prompt-action="dismiss">Dismiss</button>
            </div>
        </div>
    </div>
@endif
