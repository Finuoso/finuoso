{{-- The lines whose figures for this year rest partly on estimates
     (App\Support\EstimatedLines). The Year-End Forecast and Where to Focus both
     say it, so an estimate is never read as measured spending. --}}
@if ($estimated !== [])
    <p class="text-muted small">
        {{ Arr::join($estimated, ', ', ' and ') }} {{ count($estimated) === 1 ? 'includes' : 'include' }}
        estimated months, filled from the budget or copied from another month, so {{ count($estimated) === 1 ? 'its figure is' : 'their figures are' }}
        partly a guess. Replacing them with real figures on the
        <a href="{{ route('tracking.index', ['year' => $year]) }}">Tracking worksheet</a> firms these up.
    </p>
@endif
