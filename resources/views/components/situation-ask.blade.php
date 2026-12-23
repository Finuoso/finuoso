@props(['id', 'facts', 'title' => 'About you', 'button' => 'Tell us', 'small' => true])

{{--
    A question asked where its answer is used: one quiet line saying why, and a
    modal holding only the facts still missing. Renders nothing once they are all
    answered, or once the reader has said not to ask.

    Pass the facts the page reads, never "the whole profile", and say in the slot
    what the answer would change. The app works without it, so this is a line
    beside the work rather than an alert above it. Place it outside any form,
    since it carries two of its own. `small` is off where the text around it is
    small already, or the size compounds. See docs/situation-rules.md.
--}}
@php
    $situation = \App\Models\Situation::current();
    $plan = \App\Models\RetirementPlan::forUser()->first();
    $missing = array_values(array_filter(
        $facts,
        fn (\App\Situation\SituationFact $fact) => ! $fact->isAnswered($situation, $plan) && ! $fact->isDeclined($situation),
    ));
@endphp

@if ($missing !== [])
    <div {{ $attributes->class(['small' => $small, 'text-body-secondary mb-3']) }} data-situation-ask="{{ $id }}">
        {{ $slot }}
        <span class="text-nowrap">
            <button type="button" class="btn btn-link btn-sm p-0 align-baseline" data-bs-toggle="modal"
                    data-bs-target="#{{ $id }}">{{ $button }}</button>
            &middot;
            <form class="d-inline" method="post" action="{{ route('situation.decline') }}">
                @csrf
                @foreach ($missing as $fact)
                    <input type="hidden" name="facts[]" value="{{ $fact->value }}">
                @endforeach
                <button type="submit" class="btn btn-link btn-sm p-0 align-baseline text-body-secondary">Don&rsquo;t ask</button>
            </form>
        </span>
    </div>
    {{-- At the end of the page, so a line drawn in small or muted text does not
         hand that down to the modal. --}}
    @push('modals')
        @include('situation._modal', ['facts' => $missing, 'ask' => true])
    @endpush
@endif
