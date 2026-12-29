@extends('layouts.app')

@section('title', 'Finuoso: Set up — a first budget')

@section('content')
{{-- A typical month for each kept category, written as twelve times that for
     the year. Every figure is one the reader typed; a blank is $0, as a blank
     year writes it. Without JavaScript nothing here depends on script. --}}
@include('budget.setup._frame')

<form method="POST" action="{{ route('budget.setup.step') }}">
    @csrf
    @include('wizards._next-step')
    @include('wizards._carry', ['fields' => $carry])

    {{-- From November it budgets next year too (StarterSetup::NEXT_YEAR_FROM_MONTH),
         and from December names next year first (PLAN_NEXT_YEAR_FROM_MONTH). --}}
    @if ($setup->startsOnNextYear())
        <h2 class="h5">A first budget for {{ $setup->planYear }}</h2>
    @elseif ($next = $setup->nextYear())
        <h2 class="h5">A first budget for the rest of {{ $setup->year }} and for {{ $next }}</h2>
    @else
        <h2 class="h5">A first budget for {{ $setup->year }}</h2>
    @endif
    <p class="text-body-secondary">What does a typical month look like? Enter what you expect each category to
        bring in or cost in a month; it is saved as twelve times that for {{ $setup->startsOnNextYear() ? $setup->planYear.', and the rest of '.$setup->year.' gets the same figures' : ($setup->nextYear() ? 'each year' : 'the year') }}. Leave any you are unsure of
        blank. These are a starting point: once last year's spending is in, Finuoso can suggest a figure for each line.</p>

    @if ($kept === [])
        <div class="alert alert-warning">No categories are ticked. Go back and keep at least one.</div>
    @endif

    @foreach (App\Enums\CashFlow::cases() as $flow)
        @php $inFlow = collect($kept)->filter(fn ($category) => $category['cash_flow'] === $flow); @endphp
        @continue($inFlow->isEmpty())
        <h3 class="h6 mt-3">{{ $flow->sectionHeading() }}</h3>
        @if ($flow === App\Enums\CashFlow::Income)
            <p class="small text-body-secondary mb-2">@include('budget.partials._income-hint', ['period' => 'month'])</p>
        @endif
        @foreach ($inFlow->groupBy('group_name', preserveKeys: true) as $group => $categories)
            <div class="card mb-3">
                <div class="card-header fw-semibold">{{ $group }}</div>
                <ul class="list-group list-group-flush">
                    {{-- The name wraps inside its share of the row and the amount keeps a
                         fixed width at its right, so the amounts form one straight column
                         on a phone. A wrapping row dropped the amount under long names only,
                         and the column zigzagged. --}}
                    @foreach ($categories as $index => $category)
                        <li class="list-group-item d-flex justify-content-between align-items-center gap-2">
                            <label for="amount{{ $index }}" class="mb-0 flex-grow-1" style="min-width: 0">{{ $category['name'] }}</label>
                            <div class="input-group input-group-sm flex-shrink-0" style="width: 10rem">
                                <span class="input-group-text">$</span>
                                <input type="text" inputmode="decimal" class="form-control" id="amount{{ $index }}"
                                       name="amounts[{{ $index }}]" value="{{ $state['amounts'][$index] }}">
                                <span class="input-group-text">/ mo</span>
                            </div>
                        </li>
                    @endforeach
                </ul>
            </div>
        @endforeach
    @endforeach

    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 my-4">
        @include('wizards._back')
        <button type="submit" class="btn btn-primary">{{ $step->nextLabel() }}</button>
    </div>
</form>
@endsection
