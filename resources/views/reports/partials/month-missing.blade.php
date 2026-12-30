{{-- The lines a reviewed month has no entry for, which its totals count as $0.
     Most blanks in the month under way are bills not due yet, so it says so
     quietly. In a month that is over, a blank can turn a shortfall into money
     left over, so it is an alert. --}}
@if ($report['missing'] !== [])
    @if ($report['underWay'])
        <p class="text-muted small">
            {{ $month }} is still under way. No entry yet for {{ Arr::join($report['missing'], ', ', ' and ') }}, counted as $0.
        </p>
    @else
        <p class="alert alert-warning">
            No entry in {{ $month }} for {{ Arr::join($report['missing'], ', ', ' and ') }}, counted as $0.
            If one is a bill or income you have not entered yet, these figures leave it out.
        </p>
    @endif
@endif
