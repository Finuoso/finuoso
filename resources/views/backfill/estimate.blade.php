@extends('layouts.app')

@section('title', 'Finuoso: Estimate '.$year)

@section('content')
<x-page-header :title="'Estimate '.$year"
               lead="Roughly is fine. An approximation you can refine beats a blank year." />

<p class="text-center mb-4">
    <a href="{{ route('backfill.index') }}" class="btn btn-sm btn-outline-secondary">&larr; All years</a>
</p>

<x-flash-errors all />

<form method="POST" action="{{ route('backfill.review', $year) }}">
    @csrf

    <div class="card mb-4">
        <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
            <span>What {{ $year }} looked like</span>
            @include('backfill.partials._year-coverage', ['coverage' => $coverage, 'year' => $year])
        </div>
        <div class="card-body">
            <p class="text-body-secondary small">
                Each row is either a figure for the whole year or a figure for a typical month —
                whichever you can actually answer. Rows left on <strong>Skip</strong> are not touched,
                so anything already stored for {{ $year }} stays as it is. Whatever you enter is spread
                evenly across the twelve months, because an estimate carries no monthly shape.
            </p>

            <div class="table-responsive">
                <table class="table table-sm align-middle">
                    <thead>
                        <tr>
                            {{-- Widths on the two controls, so the category name takes the
                                 slack. Left to itself the table spreads the amount field
                                 across half the screen for a figure six characters long. --}}
                            <th scope="col">Category</th>
                            <th scope="col" class="text-nowrap" style="width: 11rem">Figure is</th>
                            <th scope="col" class="text-end" style="width: 10rem">Amount</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($sections as $flowValue => $groups)
                            @php($flow = \App\Enums\CashFlow::from((int) $flowValue))
                            <tr class="table-secondary">
                                <th colspan="3" class="section-heading">{{ $flow->sectionHeading() }}</th>
                            </tr>
                            @foreach ($groups as $groupName => $categories)
                                <tr>
                                    <td colspan="3" class="fw-semibold text-muted small ps-3">{{ $groupName }}</td>
                                </tr>
                                @foreach ($categories as $category)
                                    @php($seed = $seeds[$category->id] ?? null)
                                    {{-- Three sources, narrowing: what a rejected save sent back,
                                         then what the review's Back button carried in, then the
                                         seed. The seed is only ever the starting point. --}}
                                    @php($old = old('rows.'.$category->id, $entered[$category->id] ?? null))
                                    {{-- data-estimate-seed is the yearly figure the box is prefilled
                                         with, so switching what the figure is converts it
                                         (resources/js/backfill-estimate.js). --}}
                                    <tr @if ($seed && $seed['from'] !== 'stored') data-estimate-seed="{{ $seed['amount'] }}" @endif>
                                        <td class="ps-4">
                                            {{ $category->name }}
                                            @if ($seed)
                                                {{-- The seed is why this is twenty-four figures to
                                                     adjust rather than twenty-four blank boxes. Say
                                                     where it came from, so a budget-derived guess is
                                                     never mistaken for something measured. --}}
                                                <span class="d-block text-muted small">
                                                    @switch($seed['from'])
                                                        @case('stored')
                                                            Already recorded <x-money :amount="$seed['amount']" /> for {{ $year }}
                                                            <span class="badge text-bg-secondary align-baseline">
                                                                {{ $seed['fully_entered'] ? 'Fully entered' : 'Partially entered' }}
                                                            </span>
                                                            @break
                                                        @case('tracked')
                                                            {{ $seed['year'] }} came to
                                                            <x-money :amount="$seed['amount']" />
                                                            @break
                                                        @default
                                                            Budgeted <x-money :amount="$seed['amount']" /> this year
                                                    @endswitch
                                                </span>
                                            @endif
                                        </td>
                                        <td>
                                            <select class="form-select form-select-sm"
                                                    name="rows[{{ $category->id }}][mode]" data-estimate-mode
                                                    aria-label="How to read the {{ $category->name }} figure">
                                                {{-- A row already fully entered for every month needs no
                                                     estimate — it defaults to Skip rather than re-guessing
                                                     over real data. --}}
                                                @php($mode = $old['mode'] ?? ((! $seed || $seed['fully_entered']) ? 'skip' : 'annual'))
                                                <option value="annual" @selected($mode === 'annual')>For the year</option>
                                                <option value="monthly" @selected($mode === 'monthly')>A typical month</option>
                                                <option value="skip" @selected($mode === 'skip')>Skip</option>
                                            </select>
                                        </td>
                                        <td class="text-end">
                                            <div class="input-group input-group-sm">
                                                <span class="input-group-text">$</span>
                                                {{-- A "stored" seed's amount is already printed in the
                                                     "Already recorded" text above, so it is not repeated
                                                     here as a default — this box is for a new estimate. --}}
                                                {{-- No min: a seed read off a year holding a credit
                                                     would otherwise be blocked by the browser before
                                                     the server was ever asked. --}}
                                                <input type="number" step="0.01" class="form-control text-end" data-estimate-amount
                                                       name="rows[{{ $category->id }}][amount]"
                                                       aria-label="{{ $category->name }} amount"
                                                       value="{{ $old['amount'] ?? (($seed && $seed['from'] !== 'stored') ? $seed['amount'] : '') }}">
                                            </div>
                                        </td>
                                    </tr>
                                @endforeach
                            @endforeach
                        @endforeach
                    </tbody>
                </table>
            </div>
        </div>
        <div class="card-footer d-flex justify-content-end">
            <button type="submit" class="btn btn-primary">Review</button>
        </div>
    </div>
</form>
@endsection
