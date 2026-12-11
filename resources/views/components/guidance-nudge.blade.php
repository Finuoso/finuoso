@props(['nudge' => null])

{{--
    One rule's nudge, carried on the page it is about.

    Resolved by GuidanceEvaluator::carried(), which hands over a nudge only while
    the rule is Showing and not when the landing-page banner is already drawing
    it — so null is the common case, and null renders nothing.

    Drawn the way the guidance banner draws a nudge, data-guidance-nudge and all,
    so resources/js/guidance.js serves its answers here too: snoozing or
    dismissing it on this page answers it everywhere. The dismissible flag is
    read off the registry (and the chooser's copy off the evaluator, inside
    x-guidance-dismiss) rather than passed in, so a caller hands over the nudge
    and nothing else.
--}}
@if ($nudge)
    @php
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
                <x-guidance-dismiss :nudge="$nudge" />
            @endif
        </div>
    </div>
@endif
