@php($nudges = $data['nudges'])
@if ($nudges->isNotEmpty())
    {{-- One nudge on screen at a time, paged with a Bootstrap carousel and its own
         indicators — stacking every open nudge (up to widget_limit) made this
         card's height a function of how many suggestions happened to be open,
         which is the one thing a dashboard grid of h-100 cards cannot afford.
         For the same reason app.scss stacks every slide in one grid cell, so
         the card holds the tallest suggestion's height while paging.
         The carousel's own dismiss/snooze reload the page rather than removing
         the item optimistically the way the old stacked list did: Bootstrap's
         carousel tracks its active slide by DOM reference, and pulling that node
         out from under it (this widget's own dismiss can target the very slide
         on screen) leaves no .active item for the next Prev/Next to find. --}}
    <div class="card-body">
        @php($carouselId = 'next-steps-carousel-'.$widget->id)
        <div id="{{ $carouselId }}" class="carousel slide next-steps-carousel"
             @if ($nudges->count() > 1) tabindex="0" role="group" aria-label="Suggestions" @endif>
            <div class="carousel-inner">
                @foreach ($nudges as $index => $nudge)
                    <div class="carousel-item{{ $index === 0 ? ' active' : '' }}"
                         data-guidance-nudge="{{ $nudge->key }}" data-guidance-reload>
                        <span class="fw-semibold small">{{ $nudge->title }}</span>
                        <p class="small text-body-secondary mb-2">{{ $nudge->body }}</p>
                        {{-- flex-wrap + text-nowrap: in a narrow widget Later/Dismiss
                             drop beneath the button rather than the button's own
                             label breaking across two lines. --}}
                        <div class="d-flex flex-wrap align-items-center gap-2">
                            <a class="btn btn-sm text-nowrap btn-outline-{{ $nudge->severity->buttonVariant() }}"
                               href="{{ $nudge->ctaUrl }}">{{ $nudge->ctaLabel }}</a>
                            {{-- The full "Later · Sep 29" / "Dismiss · Sep 1" labels the
                                 guidance banner shows (see suppressionLabels()) crowd this
                                 card's narrow row, so the widget keeps the bare word on
                                 screen and moves the date to a hover title instead. --}}
                            {{-- No "What is this?" link here, unlike the banner and
                                 the /guidance rows: a dashboard tile is a summary, and
                                 the help belongs to the page its button leads to. --}}
                            @if ($data['dismissible'][$nudge->key] ?? true)
                                <button type="button" class="btn btn-sm btn-link text-body-secondary text-decoration-none"
                                        title="{{ $data['laterTitle'][$nudge->key] }}"
                                        data-guidance-action="snooze">Later</button>
                                <button type="button" class="btn btn-sm btn-link text-body-secondary text-decoration-none"
                                        title="{{ $data['dismissTitle'][$nudge->key] }}"
                                        data-guidance-action="dismiss">Dismiss</button>
                            @endif
                        </div>
                    </div>
                @endforeach
            </div>

            @if ($nudges->count() > 1)
                {{-- Small chevrons flanking the dots rather than Bootstrap's stock
                     overlay arrows, which are sized for a full-bleed image
                     carousel and would swamp a card this narrow. Bootstrap wires
                     the click for free from data-bs-slide; ArrowLeft/ArrowRight
                     are handled explicitly in guidance.js once the carousel
                     itself has focus (the tabindex above), the same
                     hand-rolled-rather-than-implicit approach the range-input
                     rule uses. --}}
                <div class="next-steps-carousel-nav">
                    <button type="button" class="next-steps-carousel-control"
                            data-bs-target="#{{ $carouselId }}" data-bs-slide="prev">
                        <span aria-hidden="true">&lsaquo;</span>
                        <span class="visually-hidden">Previous suggestion</span>
                    </button>

                    {{-- position-static pulls the indicators out of Bootstrap's default
                         overlay-on-an-image placement and into normal flow under the
                         card text; the dot styling itself is in app.scss, since the
                         stock white bars are invisible on a card body. --}}
                    <div class="carousel-indicators position-static">
                        @foreach ($nudges as $index => $nudge)
                            <button type="button" data-bs-target="#{{ $carouselId }}"
                                    data-bs-slide-to="{{ $index }}"
                                    class="{{ $index === 0 ? 'active' : '' }}"
                                    @if ($index === 0) aria-current="true" @endif
                                    aria-label="Suggestion {{ $index + 1 }} of {{ $nudges->count() }}"></button>
                        @endforeach
                    </div>

                    <button type="button" class="next-steps-carousel-control"
                            data-bs-target="#{{ $carouselId }}" data-bs-slide="next">
                        <span aria-hidden="true">&rsaquo;</span>
                        <span class="visually-hidden">Next suggestion</span>
                    </button>
                </div>
            @endif
        </div>
    </div>
    <div class="card-footer text-end">
        <a href="{{ route('guidance.index') }}">See all suggestions &raquo;</a>
    </div>
@elseif (! $data['enabled'])
    @include('dashboard.widgets._empty', [
        'message' => 'Suggestions are turned off.',
        'action' => 'Turn them back on',
        'href' => route('settings.general'),
    ])
@else
    @include('dashboard.widgets._empty', [
        'message' => 'Nothing needs your attention right now.',
    ])
@endif
