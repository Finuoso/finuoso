{{--
    The single highest-priority open nudge, drawn above the page's own content.

    $nudge and $dismissible arrive from the view composer in AppServiceProvider,
    which is also where the gating lives — the landing route, the off switch, and
    whether there is anything to say. $nudge is null far more often than not, and
    null renders nothing at all, so the layout includes this unconditionally.

    The app's first reusable banner. The ~24 hand-rolled alert blocks elsewhere are
    deliberately not unified onto it (there is a ROADMAP entry); this one exists
    because guidance is the only alert in the app that nobody asked to see, which
    is what earns it a dismiss control and a severity of its own.
--}}
@if ($nudge)
    <div class="alert alert-{{ $nudge->severity->variant() }} d-flex flex-column flex-sm-row align-items-sm-center gap-3 mt-3 mb-0"
         role="status" data-guidance-nudge="{{ $nudge->key }}">
        <div class="flex-grow-1">
            <h2 class="h6 mb-1">{{ $nudge->title }}</h2>
            <p class="mb-0 small">{{ $nudge->body }}</p>
        </div>

        <div class="d-flex flex-wrap align-items-center gap-2 flex-shrink-0">
            <a class="btn btn-sm btn-{{ $nudge->severity->buttonVariant() }}"
               href="{{ $nudge->ctaUrl }}">{{ $nudge->ctaLabel }}</a>

            {{-- Before the two suppression controls, because "what is this?" is
                 a question about the suggestion and the other two are answers to
                 it — a reader should be able to find out what is being asked
                 before being offered a way to make it go away. Rendered only
                 where the rule names a topic, so there is no dead link. --}}
            @if ($helpKey)
                <x-help-link :key="$helpKey" class="btn-sm p-0" />
            @endif

            {{-- Both controls are hidden together: a rule that cannot be dismissed
                 cannot be snoozed either, or "not now" would just be a slower way
                 of getting around it. Both carry their resulting date inline
                 (suppressionLabels() on the composer above) rather than reading
                 as interchangeable — see the guidance-framework notes on why
                 Dismiss is a labeled button here rather than a bare close icon. --}}
            @if ($dismissible)
                <button type="button" class="btn btn-sm btn-link text-body-secondary text-decoration-none"
                        data-guidance-action="snooze">{{ $laterLabel }}</button>
                <button type="button" class="btn btn-sm btn-link text-body-secondary text-decoration-none"
                        @if ($dismissTitle) title="{{ $dismissTitle }}" @endif
                        data-guidance-action="dismiss">{{ $dismissLabel }}</button>
            @endif
        </div>
    </div>
@endif
