@props(['nudge'])

{{--
    A nudge's one Dismiss button. It answers nothing itself: it opens the shared
    chooser (x-guidance-dismiss-modal, in the layout), whose two rows are "Not
    now" (a snooze) and "Got it" (an answer), each saying when to pick it and when the nudge comes
    back. The dismiss choice rule in docs/guidance-framework.md.

    The copy is the server's (GuidanceEvaluator::suppressionChoices()), carried on
    this button, because one chooser serves every nudge on the page and the dates
    differ per rule. guidance.js copies it into the chooser as it opens and sends
    the answer for whichever data-guidance-nudge wrapper holds this button.

    Whether it appears at all is the caller's business (a rule that is not
    dismissible draws none), so there is no `when` prop.
--}}

@php
    $choices = app(\App\Services\GuidanceEvaluator::class)->suppressionChoices($nudge->key);
@endphp

<button type="button"
        {{ $attributes->class('btn btn-sm btn-link text-body-secondary text-decoration-none') }}
        data-bs-toggle="modal" data-bs-target="#guidanceDismissModal"
        data-guidance-dismiss
        data-subject="{{ $nudge->title }}"
        data-later-title="{{ $choices['later']['title'] }}"
        data-later-text="{{ $choices['later']['text'] }}"
        data-dismiss-title="{{ $choices['dismiss']['title'] }}"
        data-dismiss-text="{{ $choices['dismiss']['text'] }}">Dismiss</button>
