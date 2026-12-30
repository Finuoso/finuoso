{{-- The partial-year rule (docs/budget-planner-rules.md): an ended year with
     months never entered is named, set aside and never scaled up, and the
     reader is asked for the missing months. Shared by the Next-Year Planner, the
     next-year wizard's intro and the budget review walk-through. Expects $year
     (the ended year) and $missing (its untracked month numbers). --}}
@php($missingNames = collect($missing)->map(fn (int $month) => \Carbon\Carbon::create(2000, $month, 1)->format('M'))->join(', ', ' and '))
<div class="alert alert-warning">
    {{ $year }} is over, but only {{ 12 - count($missing) }} of its 12 months are tracked: {{ $missingNames }}
    {{ count($missing) === 1 ? 'has' : 'have' }} nothing entered. A total of the tracked months would understate the
    year, so it is not used for suggestions. Add the missing months on the
    <a href="{{ route('tracking.index', ['year' => $year]) }}" class="alert-link">{{ $year }} worksheet</a>
    or with <a href="{{ route('backfill.index') }}" class="alert-link">Add Past Years</a>, and each line gets a
    suggestion from what you spent.
</div>
