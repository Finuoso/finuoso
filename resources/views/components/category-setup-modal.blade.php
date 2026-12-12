{{--
    "Set up categories" — the onboarding modal for a user who has none, shared
    by the budget planner's and tracking worksheet's empty states. Both open it
    declaratively (data-bs-target="#categorySetupModal"); nothing pops it open
    on its own.

    Three ways in, in the order most people want them:

      0. step by step    — the first-run setup (budget.setup.start): the sample
                           set to untick from, accounts and a first budget, in
                           one sitting with a review before anything is made.
                           Marked Recommended, since it is the one most people
                           should take
      1. the sample set  — a plain POST to categories.sample, which redirects
                           back to whichever page opened this
      2. from scratch    — the planner's Edit Categories mode. On the planner
                           itself the page's own script intercepts #setupFromScratch
                           and switches modes in place; from tracking this is a
                           real navigation, and the #edit-categories hash is what
                           the planner reads on arrival

    Under the intro, a plain link to the getting-started help topic.

    A fourth, importing categories from a file, is not built yet and is not
    shown: a card announcing "Not available yet" is no way in (ROADMAP.md,
    "Categories from an imported file").
--}}
@php
    // Show what the sample set actually contains, grouped the way the planner
    // will lay it out, so picking it isn't a blind choice.
    $sampleGroups = collect(config('finuoso.sample_categories'))
        ->groupBy(fn (array $category) => $category['cash_flow']->value)
        ->map(fn ($inFlow) => $inFlow->pluck('group_name')->unique()->values());
    $sampleCount = count(config('finuoso.sample_categories'));
@endphp

<div class="modal fade" id="categorySetupModal" tabindex="-1" aria-labelledby="categorySetupTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="categorySetupTitle">Set up categories</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <p class="text-muted">Categories are the rows of your budget and worksheet — everything
                    else here is built on them. Pick a starting point:</p>
                {{-- A plain link that leaves for the help page, not the help-link component,
                     whose own modal would stack on this one (the confirm-handoff rule). --}}
                <p class="small">New here? <a href="{{ route('help.show', 'getting-started') }}">Getting started</a>
                    explains the order to set things up in.</p>

                <div class="list-group">
                    {{-- text-body on all three cards: list-group-item-action draws a link in
                         the muted action colour, while the sample set's button is text-body,
                         which left the recommended card the faintest of the three. --}}
                    <a href="{{ route('budget.setup.start') }}" class="list-group-item list-group-item-action p-3 text-body">
                        <span class="d-block fw-bold">
                            Set up step by step
                            <span class="badge text-bg-primary ms-1 align-middle">Recommended</span>
                        </span>
                        <span class="d-block small text-muted">Choose from a common set of {{ $sampleCount }}, add your accounts
                            and sketch a first budget, with a review before anything is created.</span>
                    </a>

                    <form method="POST" action="{{ route('categories.sample') }}" class="list-group-item list-group-item-action p-0">
                        @csrf
                        <button type="submit" class="btn btn-link text-start text-decoration-none w-100 h-100 p-3 text-body">
                            <span class="d-block fw-bold">Start with a sample set</span>
                            <span class="d-block small text-muted">{{ $sampleCount }} common categories you can
                                rename, delete or add to. Nothing is budgeted — the amounts are yours to fill in.</span>
                            @foreach ($sampleGroups as $cashFlowValue => $groups)
                                <span class="d-block small text-muted mt-1">
                                    <strong>{{ \App\Enums\CashFlow::from($cashFlowValue)->sectionHeading() }}:</strong>
                                    {{ $groups->join(' · ') }}
                                </span>
                            @endforeach
                        </button>
                    </form>

                    <a href="{{ route('budget.index') }}#edit-categories" id="setupFromScratch"
                       class="list-group-item list-group-item-action p-3 text-body">
                        <span class="d-block fw-bold">Build from scratch</span>
                        <span class="d-block small text-muted">Opens the planner in Edit Categories mode, where you
                            add a group and then the categories inside it.</span>
                    </a>

                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Not now</button>
            </div>
        </div>
    </div>
</div>
