@extends('layouts.app')

@section('title', 'Finuoso: Suggestions')

@section('content')
{{--
    The guidance deep dive. The banner shows one nudge and the Next Steps widget
    shows a few; this is the rest of the registry — what is being said, and what
    the user has already waved away. Waiting and All clear are not here at all:
    the controller drops both before building $sections, since neither names
    anything a reader can act on and both only grow with the registry.

    Sections come from the controller already grouped and emptied-out, so there
    is no state mapping here — App\Guidance\RuleState owns its own label, blurb,
    badge and whether it opens collapsed, the SavingsGoalStatus rule applied to a
    new enum. Showing stays open; Dismissed ships shut behind a count, since that
    list only grows as rules are waved away and most visits have nothing to do
    with it.

    Every row carries data-guidance-nudge so resources/js/guidance.js serves the
    controls here exactly as it serves the two surfaces, plus data-guidance-reload,
    because on this page an answer *moves* a row between sections rather than
    removing it — see that module.
--}}
<x-page-header title="Suggestions"
               lead="Everything Finuoso keeps an eye on, and where each one stands right now." />

@if (! $enabled)
    <div class="alert alert-secondary">
        Suggestions are turned off, so nothing is being checked.
        <a class="alert-link" href="{{ route('settings.general') }}">Turn them back on</a>
        in Settings to see this page fill in.
    </div>
@else
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
        <span class="text-body-secondary small" data-checked-seconds-ago="{{ $computedAt->diffInSeconds() }}">
            Last checked <span data-checked-ago-text>{{ $computedAt->diffForHumans() }}</span>.
        </span>

        {{-- A plain form post, not a fetch: there is one page this can be pressed
             from and a redirect back to it is the honest answer. The button is
             server-rendered disabled while the cooldown stands, so the limit is
             visible without JavaScript having to enforce it — the script below
             only takes the disabled state off again when the clock runs out. --}}
        <form method="POST" action="{{ route('guidance.refresh') }}" data-refresh-in="{{ $refreshAvailableIn }}">
            @csrf
            <button type="submit" class="btn btn-sm btn-outline-secondary" @disabled($refreshAvailableIn > 0)>
                Check again
            </button>
        </form>
    </div>

    @foreach ($sections as $section)
        @php($collapsed = $section['state']->collapsedByDefault())
        @php($panelId = 'guidance-'.$section['state']->value)
        <div class="card mb-4">
            {{-- The heading and its count stay out of the collapse: the number is
                 the useful part of a section nobody needs to open, and a card that
                 hid it would be asking to be opened to find out whether it is
                 worth opening. --}}
            <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
                <div>
                    <span class="fw-semibold">{{ $section['state']->label() }}</span>
                    <span class="badge {{ $section['state']->badgeClass() }} ms-1">{{ $section['rows']->count() }}</span>
                    <span class="d-block guidance-section-description text-body-secondary">{{ $section['state']->description() }}</span>
                </div>

                @if ($collapsed)
                    {{-- The budget report's Show/Hide detail control, and the same
                         two rules apply: the label is a CSS switch on Bootstrap's
                         own .collapsed class rather than a second copy of the
                         state, which is why the markup must ship `collapsed`
                         alongside aria-expanded="false" or it starts inverted. --}}
                    <button class="btn btn-sm btn-outline-secondary collapse-toggle collapsed" type="button"
                            data-bs-toggle="collapse" data-bs-target="#{{ $panelId }}"
                            aria-expanded="false" aria-controls="{{ $panelId }}">
                        <span class="when-collapsed">Show</span>
                        <span class="when-expanded">Hide</span>
                    </button>
                @endif
            </div>

            <ul class="list-group list-group-flush{{ $collapsed ? ' collapse' : '' }}" id="{{ $panelId }}">
                @foreach ($section['rows'] as $row)
                    @php($outcome = $row['outcome'])
                    <li class="list-group-item" data-guidance-nudge="{{ $outcome->key }}" data-guidance-reload>
                        <div class="fw-semibold small">{{ $row['label'] }}</div>

                        @if ($row['description'])
                            <p class="small text-body-secondary mb-0">{{ $row['description'] }}</p>
                        @endif

                        @if ($outcome->nudge)
                            <p class="small mb-1 mt-2">{{ $outcome->nudge->body }}</p>
                        @endif

                        @if ($outcome->is(App\Guidance\RuleState::Dismissed))
                            {{-- One echo rather than an inline @if/@else inside the
                                 sentence: Blade mis-parses a directive that opens
                                 mid-line and the enclosing @endif is left literal,
                                 which compiles to a 500. --}}
                            <p class="small text-body-secondary mb-2">
                                {{ $outcome->answerLabel() }}{{ $outcome->until
                                    ? ' — back on '.$outcome->until->isoFormat('D MMM YYYY').'.'
                                    : ' — this one will not come back on its own.' }}
                            </p>
                        @endif

                        @if ($outcome->nudge)
                            <div class="d-flex flex-wrap align-items-center gap-2 mt-2">
                                <a class="btn btn-sm btn-outline-{{ $outcome->nudge->severity->buttonVariant() }}"
                                   href="{{ $outcome->nudge->ctaUrl }}">{{ $outcome->nudge->ctaLabel }}</a>

                                {{-- The same affordance the banner and the widget
                                     carry. It sits on this page too rather than
                                     only on the two nudge surfaces, because this
                                     is where someone reads a rule they have never
                                     seen fire and wonders what it is about. --}}
                                @if ($row['helpKey'])
                                    <x-help-link :key="$row['helpKey']" class="btn-sm p-0" />
                                @endif

                                @if ($outcome->is(App\Guidance\RuleState::Dismissed))
                                    {{-- Deliberately not gated on dismissible(): this
                                         takes an answer back, which is the opposite of
                                         the thing that guard protects. --}}
                                    <button type="button" class="btn btn-sm btn-link text-decoration-none"
                                            data-guidance-action="restore">Show this again</button>
                                @elseif ($row['dismissible'])
                                    {{-- Same "Later · Sep 29" / "Dismiss · Sep 1" wording as the
                                         banner — this card is wide enough to carry the date inline
                                         rather than behind a hover, unlike the dashboard widget. --}}
                                    <button type="button" class="btn btn-sm btn-link text-body-secondary text-decoration-none"
                                            data-guidance-action="snooze">{{ $row['laterLabel'] }}</button>
                                    <button type="button" class="btn btn-sm btn-link text-body-secondary text-decoration-none"
                                            data-guidance-action="dismiss">{{ $row['dismissLabel'] }}</button>
                                @endif
                            </div>
                        @endif
                    </li>
                @endforeach
            </ul>
        </div>
    @endforeach
@endif
@endsection

@push('scripts')
<script type="module" @cspNonce>
    // Re-enables the Refresh button when its cooldown expires, so a user who sat
    // on the page does not have to reload to get it back. The server rendered the
    // disabled state and the remaining seconds; nothing here decides either.
    const form = document.querySelector('[data-refresh-in]');
    const waitFor = Number(form?.dataset.refreshIn ?? 0);

    if (form && waitFor > 0) {
        setTimeout(() => form.querySelector('button')?.removeAttribute('disabled'), waitFor * 1000);
    }

    // Keeps "Last checked X ago" honest without a reload. Elapsed time is measured
    // from a captured wall-clock timestamp rather than accumulated by the timer
    // itself, the same reasoning session-expiry.js documents: a backgrounded tab's
    // setTimeout can be throttled arbitrarily, so a counted duration drifts while a
    // Date.now() delta does not. The visibilitychange listener is the correctness
    // backstop for exactly that case — it forces an immediate repaint on refocus
    // instead of waiting for whatever tick the throttled timer eventually delivers.
    const checkedEl = document.querySelector('[data-checked-seconds-ago]');
    const checkedTextEl = checkedEl?.querySelector('[data-checked-ago-text]');

    if (checkedEl && checkedTextEl) {
        const initialSeconds = Number(checkedEl.dataset.checkedSecondsAgo);
        const loadedAt = Date.now();
        const elapsed = () => initialSeconds + (Date.now() - loadedAt) / 1000;

        const plural = (n, unit) => `${n} ${unit}${n === 1 ? '' : 's'} ago`;

        const formatAgo = (seconds) => {
            const rounded = Math.max(0, Math.round(seconds));
            if (rounded < 5) return 'just now';
            if (rounded < 60) return plural(rounded, 'second');
            const minutes = Math.round(rounded / 60);
            if (minutes < 60) return plural(minutes, 'minute');
            const hours = Math.round(minutes / 60);
            return plural(hours, 'hour');
        };

        let timer = null;

        const render = () => {
            checkedTextEl.textContent = formatAgo(elapsed());
        };

        const tick = () => {
            render();
            timer = setTimeout(tick, elapsed() < 60 ? 11000 : 60000);
        };

        tick();

        document.addEventListener('visibilitychange', () => {
            if (document.visibilityState !== 'visible') return;
            clearTimeout(timer);
            tick();
        });
    }
</script>
@endpush
