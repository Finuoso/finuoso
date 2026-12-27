@extends('layouts.app')

@section('title', 'Finuoso: Retirement Strategies')

{{-- Width is a property of the surface: all three retirement tabs agree. --}}
@section('main-class', 'container-fluid container-cards')

@section('content')
@include('retirement.partials._header')

@include('enactment.partials._summary-card', ['items' => $followUps])

{{-- The current course as one line, linking back to the Overview, which owns
     both its figures and the situation that defines it. The same arrangement
     the debt Plans tab has with its own baseline: rendered as a sentence rather
     than synthesized into the card list, so the list stays a list of real rows. --}}
@if ($plan && isset($composed['current']))
    <p class="text-body-secondary">
        @if ($composed['current']['funded'])
            Your current course reaches
            <strong><x-money :amount="$composed['current']['at_retirement']" /></strong>
            by {{ $curve['retirement_year'] }}@if ($composed['current']['depleted_index'] !== null), and runs out in
            <strong>{{ $curve['years'][$composed['current']['depleted_index']] }}</strong>@endif.
            <a href="{{ route('retirement.index') }}">See the Overview</a> to change it.
        @else
            Nothing saved yet, so every strategy below starts from an empty pot.
            <a href="{{ route('retirement.accounts') }}" class="text-nowrap">Go to Accounts</a>
        @endif
    </p>
    <p class="text-body-secondary">
        Strategies let you model alternative approaches side by side — nothing changes on your
        real accounts until you choose to apply one.
    </p>
@endif

<div class="section-head mb-3">
    <h2 class="h5 mb-0">Strategies</h2>
    <button type="button" class="btn btn-sm btn-primary" data-bs-toggle="modal" data-bs-target="#strategyModal" data-mode="new">Add Strategy</button>
</div>

@if ($strategies->isEmpty())
    <div class="card">
        <div class="card-body text-center text-body-secondary">
            <p class="mb-1">No strategies yet.</p>
            <p class="mb-0">
                Strategies are entirely optional — a place to model alternative approaches to "how
                should I invest, and when should I stop" and see where they'd lead, with no
                commitment until you choose to apply one. A strategy is one answer to that
                question — a risk level, optionally a different retirement age, optionally a
                different contribution. Add two or three and the Overview draws them together.
            </p>
        </div>
    </div>
@else
    <div class="row g-3">
        @foreach ($strategies as $strategy)
            @php($stats = $composed['strategy-'.$strategy->id] ?? null)
            @php($preview = $previews[$strategy->id] ?? null)
            <div class="col-12 col-xl-6">
                <div class="card card-subordinate h-100">
                    <div class="card-header section-head">
                        <span>
                            {{ $strategy->name }}
                            @if ($strategy->isApplied() && $strategy->driftedSinceApplied())
                                <span class="badge text-bg-warning ms-1"
                                      title="Edited since it was applied on {{ App\Support\UserClock::local($strategy->applied_at)->format('M j, Y') }} — the accounts may no longer match.">Applied {{ App\Support\UserClock::local($strategy->applied_at)->format('M j, Y') }} · edited since</span>
                            @elseif ($strategy->isApplied())
                                <span class="badge text-bg-success ms-1">Applied {{ App\Support\UserClock::local($strategy->applied_at)->format('M j, Y') }}</span>
                            @endif
                        </span>
                        <span class="text-nowrap">
                            @if ($plan && $preview && ! $preview['empty'])
                                <button type="button" class="btn btn-sm btn-outline-success"
                                        data-bs-toggle="modal" data-bs-target="#applyModal{{ $strategy->id }}">Apply</button>
                            @endif
                            <button type="button" class="btn btn-sm btn-outline-primary"
                                    data-bs-toggle="modal" data-bs-target="#strategyModal"
                                    data-mode="edit"
                                    data-id="{{ $strategy->id }}"
                                    data-name="{{ $strategy->name }}"
                                    data-profile="{{ $strategy->risk_profile->value }}"
                                    data-expected="{{ $strategy->expected_return_pct }}"
                                    data-mix="{{ $strategy->mix?->shorthand() }}"
                                    data-post-mix="{{ $strategy->drawdownMix?->shorthand() }}"
                                    data-post="{{ $strategy->post_retirement_return_pct }}"
                                    data-age="{{ $strategy->retirement_age }}"
                                    data-contribution="{{ $strategy->monthly_contribution }}"
                                    data-note="{{ $strategy->note }}">Edit</button>
                            <form class="d-inline" method="post" action="{{ route('retirement.strategies.destroy', $strategy) }}"
                                  data-confirm="Remove this strategy?">
                                @csrf @method('DELETE')
                                <button type="submit" class="btn btn-sm btn-outline-danger">Remove</button>
                            </form>
                        </span>
                    </div>
                    <div class="card-body">
                        @include('retirement.partials._strategy-stats', ['strategy' => $strategy, 'stats' => $stats])

                        @if ($strategy->note)
                            <p class="text-body-secondary small mb-0 mt-3">{{ $strategy->note }}</p>
                        @endif

                        <hr class="my-3">

                        <div class="section-head mb-1">
                            <h3 class="h6 mb-0">What this strategy changes along the way</h3>
                            <button type="button" class="btn btn-sm btn-outline-primary"
                                    data-bs-toggle="modal" data-bs-target="#milestoneModal"
                                    data-mode="new"
                                    data-owner="{{ $strategy->id }}">Add milestone</button>
                        </div>

                        @include('retirement.partials._milestone-list', [
                            'milestones' => $milestones->where('strategy_id', $strategy->id),
                            'blurb' => 'Nothing yet. A milestone is a dated change — shift a share into
                                        something safer at 60, spend less from 75 — and it applies only
                                        to this strategy until you apply it.',
                        ])
                    </div>
                </div>
            </div>

            @if ($plan && $preview && ! $preview['empty'])
                @include('retirement.partials._apply-modal', ['strategy' => $strategy, 'preview' => $preview])
            @endif
        @endforeach
    </div>
@endif

@include('retirement.partials._strategy-modal')
@include('retirement.partials._milestone-modal')
@endsection

@push('scripts')
<script type="module" @cspNonce>
const modal = document.getElementById('strategyModal');
const profile = document.getElementById('strategyProfile');
const customFields = document.getElementById('strategyCustomFields');

// The custom investment fields exist only for the Custom profile — a preset
// supplies its own numbers, and the controller discards anything typed here
// anyway, so showing the boxes would offer an edit that silently does nothing.
//
// The return field is deliberately *not* marked required for Custom any more.
// Either answer will do — a mix or a rate — which is `required_without` on the
// server, and a browser-side `required` on one half of an either/or would block
// a save the server would have accepted.
const syncCustom = () => {
    customFields.hidden = profile.value !== 'custom';
};

profile.addEventListener('change', syncCustom);

// A shorthand is "70/25/5", the same string PortfolioAllocation prints and the
// accounts page reads back.
const fillMix = (group, shorthand) => {
    const shares = shorthand.split('/');
    document.querySelectorAll(`[data-allocation-group="${group}"][data-allocation-share]`)
        .forEach((input, i) => {
            input.value = shares.length === 3 ? shares[i] : '';
        });
};

modal.addEventListener('show.bs.modal', (e) => {
    const trigger = e.relatedTarget;
    const isEdit = trigger.dataset.mode === 'edit';
    document.getElementById('strategyModalTitle').textContent = isEdit ? 'Edit Strategy' : 'Add Strategy';
    document.getElementById('strategyMethod').value = isEdit ? 'PUT' : 'POST';
    document.getElementById('strategyForm').action = isEdit
        ? `/retirement-strategies/${trigger.dataset.id}`
        : '{{ route('retirement.strategies.store') }}';
    document.getElementById('strategyName').value = isEdit ? trigger.dataset.name : '';
    profile.value = isEdit ? trigger.dataset.profile : 'current';
    document.getElementById('strategyExpected').value = isEdit ? (trigger.dataset.expected || '') : '';
    document.getElementById('strategyPostReturn').value = isEdit ? (trigger.dataset.post || '') : '';
    // Two mixes on this form, so each is filled by its own group rather than by
    // position across all six inputs — the accounts modal has only one and can
    // get away with the flat query.
    fillMix('strategy', isEdit ? (trigger.dataset.mix || '') : '');
    fillMix('strategyPost', isEdit ? (trigger.dataset.postMix || '') : '');
    document.getElementById('strategyAge').value = isEdit ? (trigger.dataset.age || '') : '';
    document.getElementById('strategyContribution').value = isEdit ? (trigger.dataset.contribution || '') : '';
    document.getElementById('strategyNote').value = isEdit ? (trigger.dataset.note || '') : '';
    syncCustom();
    // The modal repopulates after return-check.js has wired up, so it says when
    // it is done rather than that module guessing.
    document.getElementById('strategyForm').dispatchEvent(new CustomEvent('allocation:refresh'));
});
</script>
@endpush
