@extends('layouts.app')

@section('title', 'Finuoso: Health Insurance Planner')

{{-- All three tabs carry this, or none do — width is a property of the surface,
     not of a tab (the life-insurance tabs rule). --}}
@section('main-class', 'container-fluid container-cards')

@section('content')
@include('health-insurance.partials._header')

<x-flash-errors />

@if (! $comparison)
    <div class="alert alert-info text-center">
        Start a comparison (e.g. &ldquo;{{ App\Support\UserClock::today()->year + 1 }} Open Enrollment&rdquo;) on the
        <a href="{{ route('health-insurance.comparisons.index') }}">Manage Comparisons</a> page, then add the plans
        on offer and the care you expect.
    </div>
@else
    @php($columnLabels = ['low' => 'Low', 'medium' => 'Medium', 'high' => 'High', 'worst' => 'Worst case'])

    {{-- The inputs every figure below rests on live in a modal, not in the
         results — the spreadsheet this replaced mixed the two on one sheet. --}}
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
        <h2 class="h5 mb-0">Which plan costs least <x-help-link key="health-insurance" label="How it works" collapse="sm" class="small" /></h2>
        <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-toggle="modal"
                data-bs-target="#healthSettingsModal">Settings</button>
    </div>

    {{-- Asked, not assumed: an unanswered rate is not 0%, and until both are
         set every pre-tax dollar below is counted as saving no income tax. --}}
    @if ($comparison->taxRatesUnanswered())
        <div class="alert alert-warning d-flex flex-wrap align-items-center justify-content-between gap-2" data-health-tax-prompt>
            <span>What are your federal and state income tax rates? Until they are set, the figures below count
                no income-tax saving on pre-tax premiums, the HSA or the FSA.</span>
            <button type="button" class="btn btn-sm btn-warning" data-bs-toggle="modal"
                    data-bs-target="#healthSettingsModal">Set tax rates</button>
        </div>
    @endif

    @if ($comparison->plans->isEmpty())
        <div class="alert alert-info">
            No plans yet. Add each plan on offer on the
            <a href="{{ route('health-insurance.plans', $comparison) }}">Plans</a> tab, from its Summary of Benefits and Coverage.
        </div>
    @else
        @if ($comparison->members->isEmpty())
            <div class="alert alert-warning">
                Nobody is covered yet, so these figures are premiums alone. Add your household and the care you expect on the
                <a href="{{ route('health-insurance.care', $comparison) }}">Care estimate</a> tab.
            </div>
        @endif

        @if ($verdict)
            <div class="alert alert-{{ $verdict->tone }}">
                <strong>{{ $verdict->headline }}</strong>
                @if ($verdict->detail !== '')
                    <div>{{ $verdict->detail }}</div>
                @endif
            </div>
        @endif

        <div class="card mb-4">
            <div class="card-header">What each plan costs over {{ $comparison->plan_year }}, all told</div>
            <div class="card-body">
                @include('health-insurance.partials._results-table', ['result' => $result])
                <p class="small text-muted mt-2 mb-0">
                    Premiums after the tax they save, plus your share of care, less what your employer and the tax code put back.
                    <strong>Low</strong>, <strong>Medium</strong> and <strong>High</strong> are the three years you estimated on the
                    Care estimate tab; the <strong>worst case</strong> is the year you reach the plan's out-of-pocket maximum.
                </p>
            </div>
        </div>

        @include('health-insurance.partials._break-even')
        @include('health-insurance.partials._scenarios')
        @include('health-insurance.partials._outlay')
        @include('health-insurance.partials._simulation')

        <h2 class="h5 mb-3">How each total is reached</h2>
        {{-- One table, not a card per plan: the plans sit side by side so a line can be
             read across them. Each plan keeps its chart color slot (its position in the
             comparison, as health-charts.js slotFor) as a bar over its columns and a
             faint tint under them; the color is a second cue, never the only one. --}}
        @php($planKeys = array_keys($result->choices))
        @php($rowKeys = collect($result->estimates)->flatMap(fn ($byColumn) => collect($byColumn)->flatMap(fn ($e) => array_column($e->receiptRows(), 'label', 'key')))->all())
        @php($anyHsa = collect($result->choices)->contains(fn ($c) => $c->hasHsa()))
        @php($anyFsaCarry = collect($result->choices)->contains(fn ($c) => $c->carriesFsaOver()))
        <div class="card card-subordinate mb-3">
            <div class="card-body">
                {{-- Shown by health-compare.js only when the table cannot fit all four
                     levels side by side; it then shows the chosen level alone. --}}
                <div data-tier-picker hidden class="mb-2">
                    <label class="d-flex align-items-center gap-2 small mb-0">
                        <span class="text-muted">Show the estimate for</span>
                        <select class="form-select form-select-sm w-auto">
                            @foreach ($columnLabels as $column => $label)
                                <option value="{{ $column }}" @selected($column === 'medium')>{{ $label }}</option>
                            @endforeach
                        </select>
                    </label>
                </div>
                <div class="table-responsive">
                    <table class="table table-sm mb-0 health-compare" data-level-hover>
                        <thead>
                            <tr>
                                <th scope="col" rowspan="2" class="align-bottom"></th>
                                @foreach ($result->choices as $planId => $choice)
                                    @php($plan = $choice->plan)
                                    <th scope="colgroup" colspan="{{ count($columnLabels) }}"
                                        class="plan-head plan-s{{ ($loop->index % 8) + 1 }} plan-cell plan-group-start text-center fw-semibold">
                                        {{ $choice->name }}
                                        @if ($plan)
                                            <div class="small fw-normal text-muted">
                                                {{ $plan->plan_type->label() }} &middot; {{ $choice->enrollments[0]->tier->label() }} coverage
                                            </div>
                                        @else
                                            <div class="small fw-normal text-muted">{{ $choice->describe() }}</div>
                                        @endif
                                        @if ($result->estimates[$planId]['medium']->lines !== [])
                                            <x-explain-link key="health.care-cost" :params="['comparison' => $comparison->id, 'plan' => $planId, 'level' => 'medium']"
                                                            label="How is the care figure worked out?" class="p-0 small fw-normal" />
                                        @endif
                                    </th>
                                @endforeach
                            </tr>
                            <tr>
                                @foreach ($result->choices as $planId => $choice)
                                    @foreach ($columnLabels as $column => $label)
                                        <th scope="col" data-level="{{ $column }}" class="plan-s{{ ($loop->parent->index % 8) + 1 }} plan-cell small text-end @if ($loop->first) plan-group-start @endif">{{ $label }}</th>
                                    @endforeach
                                @endforeach
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($rowKeys as $key => $label)
                                <tr>
                                    <th scope="row" class="fw-normal">{{ $label }}</th>
                                    @foreach ($result->choices as $planId => $choice)
                                        @foreach (array_keys($columnLabels) as $column)
                                            @php($amount = collect($result->estimates[$planId][$column]->receiptRows())->firstWhere('key', $key)['amount'] ?? 0.0)
                                            <td data-level="{{ $column }}" class="plan-s{{ ($loop->parent->index % 8) + 1 }} plan-cell text-end text-nowrap @if ($loop->first) plan-group-start @endif">
                                                @if (abs($amount) < 0.005)
                                                    <span class="text-muted">&mdash;</span>
                                                @else
                                                    <x-money :amount="$amount" />
                                                @endif
                                            </td>
                                        @endforeach
                                    @endforeach
                                </tr>
                            @endforeach
                        </tbody>
                        <tfoot>
                            <tr class="fw-semibold">
                                <th scope="row">Net cost</th>
                                @foreach ($result->choices as $planId => $choice)
                                    @foreach (array_keys($columnLabels) as $column)
                                        <td data-level="{{ $column }}" class="plan-s{{ ($loop->parent->index % 8) + 1 }} plan-cell text-end text-nowrap @if ($loop->first) plan-group-start @endif"><x-money :amount="$result->estimates[$planId][$column]->net()" /></td>
                                    @endforeach
                                @endforeach
                            </tr>
                            @if ($anyHsa)
                                <tr class="small text-muted">
                                    <th scope="row" class="fw-normal">Left in the HSA, carried forward</th>
                                    @foreach ($result->choices as $planId => $choice)
                                        @foreach (array_keys($columnLabels) as $column)
                                            <td data-level="{{ $column }}" class="plan-s{{ ($loop->parent->index % 8) + 1 }} plan-cell text-end text-nowrap @if ($loop->first) plan-group-start @endif">
                                                @if ($choice->hasHsa())<x-money :amount="$result->estimates[$planId][$column]->hsaCarriedForward" />@else<span class="text-muted">&mdash;</span>@endif
                                            </td>
                                        @endforeach
                                    @endforeach
                                </tr>
                            @endif
                            @if ($anyFsaCarry)
                                <tr class="small text-muted">
                                    <th scope="row" class="fw-normal">FSA money carried into next year</th>
                                    @foreach ($result->choices as $planId => $choice)
                                        @foreach (array_keys($columnLabels) as $column)
                                            <td data-level="{{ $column }}" class="plan-s{{ ($loop->parent->index % 8) + 1 }} plan-cell text-end text-nowrap @if ($loop->first) plan-group-start @endif">
                                                @if ($choice->carriesFsaOver())<x-money :amount="$result->estimates[$planId][$column]->fsaCarried" />@else<span class="text-muted">&mdash;</span>@endif
                                            </td>
                                        @endforeach
                                    @endforeach
                                </tr>
                            @endif
                        </tfoot>
                    </table>
                </div>

                @foreach ($result->choices as $planId => $choice)
                    @php($estimates = $result->estimates[$planId])
                    @if (count($choice->enrollments) > 1)
                        <ul class="small text-muted mt-2 mb-0 ps-3">
                            <li class="list-unstyled ms-n3 fw-semibold">{{ $choice->name }}</li>
                            @foreach ($choice->enrollments as $i => $enrollment)
                                <li>
                                    {{ $enrollment->describe() }}:
                                    @foreach (['low', 'medium', 'high', 'worst'] as $column)
                                        <x-money :amount="$estimates[$column]->parts[$i]->net()" :precision="0" />@unless ($loop->last) / @endunless
                                    @endforeach
                                    (low / medium / high / worst case)
                                </li>
                            @endforeach
                        </ul>
                    @endif
                    @foreach ($choice->problems as $problem)
                        <div class="alert alert-warning small py-2 mt-2 mb-0"><strong>{{ $choice->name }}:</strong> {{ $problem }} Edit it on the <a href="{{ route('health-insurance.plans', $comparison) }}">Plans</a> tab.</div>
                    @endforeach
                    @foreach ($result->warnings[$planId] ?? [] as $warning)
                        <div class="alert alert-warning small py-2 mt-2 mb-0"><strong>{{ $choice->name }}:</strong> {{ $warning->message }}</div>
                    @endforeach
                @endforeach
                @if ($anyHsa || collect($result->choices)->contains(fn ($c) => $c->hasFsa() || $c->hasHra()))
                    <p class="small text-muted mt-2 mb-0">
                        @if ($anyHsa)
                            What is left in the HSA is still yours, so it is shown rather than subtracted. Its growth over the
                            years is not counted here.
                        @endif
                        <x-help-link key="health-insurance-accounts" label="How accounts are counted" class="small p-0" />
                    </p>
                @endif
            </div>
        </div>

        @if ($limitsSource)
            <p class="small text-muted">IRS limits for {{ $comparison->plan_year }}: {{ $limitsSource }}.</p>
        @endif
    @endif

    @include('health-insurance.partials._settings-modal')
@endif
@endsection
