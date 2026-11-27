{{--
    How much of one year is filled in — the figure that stops a half-backfilled
    year from quietly understating every chart it appears in.

    "N of M categories" rather than an entry count, for the reason
    YearNavigationService::trackedCountsByYear() documents from the other side:
    category-months run into the hundreds and read as a bug against a twelve-month
    year, while "6 of 24 categories" is the number that tells you what the report
    is about to claim.

    Reads $coverage (App\Support\TrackingCoverage) and nothing else, so both the
    hub and the review screen can include it.
--}}
@props(['coverage', 'year'])

@php($entered = $coverage['entered'] ?? 0)
@php($total = $coverage['total'] ?? 0)

<span class="text-muted small">
    @if ($total === 0)
        No categories yet
    @elseif ($entered === 0)
        Nothing recorded for {{ $year }}
    @else
        {{ $entered }} of {{ $total }} {{ \Illuminate\Support\Str::plural('category', $total) }}
        &middot; {{ $coverage['months'] }} {{ \Illuminate\Support\Str::plural('month', $coverage['months']) }}
        @if (($coverage['estimated'] ?? 0) > 0)
            &middot; <span class="badge text-bg-secondary align-baseline">Partly estimated</span>
        @endif
    @endif
</span>
