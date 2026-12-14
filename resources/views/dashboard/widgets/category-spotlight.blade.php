@php($row = $data['missing'] ? null : $data['row'])
@if ($data['missing'])
    @include('dashboard.widgets._empty', [
        'message' => 'This category no longer exists.',
        'action' => 'Choose another category',
        'choose' => true,
    ])
@elseif ($row)
    <div class="card-body">
        {{-- Over the months that carry tracking, as Tracking to Budget measures;
             nothing tracked has nothing to compare. --}}
        @if ($data['tracked_months'] > 0)
            <x-budget-progress class="mb-3" :aria-label="$data['category']->name.' vs budget'"
                               :actual="$row->actual_ytd" :expected="$row->expected_ytd"
                               :months="$data['tracked_months']" />
        @else
            <p class="text-body-secondary mb-3">Nothing tracked for {{ $data['year'] }} yet.</p>
        @endif
        <p class="mb-0">
            <x-fit>
                <strong>Annual budget</strong>: <x-money :amount="$row->annual_budget" :precision="0" />
                <span class="text-muted">({{ $data['category']->group_name }})</span>
                <x-slot:compact><strong>Annual</strong>: <x-money :amount="$row->annual_budget" :precision="0" /></x-slot:compact>
            </x-fit>
        </p>
    </div>
    <div class="card-footer text-end">
        {{-- Year-ful on purpose — see budget-tracking.blade.php. --}}
        <a href="{{ route('reports.budget', ['year' => $data['year']]) }}">Full report &raquo;</a>
    </div>
@else
    @include('dashboard.widgets._empty', [
        'message' => 'No '.$data['year'].' budget for '.$data['category']->name.' yet.',
        'action' => 'Set up your budget',
        'href' => route('budget.index', ['year' => $data['year']]),
    ])
@endif
