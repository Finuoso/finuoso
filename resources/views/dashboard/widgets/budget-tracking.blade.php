@php($budget = $data['budget'])
@php($cashIn = \App\Enums\CashFlow::Income->sectionHeading())
@php($cashOut = \App\Enums\CashFlow::Expense->sectionHeading())
@if ($budget)
    <div class="card-body">
        <x-budget-progress class="mb-3" :label="$cashOut" :aria-label="$cashOut.' vs budget'"
                           :actual="$budget['expense_actual']" :expected="$budget['expense_expected']"
                           :months="$budget['months_elapsed']" />

        <x-budget-progress class="mb-3" :label="$cashIn" verb="expected" :bar="false"
                           :actual="$budget['income_actual']" :expected="$budget['income_expected']"
                           :months="$budget['months_elapsed']" />

        @if ($budget['top_over_budget']->isNotEmpty())
            {{-- "of prorated budget" is said once, as the column's heading, rather
                 than on every row — repeated, it was the longest part of each
                 line and the part that wrapped. --}}
            <div class="d-flex justify-content-between align-items-baseline gap-2 mb-1">
                <h6 class="mb-0">Most over budget</h6>
                <span class="small text-body-secondary text-nowrap">of prorated</span>
            </div>
            @foreach ($budget['top_over_budget'] as $row)
                <div class="d-flex justify-content-between gap-2 small mb-1">
                    <span class="text-truncate" title="{{ $row->name }}">{{ $row->name }}</span>
                    <span class="text-danger text-nowrap">{{ round(100 * $row->actual_ytd / $row->expected_ytd) }}%</span>
                </div>
            @endforeach
        @elseif ($budget['expense_actual'] == 0 && $budget['income_actual'] == 0)
            {{-- Nothing over budget because nothing is tracked: praise here would be
                 for an empty year. --}}
            <p class="text-body-secondary mb-0">Nothing tracked for {{ $budget['year'] }} yet.
                <a class="text-nowrap" href="{{ route('tracking.index', ['year' => $budget['year']]) }}">Open the worksheet</a></p>
        @else
            <p class="text-success mb-0">No categories over budget. Nice work!</p>
        @endif
    </div>
    <div class="card-footer text-end">
        {{-- Year-ful on purpose: this widget always reads the current year, and a bare
             link would follow whatever year the session last remembered. --}}
        <a href="{{ route('reports.budget', ['year' => $budget['year']]) }}">Full report &raquo;</a>
    </div>
@else
    @include('dashboard.widgets._empty', [
        'message' => 'No budget set up for '.now()->year.' yet.',
        'action' => 'Set up your budget',
        'href' => route('budget.index', ['year' => now()->year]),
    ])
@endif
