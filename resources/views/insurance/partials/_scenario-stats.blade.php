{{--
    The four headline figures, for the manage screen's one-row-per-scenario list.

    _outlook-stats' little sibling: same numbers, but no peak line, no
    data-summary hooks (nothing repaints here) and no explainer — that one talks
    about "this scenario" in the singular and links to the tabs, neither of which
    makes sense in a list.

    The fourth tile takes the same fall-back as its big sibling, and has to:
    leaving it behind would make this the one screen still reporting a scenario
    with a cliff ahead as simply covered. It carries the year alone, without the
    sentence — the working belongs on the scenario's own Overview. The what-it-means detail lives one click away, on the
    scenario's own Overview tab.
--}}
<div class="row text-center g-2">
    <div class="col-6 col-md-3">
        <div class="fs-5"><x-money :amount="$summary['current_need']" /></div>
        <div class="text-muted small">Needed today ({{ $summary['current_year'] }})</div>
    </div>
    <div class="col-6 col-md-3">
        <div class="fs-5"><x-money :amount="$summary['current_coverage']" /></div>
        <div class="text-muted small">Coverage in force</div>
    </div>
    <div class="col-6 col-md-3">
        {{-- No line items is not set up, not covered: the $0 gap is nothing entered. --}}
        @if ($summary['status'] === 'no_items')
            <div class="fs-5 text-muted">&mdash;</div>
            <div class="text-muted small">Coverage gap today (no needs yet)</div>
        @else
            <div class="fs-5 fw-bold {{ $summary['current_gap'] > 0 ? 'text-danger' : 'text-success' }}">
                @if ($summary['current_gap'] > 0)
                    <x-money :amount="$summary['current_gap']" />
                @else
                    Covered
                @endif
            </div>
            <div class="text-muted small">Coverage gap today</div>
        @endif
    </div>
    <div class="col-6 col-md-3">
        @if ($summary['status'] === 'coverage_runs_out')
            <div class="fs-5 text-warning-emphasis">{{ $summary['first_gap_year'] }}</div>
            <div class="text-muted small">Underinsured from</div>
        @else
            <div class="fs-5">{{ $summary['self_insured_year'] ?? '—' }}</div>
            <div class="text-muted small">Self-insured from</div>
        @endif
    </div>
</div>
