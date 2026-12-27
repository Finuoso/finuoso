@extends('layouts.app')

@section('title', 'Finuoso: Review Needs Analysis')

@section('content')
{{-- The last screen, and the only one that writes anything.

     Grouped by kind in the enum's declaration order — the order the grid itself
     uses — so what the reader confirms here is laid out the way they will see it
     afterwards. Rows that will not be written are shown too, greyed and with the
     reason, rather than silently dropped: a reader who left a prompt blank on
     purpose should see that Finuoso understood, and one who left it blank by
     accident gets a last chance to notice. --}}
<x-page-header
    title="Life Insurance Planner"
    lead="Estimate how much coverage your family needs to stay financially secure" />

@include('insurance.wizard._progress')

@php
    $writable = fn (array $row) => $row['checked'] && $row['name'] !== '' && $row['amount'] !== null;
    $count = collect($rows)->filter($writable)->count();
@endphp

<form method="POST" action="{{ route('insurance.wizard.save', $scenario->id) }}">
    @csrf
    @include('insurance.wizard._carry')

    <div class="card mb-4">
        <div class="card-header">
            <span class="fw-semibold">What will be added</span>
            <span class="d-block small text-body-secondary">
                {{ $count }} {{ Str::plural('line item', $count) }} into “{{ $scenario->name }}”.
            </span>
        </div>

        @if ($count === 0)
            <div class="card-body">
                <p class="text-muted mb-0">Nothing is ticked, or everything ticked was left without a
                    figure. Go back and fill in at least one row, or leave setup and add rows from the
                    grid yourself.</p>
            </div>
        @else
            @foreach (App\Enums\InsuranceLineItemKind::cases() as $itemKind)
                @php($mine = collect($rows)->filter(fn ($row) => $row['kind'] === $itemKind))
                @continue($mine->isEmpty())
                <div class="card-body border-top">
                    <h3 class="h6">{{ $itemKind->sectionHeading() }}</h3>
                    <ul class="list-group list-group-flush">
                        @foreach ($mine as $row)
                            @php($ok = $writable($row))
                            <li class="list-group-item px-0 {{ $ok ? '' : 'text-body-tertiary' }}">
                                <span class="d-flex flex-wrap justify-content-between gap-2">
                                    <span>{{ $row['name'] !== '' ? $row['name'] : 'Unnamed row' }}</span>
                                    <span>
                                        @if ($ok)
                                            <x-money :amount="$row['amount']" />
                                            @if ($row['monthly_payment'])
                                                <span class="small text-body-secondary">paid down by
                                                    <x-money :amount="$row['monthly_payment']" /> a month</span>
                                            @elseif ((float) $row['growth_pct'] !== 0.0 && $itemKind !== App\Enums\InsuranceLineItemKind::Liability)
                                                <span class="small text-body-secondary">+{{ rtrim(rtrim(number_format((float) $row['growth_pct'], 2), '0'), '.') }}%/yr</span>
                                            @endif
                                        @else
                                            <span class="small">Not added
                                                — {{ ! $row['checked'] ? 'not ticked' : ($row['name'] === '' ? 'no name' : 'no figure entered') }}</span>
                                        @endif
                                    </span>
                                </span>
                                @if ($ok && $row['source'])
                                    <span class="d-block small text-body-secondary">{{ $row['source'] }}</span>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                </div>
            @endforeach
        @endif

        <div class="card-footer d-flex flex-wrap justify-content-between align-items-center gap-2">
            {{-- Back goes to the last kind step rather than to this form's own
                 action, so it is a separate form: this one posts to save(). --}}
            <span class="d-flex align-items-center gap-2">
                @include('wizards._back', ['formaction' => route('insurance.wizard.step', $scenario->id)])
                <a class="btn btn-link text-body-secondary text-decoration-none"
                   href="{{ route('life-insurance.needs', $scenario->id) }}">Leave setup</a>
            </span>
            <button type="submit" class="btn btn-primary" @disabled($count === 0)>
                Add {{ $count === 0 ? 'these' : $count }} {{ Str::plural('line item', $count) }}
            </button>
        </div>
    </div>
</form>
@endsection
