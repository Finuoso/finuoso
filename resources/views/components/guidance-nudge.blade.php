@props(['nudge' => null])

{{--
    One rule's nudge, carried on the page it is about.

    Resolved by GuidanceEvaluator::carried(), which hands over a nudge only while
    the rule is Showing and not when the landing-page banner is already drawing
    it — so null is the common case, and null renders nothing.

    Drawn the way the guidance banner draws a nudge, data-guidance-nudge and all,
    so resources/js/guidance.js serves its two answers here too: snoozing or
    dismissing it on this page answers it everywhere. The labels and the
    dismissible flag are read off the evaluator and the registry rather than
    passed in, so a caller hands over the nudge and nothing else.
--}}
@if ($nudge)
    @php
        $labels = app(\App\Services\GuidanceEvaluator::class)->suppressionLabels($nudge->key);
        $dismissible = app(\App\Guidance\GuidanceRegistry::class)->get($nudge->key)->dismissible();
    @endphp
    <div {{ $attributes->merge(['class' => 'alert alert-'.$nudge->severity->variant().' d-flex flex-column flex-sm-row align-items-sm-center gap-3']) }}
         role="status" data-guidance-nudge="{{ $nudge->key }}">
        <div class="flex-grow-1">
            <h2 class="h6 mb-1">{{ $nudge->title }}</h2>
            <p class="mb-0 small">{{ $nudge->body }}</p>
        </div>
        <div class="d-flex flex-wrap align-items-center gap-2 flex-shrink-0">
            <a class="btn btn-sm btn-{{ $nudge->severity->buttonVariant() }}"
               href="{{ $nudge->ctaUrl }}">{{ $nudge->ctaLabel }}</a>
            @if ($dismissible)
                <button type="button" class="btn btn-sm btn-link text-body-secondary text-decoration-none"
                        data-guidance-action="snooze">{{ $labels['laterLabel'] }}</button>
                <button type="button" class="btn btn-sm btn-link text-body-secondary text-decoration-none"
                        @if ($labels['dismissTitle']) title="{{ $labels['dismissTitle'] }}" @endif
                        data-guidance-action="dismiss">{{ $labels['dismissLabel'] }}</button>
            @endif
        </div>
    </div>
@endif
