{{-- Many possible years, simulated (HealthYearSimulator): each person's year
     drawn between their own Low and High, what-ifs joining at their chance,
     every coverage choice costed on every draw. Run on request, not with the page — see
     the simulation rule in docs/health-insurance-rules.md. --}}
@if ($result !== null && $result->valid() !== [] && $comparison->members->isNotEmpty())
    @php
        $levels = collect($result->valid())->mapWithKeys(fn ($plan, $id) => [$id => collect(['low', 'medium', 'high'])
            ->mapWithKeys(fn ($level) => [$level => $result->estimate($id, $level)->net()])]);
        $withChance = $comparison->scenarios->filter(fn ($scenario) => (float) $scenario->chance_pct > 0)->count();
    @endphp
    <div class="card mb-4">
        <div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">
            <span>Over many possible years</span>
            <button type="button" class="btn btn-sm btn-primary" id="healthSimulationRun"
                    data-url="{{ route('health-insurance.simulation', $comparison) }}">Simulate {{ number_format((int) config('finuoso.health.simulation.trials')) }} years</button>
        </div>
        <div class="card-body">
            <p class="small text-muted" data-simulation-intro>
                Your Low, Medium and High are three guesses. This draws {{ number_format((int) config('finuoso.health.simulation.trials')) }} years between them: each person's year lands
                somewhere from a good one to a bad one &mdash; Low read as a good year (1 in 10 go better), High as a bad one (1 in
                10 go worse) &mdash; and all of that person's care moves together.
                @if ($withChance > 0)
                    {{ $withChance === 1 ? 'Your what-if with a chance joins' : 'Your '.$withChance.' what-ifs with a chance join' }} the years at that chance.
                @else
                    Give a what-if on the Care estimate tab a chance per year and it joins the years at that chance.
                @endif
            </p>
            <p class="small text-danger mb-0" data-simulation-error hidden></p>
            <div data-simulation-result hidden>
                <p class="fw-semibold mb-2" data-simulation-summary></p>
                <div id="healthSimulationChart" class="viz-chart" data-levels="{{ json_encode($levels) }}"></div>
                <p class="small text-muted mt-2 mb-0">
                    Each bar runs from a good year (1 in 10 go better) to a bad one (1 in 10 go worse); the box holds the middle half,
                    the line is the typical year and the dot the average. The faint ticks are your own Low, Medium and High &mdash; usually
                    wider apart than the bar, since everyone's good year, or everyone's bad one, rarely comes at once. The odds
                    are only as good as those three guesses &mdash; they are yours, read as a range, not a forecast. The same
                    comparison always gets the same answer.
                    <span data-simulation-events></span>
                </p>
            </div>
        </div>
    </div>
@endif
