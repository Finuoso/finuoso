@php($budget = $data['budget'])
@php($cashIn = \App\Enums\CashFlow::Income->sectionHeading())
@php($cashOut = \App\Enums\CashFlow::Expense->sectionHeading())
@if ($budget && $budget['months'] === 0)
    {{-- Nothing tracked yet, so there is nothing to compare: no bars at all,
         rather than "$0 of $0 budgeted for 0 tracked months", or the calendar's
         "$0 of $33,216 through 12 months" a December newcomer used to see. --}}
    @include('dashboard.widgets._empty', [
        'message' => 'Nothing tracked for '.$budget['year'].' yet.',
        'action' => 'Open the worksheet',
        'href' => route('tracking.index', ['year' => $budget['year']]),
    ])
@elseif ($budget)
    <div class="card-body">
        {{-- Over the months that carry tracking, as the Forecast and Plan
             Accuracy reports measure; see BudgetTrackingWidget::data(). --}}
        <x-budget-progress class="mb-3" :label="$cashOut" :aria-label="$cashOut.' vs budget'"
                           :actual="$budget['expense_actual']" :expected="$budget['expense_expected']"
                           :months="$budget['months']" />

        <x-budget-progress class="mb-3" :label="$cashIn" verb="expected" :bar="false"
                           :actual="$budget['income_actual']" :expected="$budget['income_expected']"
                           :months="$budget['months']" />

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
        @else
            <p class="text-success mb-0">No categories over budget. Nice work!</p>
        @endif

        {{-- The months the calendar has passed with nothing in them. Left out of
             the figures above rather than counted as $0 spent, so the gap is
             named here instead, with the way to close it. --}}
        @if ($budget['untracked_months'] !== [])
            @php($gap = count($budget['untracked_months']))
            @php($gapText = $gap === 1
                ? "1 earlier month of {$budget['year']} is not tracked yet, so it is left out."
                : "{$gap} earlier months of {$budget['year']} are not tracked yet, so they are left out.")
            <p class="small text-body-secondary mt-2 mb-0">
                {{ $gapText }}
                <a class="text-nowrap" href="{{ route('tracking.index', ['year' => $budget['year'], 'month' => $budget['untracked_months'][0]]) }}">Fill {{ $gap === 1 ? 'it' : 'them' }} in</a>
            </p>
        @endif
    </div>
    <div class="card-footer text-end">
        {{-- Year-ful on purpose: this widget always reads the current year, and a bare
             link would follow whatever year the session last remembered. --}}
        <a href="{{ route('reports.budget', ['year' => $budget['year']]) }}">Full report &raquo;</a>
    </div>
@else
    @include('dashboard.widgets._empty', [
        'message' => 'No budget set up for '.App\Support\UserClock::today()->year.' yet.',
        'action' => 'Set up your budget',
        'href' => route('budget.index', ['year' => App\Support\UserClock::today()->year]),
    ])
@endif
