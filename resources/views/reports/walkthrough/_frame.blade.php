{{-- The header and progress bar every walk-through screen opens with. Leaving
     goes to Month in Review for the same month: the report this flow starts
     from, and nothing has been written, so leaving costs nothing. --}}
<x-page-header title="Budget report" lead="A walk through {{ $walk->monthName() }} {{ $walk->year }}" />

@include('wizards._progress', [
    'leaveUrl' => route('reports.budget.month', ['year' => $walk->year, 'month' => $walk->month]),
    'leaveLabel' => 'Leave the walk-through',
    'progressLabel' => 'Review progress',
])
