{{-- What an open year's figures cover: the day they run through, and the lines
     the latest tracked month has nothing for. The Year-End Forecast and the
     Next-Year Planner both say it, from BudgetProjectionService's `open`, which
     is null for a year that is over or has nothing tracked. --}}
@if ($open !== null)
    <p class="text-muted small">
        Figures run through {{ $open['through']->format('F j, Y') }}.
        @if ($open['partial'] ?? false)
            {{ $open['month'] }} is still under way, so each line is projected to reach at least its usual month.
            @if ($open['missing'] !== [])
                No entry yet in {{ $open['month'] }} for {{ Arr::join($open['missing'], ', ', ' and ') }}.
            @endif
        @elseif ($open['missing'] !== [])
            No entry in {{ $open['month'] }} for {{ Arr::join($open['missing'], ', ', ' and ') }}, counted as $0.
            If one is a bill you have not entered yet, these figures leave it out.
        @endif
    </p>
@endif
