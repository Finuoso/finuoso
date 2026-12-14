@extends('layouts.app')

@section('title', 'Finuoso: Life Insurance Planner')

{{-- All three tabs carry this, or none do: the tab strip is left-aligned, so a width
     that varies per tab slides the strip, the title and the scenario switcher sideways
     on every tab change. Width is a property of the surface, not of a tab — see the
     insurance tabs rule. --}}
@section('main-class', 'container-fluid container-cards')

@section('content')
{{-- Summarizing is this tab's whole job, so it leads with the numbers. The other
     two tabs are for editing and carry no summary at all — you flip back here to
     see what an edit did. --}}
@include('insurance.partials._scenario-header')
@include('insurance.partials._scenario-summary')

<x-flash-errors />

@unless ($scenario)
    <div class="alert alert-info text-center">
        Create a scenario (e.g. &ldquo;Primary Earner Protection&rdquo;) on the
        <a href="{{ route('insurance.scenarios.index') }}">Manage Scenarios</a> page
        to run a needs analysis.
    </div>
@endunless

@if ($projection)
    {{-- What makes up the need. The year-by-year detail behind these subtotals is
         its own tab: it grows a column per horizon year, which is more page than
         this screen should spend on it. --}}
    {{-- The partial's own $summary does not escape its scope. --}}
    @php($currentYear = $projection['summary']['current_year'])
    @php($itemsByKind = $lineItems->groupBy(fn ($item) => $item->kind->value))
    <div class="card mb-4">
        <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
            <span>What makes up the need <span class="text-muted">({{ $currentYear }})</span></span>
            <a class="btn btn-sm btn-primary text-nowrap" href="{{ route('life-insurance.needs', $scenario) }}">
                Needs Analysis &rarr;
            </a>
        </div>
        <div class="card-body p-0">
            @if ($lineItems->isEmpty())
                <p class="text-muted text-center my-3">
                    Add line items &mdash; costs at death (final expenses), liabilities (mortgage payoff,
                    credit cards), ongoing costs (living expenses, college), assets, and the
                    survivor's income &mdash; to compute the need.
                </p>
            @else
                <table class="table table-hover mb-0">
                    <tbody>
                        @foreach (\App\Enums\InsuranceLineItemKind::cases() as $kind)
                            @php($count = $itemsByKind->get($kind->value)?->count() ?? 0)
                            <tr>
                                <td>
                                    {{ $kind->totalLabel() }}
                                    @if ($count > 0)
                                        <span class="text-muted">&middot; {{ $count }} {{ Str::plural('item', $count) }}</span>
                                    @endif
                                </td>
                                {{-- Assets and alternate income reduce the need, so they read as
                                     subtractions and the card scans as the formula it is. --}}
                                <td class="text-end {{ $kind->isSubtracted() ? 'text-success' : '' }}">
                                    @if ($kind->isSubtracted())&minus;@endif<x-money :amount="$projection['totals'][$kind->value][$currentYear]" />
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                    <tfoot class="table-group-divider">
                        <tr class="table-secondary fw-bold">
                            <td>Insurance needed today</td>
                            <td class="text-end"><x-money :amount="$projection['insurance_needed'][$currentYear]" /></td>
                        </tr>
                    </tfoot>
                </table>
            @endif
        </div>
    </div>

    {{-- Every plan measured against the need, in one place. The active one drives
         the Outlook card above; the rest are alternatives to compare, which is
         what the chart's extra series are. --}}
    <div class="card mb-4">
        <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
            {{-- "measured against", not "covering": the table lists every plan,
                 including the ones holding nothing for this insured, precisely so
                 the active one always has a row. --}}
            <span>Coverage
                <span class="text-muted">
                    @if ($projection['summary']['insured_name'])
                        (every plan measured against {{ $projection['summary']['insured_name'] }}, {{ $currentYear }})
                    @else
                        ({{ $currentYear }})
                    @endif
                </span>
            </span>
            <a class="btn btn-sm btn-primary text-nowrap" href="{{ route('insurance.plans.index', $scenario) }}">
                Coverage Plans &rarr;
            </a>
        </div>
        <div class="card-body p-0">
            {{-- The table always renders: "No coverage" is a real, selectable
                 baseline, so there is always at least one row to compare against.
                 What used to be the empty state is now a note under the table. --}}
            @php($needToday = $projection['insurance_needed'][$currentYear])
            @php($anyCovers = collect($projection['plans'])->contains('covers_insured', true))
            {{-- No line items: every gap is $0 only because nothing is entered,
                 so the gap columns stay blank rather than claiming cover. --}}
            @php($noNeeds = $projection['summary']['status'] === 'no_items')
            <div class="table-responsive">
                <table class="table table-hover mb-0">
                    <thead>
                        <tr>
                            <th>Plan</th>
                            <th class="text-end">Coverage</th>
                            <th class="text-end d-none d-sm-table-cell">Gap today</th>
                            <th class="text-end d-none d-sm-table-cell">Covers the need</th>
                            <th class="text-end">Annual premium</th>
                        </tr>
                    </thead>
                    <tbody>
                        {{-- The baseline, always first: what the gap looks like with
                             nothing in force. It is the absence of a plan rather than
                             a plan, so it is rendered from the projection's top-level
                             figures rather than carried in plans[]. --}}
                        <tr>
                            <td>
                                No coverage <span class="text-muted">&middot; baseline</span>
                                @if ($projection['summary']['active_plan_id'] === null)
                                    <span class="badge text-bg-primary ms-1">Active</span>
                                @endif
                            </td>
                            <td class="text-end"><x-money :amount="0" /></td>
                            <td class="text-end d-none d-sm-table-cell {{ $noNeeds ? 'text-muted' : ($needToday > 0 ? 'text-danger' : 'text-success') }}">
                                @if ($noNeeds)
                                    &mdash;
                                @elseif ($needToday > 0)
                                    <x-money :amount="$needToday" />
                                @else
                                    Covered
                                @endif
                            </td>
                            <td class="text-end d-none d-sm-table-cell">
                                @if ($noNeeds)
                                    <span class="text-muted">&mdash;</span>
                                @elseif ($needToday > 0)
                                    <span class="text-muted">not today</span>
                                @else
                                    through {{ $scenario->end_year }}
                                @endif
                            </td>
                            <td class="text-end">&mdash;</td>
                        </tr>
                        @foreach ($projection['plans'] as $plan)
                            <tr>
                                <td>
                                    {{-- The chart's color for this plan, so the two read
                                         together. A plan with nothing for this insured has
                                         no slot and so no swatch — it draws no line. --}}
                                    @if ($plan['slot'])
                                        <span class="viz-key" style="background: var(--viz-s{{ $plan['slot'] }})"></span>
                                    @endif
                                    {{ $plan['name'] }}
                                    @if ($plan['covers_insured'])
                                        <span class="text-muted">&middot; {{ $plan['policy_count'] }} {{ Str::plural('policy', $plan['policy_count']) }}</span>
                                    @elseif ($projection['summary']['insured_name'] === null)
                                        <span class="text-muted">&middot; no insured assigned</span>
                                    @else
                                        <span class="text-muted">&middot; no policies on {{ $projection['summary']['insured_name'] }}</span>
                                    @endif
                                    @if ($plan['active'])
                                        <span class="badge text-bg-primary ms-1">Active</span>
                                    @endif
                                </td>
                                <td class="text-end"><x-money :amount="$plan['current_coverage']" /></td>
                                <td class="text-end d-none d-sm-table-cell {{ $noNeeds ? 'text-muted' : ($plan['current_gap'] > 0 ? 'text-danger' : 'text-success') }}">
                                    @if ($noNeeds)
                                        &mdash;
                                    @elseif ($plan['current_gap'] > 0)
                                        <x-money :amount="$plan['current_gap']" />
                                    @else
                                        Covered
                                    @endif
                                </td>
                                <td class="text-end d-none d-sm-table-cell">
                                    @if ($noNeeds)
                                        <span class="text-muted">&mdash;</span>
                                    @elseif ($plan['covers_through'] === null)
                                        <span class="text-muted">not today</span>
                                    @elseif ($plan['covers_through'] >= $scenario->end_year)
                                        through {{ $scenario->end_year }}
                                    @else
                                        through {{ $plan['covers_through'] }}
                                    @endif
                                </td>
                                <td class="text-end">
                                    @if ($plan['annual_premiums'] > 0)
                                        <x-money :amount="$plan['annual_premiums']" />
                                    @else
                                        &mdash;
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            @unless ($anyCovers)
                <p class="text-muted text-center my-3 mb-2 px-3">
                    @if ($projection['summary']['insured_name'] === null)
                        Assign an insured to this scenario &mdash; coverage is whichever policies
                        are written on that person.
                    @else
                        No plan holds a policy on
                        <strong>{{ $projection['summary']['insured_name'] }}</strong> yet. Add one on the
                        <a href="{{ route('insurance.plans.index', $scenario) }}">Coverage Plans</a> tab
                        to see your gap per year.
                    @endif
                </p>
            @endunless
        </div>
    </div>
@endif

@endsection

@push('scripts')
<script type="module" @cspNonce>
@include('insurance.partials._chart-scripts')
</script>
@endpush
