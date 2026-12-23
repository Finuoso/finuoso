@props(['nudge', 'variant'])

{{--
    What a nudge offers to do: its action when it can be answered where it stands,
    and its link. One component for all four surfaces, so none of them can draw an
    action the others miss (the act-in-place rule in docs/guidance-framework.md).

    The action leads and the link steps back to plain text beside it, unless the
    nudge says its link adds nothing. An action that has something to say first
    opens the shared dialog (x-guidance-act-modal) and carries its copy; one that
    does not acts on the press. guidance.js handles both.
--}}
@if ($nudge->action)
    <button type="button" {{ $attributes->class('btn btn-sm text-nowrap btn-'.$variant) }}
            data-guidance-act="{{ $nudge->action->token }}"
            @if ($nudge->action->confirmText)
                data-bs-toggle="modal" data-bs-target="#guidanceActModal"
                data-confirm-title="{{ $nudge->action->confirmTitle }}"
                data-confirm-text="{{ $nudge->action->confirmText }}"
            @endif
            >{{ $nudge->action->label }}</button>
    @unless ($nudge->action->replacesCta)
        <a class="btn btn-sm btn-link text-decoration-none" href="{{ $nudge->ctaUrl }}">{{ $nudge->ctaLabel }}</a>
    @endunless
@else
    <a {{ $attributes->class('btn btn-sm text-nowrap btn-'.$variant) }} href="{{ $nudge->ctaUrl }}">{{ $nudge->ctaLabel }}</a>
@endif
