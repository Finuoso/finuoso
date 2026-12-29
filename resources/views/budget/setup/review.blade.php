@extends('layouts.app')

@section('title', 'Finuoso: Set up — review')

@section('content')
{{-- Everything the setup will create, and the one write. The form's own action
     is the save; Back carries a formaction to the step action instead. --}}
@include('budget.setup._frame')

@php
    $count = count($kept);
    $made = collect($accounts)->whereNull('skipped');
@endphp

<form method="POST" action="{{ route('budget.setup.save') }}">
    @csrf
    @include('wizards._carry', ['fields' => $carry])

    <h2 class="h5">Review</h2>

    <div class="card mb-3">
        <ul class="list-group list-group-flush">
            <li class="list-group-item">
                <span class="fw-semibold">{{ $count }} {{ Str::plural('category', $count) }}</span>
                @if ($count > 0)
                    <span class="text-body-secondary">in {{ collect($kept)->pluck('group_name')->unique()->count() }} groups</span>
                @else
                    <span class="text-danger">Go back and keep at least one; there is nothing to create without them.</span>
                @endif
            </li>
            <li class="list-group-item">
                @if ($setup->startsOnNextYear())
                    <div class="fw-semibold">A {{ $setup->planYear }} budget for each, and the same for the rest of {{ $setup->year }}</div>
                @else
                    <div class="fw-semibold">A {{ collect($setup->years())->join(' and a ') }} budget for each</div>
                @endif
                <div class="small text-body-secondary">
                    {{ $summary['budgeted'] }} with a monthly figure, {{ $count - $summary['budgeted'] }} at $0 for now.
                    @foreach (App\Enums\CashFlow::cases() as $flow)
                        @continue($summary['flows'][$flow->value] == 0)
                        {{ $flow->sectionHeading() }} <x-money :amount="$summary['flows'][$flow->value]" /> a month.
                    @endforeach
                </div>
                @if ($summary['budgeted'] > 0)
                    <div class="mt-1">Budget Remaining
                        <span class="fw-semibold {{ $summary['tint'] }}"><x-money :amount="$summary['remaining']" /></span> a month
                    </div>
                @endif
            </li>
            @if (in_array(App\BudgetPlanning\StarterStep::Accounts, $setup->steps->payloads(), true))
                <li class="list-group-item">
                    @if ($accounts === [])
                        <span class="fw-semibold">No accounts</span>
                        <span class="text-body-secondary">— add them any time from the Accounts page.</span>
                    @else
                        <div class="fw-semibold">{{ $made->count() }} {{ Str::plural('account', $made->count()) }}</div>
                        <ul class="small mb-0">
                            @foreach ($accounts as $account)
                                <li @class(['text-body-secondary' => $account['skipped'] !== null])>
                                    {{ $account['name'] }} ({{ $account['type']->label() }})
                                    @if ($account['skipped'] !== null)
                                        — not created: {{ $account['skipped'] }}
                                    @elseif ($account['type']->isLiability())
                                        owing <x-money :amount="$account['balance'] ?? 0" />
                                    @else
                                        holding <x-money :amount="$account['balance'] ?? 0" />
                                    @endif
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </li>
            @endif
            @if (in_array(App\BudgetPlanning\StarterStep::Tools, $setup->steps->payloads(), true))
                <li class="list-group-item">
                    @if ($tools === [])
                        <span class="fw-semibold">No planning tools</span>
                        <span class="text-body-secondary">— turn them on any time from Settings → Tools.</span>
                    @else
                        <span class="fw-semibold">Turn on {{ collect($tools)->map->label()->join(', ', ' and ') }}</span>
                    @endif
                </li>
            @endif
        </ul>
    </div>

    <p class="small text-body-secondary">Everything here can be changed afterwards on the planner, the
        Accounts page and Settings → Tools.</p>

    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-4">
        @include('wizards._back', ['formaction' => route('budget.setup.step')])
        <button type="submit" class="btn btn-primary" @disabled($count === 0)>Create</button>
    </div>
</form>
@endsection
