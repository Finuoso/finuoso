@extends('layouts.app')

@section('title', 'Finuoso: Review '.$year)

@section('content')
<x-page-header :title="'Review '.$year"
               lead="Nothing is saved yet. This is the one screen showing every figure at once." />

@php($entered = count($annual))
@php($lowFlags = collect($flags)->where('level', 'low')->count())
@php($highFlags = collect($flags)->where('level', 'high')->count())

<div class="card mb-4">
    <div class="card-header">Coverage</div>
    <div class="card-body">
        <p class="mb-1">
            <strong>{{ $entered }} of {{ $categoryCount }}</strong>
            {{ \Illuminate\Support\Str::plural('category', $categoryCount) }} will have a figure for {{ $year }}.
        </p>
        @if ($entered < $categoryCount)
            {{-- The larger silent distortion, and the reason this card exists: a
                 partly filled year still appears in every multi-year chart, and
                 nothing downstream says the total is short. --}}
            @php($income = \App\Enums\CashFlow::Income)
            @php($expense = \App\Enums\CashFlow::Expense)
            <p class="text-body-secondary small mb-0">
                The {{ $categoryCount - $entered }} left on Skip will have nothing recorded, so
                {{ $year }}'s totals and its share of the Totals by Year chart will be lower than the
                year really was.
                @if ($skippedFlows->contains($income) && $skippedFlows->contains($expense))
                    With both {{ $income->label() }} and {{ $expense->label() }} categories missing, its
                    savings rate could come out too high or too low.
                @elseif ($skippedFlows->contains($expense))
                    With {{ $expense->label() }} categories missing, its savings rate will come out too high.
                @elseif ($skippedFlows->contains($income))
                    With {{ $income->label() }} categories missing, its savings rate will come out too low,
                    or blank if no {{ $income->label() }} is recorded at all.
                @endif
                That is fine if those categories genuinely did not apply — worth another pass if they did.
            </p>
        @else
            <p class="text-body-secondary small mb-0">Every category has a figure.</p>
        @endif
    </div>
</div>

@if ($flags !== [])
    <div class="alert alert-warning">
        <p class="mb-1"><strong>
            {{ count($flags) }} {{ \Illuminate\Support\Str::plural('figure', count($flags)) }}
            {{ count($flags) === 1 ? 'sits' : 'sit' }} well away from your other years.
        </strong></p>
        <p class="mb-0 small">Flagged below, with what each was compared against. Nothing is blocked
            and nothing has been changed — a year genuinely can differ, and you are the only one who
            knows. If the comparison is a single year, it is weak evidence.</p>
    </div>
@endif

<form method="POST" action="{{ route('backfill.commit', $year) }}">
    @csrf
    {{-- A straight round trip of what was entered. The commit re-derives the
         months from these, so the figures shown below and the figures written
         cannot disagree. --}}
    @foreach ($rows as $categoryId => $row)
        <input type="hidden" name="rows[{{ $categoryId }}][mode]" value="{{ $row['mode'] }}">
        <input type="hidden" name="rows[{{ $categoryId }}][amount]" value="{{ $row['amount'] }}">
    @endforeach

    <div class="card mb-4">
        <div class="card-header">What will be saved</div>
        <div class="card-body">
            @if ($entered === 0)
                <p class="text-muted text-center my-3 mb-0">
                    Every row is on Skip, so there is nothing to save.
                </p>
            @else
                @if ($hasConflicts)
                    {{-- The default is protective: committing fills only blank
                         months, so re-running the wizard over real data cannot
                         silently replace it. This is the one place that changes. --}}
                    <div class="alert alert-warning">
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" name="overwrite_existing" value="1"
                                   id="overwriteExisting" @checked(old('overwrite_existing'))>
                            <label class="form-check-label" for="overwriteExisting">
                                <strong>{{ $conflictCount }} {{ \Illuminate\Support\Str::plural('category', $conflictCount) }}</strong>
                                already {{ $conflictCount === 1 ? 'has' : 'have' }} a figure stored for {{ $year }}.
                                Leave this unchecked to keep what's already there and fill in only the blank
                                months; check it to replace those figures with the estimate below.
                            </label>
                        </div>
                    </div>
                @endif

                <div class="table-responsive">
                    <table class="table table-sm align-middle">
                        <thead>
                            <tr>
                                <th scope="col">Category</th>
                                <th scope="col" class="text-end">For {{ $year }}</th>
                                <th scope="col" class="text-end d-none d-sm-table-cell">Per month</th>
                                <th scope="col">Notes</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($sections as $flowValue => $groups)
                                @php($flow = \App\Enums\CashFlow::from((int) $flowValue))
                                <tr class="table-secondary">
                                    <th colspan="4" class="section-heading">{{ $flow->sectionHeading() }}</th>
                                </tr>
                                @foreach ($groups as $groupName => $categories)
                                    @foreach ($categories as $category)
                                        @php($flag = $flags[$category->id] ?? null)
                                        @php($existing = $stored[$category->id] ?? null)
                                        <tr @class(['table-warning' => $flag])>
                                            <td class="ps-3">{{ $category->name }}</td>
                                            <td class="text-end"><x-money :amount="$annual[$category->id]" /></td>
                                            <td class="text-end d-none d-sm-table-cell text-muted">
                                                <x-money :amount="$months[$category->id][1]" />
                                            </td>
                                            <td class="small">
                                                @if ($flag)
                                                    {{-- The reference sits mid-sentence rather than at
                                                         the end: <x-money> renders with a trailing
                                                         newline, so a full stop straight after it
                                                         lands a space adrift. --}}
                                                    <span class="d-block">
                                                        {{ $flag['level'] === 'low' ? 'Lower' : 'Higher' }} than usual —
                                                        @if ($flag['from'] === 'tracked')
                                                            your other years run about
                                                        @else
                                                            you budgeted about
                                                        @endif
                                                        <x-money :amount="$flag['reference']" /> a year.
                                                    </span>
                                                @endif
                                                @if ($existing !== null)
                                                    <span class="d-block text-muted">
                                                        Replaces <x-money :amount="$existing" /> already recorded.
                                                    </span>
                                                @endif
                                            </td>
                                        </tr>
                                    @endforeach
                                @endforeach
                            @endforeach
                        </tbody>
                    </table>
                </div>

                <p class="text-body-secondary small mb-0">
                    Each figure is spread evenly across the twelve months of {{ $year }}, so the
                    month-by-month chart for that year will read flat — which is an honest picture of
                    an estimate. Typing over any cell on the worksheet replaces it with a real figure.
                </p>
            @endif
        </div>
        <div class="card-footer d-flex flex-wrap justify-content-between gap-2">
            {{-- formaction, the tracking import preview's shape: one form, two
                 destinations, so Back carries the same hidden fields Save does
                 and the figures survive the round trip. --}}
            <button type="submit" class="btn btn-secondary"
                    formaction="{{ route('backfill.edit', $year) }}">Back</button>
            <button type="submit" class="btn btn-primary" @disabled($entered === 0)>Save {{ $year }}</button>
        </div>
    </div>
</form>
@endsection
