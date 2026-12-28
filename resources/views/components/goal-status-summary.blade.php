{{-- The one sentence that rolls a set of goals up by status. Written once
     because the savings page and the Savings Planner widget carried copies of
     "N of M goals on track", which stopped meaning anything the moment "on
     track" became one of several states rather than the true half of a boolean —
     a page of three finished goals read "0 of 3 goals on track".

     Only the statuses that actually occur are named, so nothing ever trails two
     zeros, and the counts take the enum's own text colors so the line doubles
     as the legend for the badges below it. Str::lcfirst rather than a second set
     of lower-case labels on the enum: the casing is a presentation transform,
     not a second definition of the word. --}}
@props(['goals'])

@php($counts = $goals->countBy(fn ($goal) => $goal->status()->value))

<span {{ $attributes }}>
    {{ $goals->count() }} {{ Str::plural('goal', $goals->count()) }}
    @foreach (\App\Enums\SavingsGoalStatus::cases() as $status)
        @if (($counts[$status->value] ?? 0) > 0)
            &middot; <span class="{{ $status->textClass() }}">{{ $counts[$status->value] }} {{ Str::lcfirst($status->label()) }}</span>
        @endif
    @endforeach
</span>
