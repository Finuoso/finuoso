{{--
    The scenario's headline numbers, shown on all three screens.

    Need, peak and self-insured come from the line items alone. Coverage and gap
    describe the scenario's *active* plan — the one the user says they actually
    hold — so the card reads as reality rather than as a quote. Every other plan
    is drawn on the chart and tabulated on the planner.

    The fourth tile carries two different questions and shows whichever is the
    live one; see the coverage-cliff rule in docs/insurance-rules.md. They can
    never both apply, so it is a fall-back rather than a fight for the slot.
--}}
<div class="row text-center">
    <div class="col-md-3">
        <div class="fs-4" data-summary="current_need"><x-money :amount="$summary['current_need']" /></div>
        <div class="text-muted">Insurance needed today ({{ $summary['current_year'] }})</div>
        {{-- Today's value leads: it is what the payout has to be, and the only
             figure coverage can be compared with. The undiscounted total sits
             beside it so a reader adding up the years by hand sees where the
             difference went (the discounting rule in docs/insurance-rules.md). --}}
        @if (($summary['current_need_future'] ?? $summary['current_need']) != $summary['current_need'])
            <div class="small text-muted" data-summary="current_need_future">
                <x-money :amount="$summary['current_need_future']" /> in future dollars,
                at {{ rtrim(rtrim(number_format($summary['payout_return_pct'], 2), '0'), '.') }}% a year on the payout
            </div>
        @endif
    </div>
    <div class="col-md-3">
        <div class="fs-4" data-summary="current_coverage"><x-money :amount="$summary['current_coverage']" /></div>
        <div class="text-muted">Coverage in force
            @if ($summary['annual_premiums'] > 0)
                (<span data-summary="annual_premiums"><x-money :amount="$summary['annual_premiums']" /></span>/yr in premiums)
            @endif
        </div>
    </div>
    <div class="col-md-3">
        {{-- An empty scenario's gap is $0 only because nothing is entered yet,
             so it is not set up rather than covered. --}}
        @if ($summary['status'] === 'no_items')
            <div class="fs-2 text-muted" data-summary="current_gap">&mdash;</div>
            <div class="text-muted">Coverage gap today (add needs to compute it)</div>
        @else
            <div class="fs-2 fw-bold {{ $summary['current_gap'] > 0 ? 'text-danger' : 'text-success' }}" data-summary="current_gap">
                @if ($summary['current_gap'] > 0)
                    <x-money :amount="$summary['current_gap']" />
                @else
                    Covered
                @endif
            </div>
            <div class="text-muted">Coverage gap today</div>
        @endif
    </div>
    <div class="col-md-3">
        {{-- The projector's own verdict rather than a re-derivation of it:
             'coverage_runs_out' is exactly "meets the need today, does not
             later". Someone already short today keeps the self-insured tile —
             the red gap beside it has already said they are underinsured, and
             what they still need to know is when it stops. --}}
        @if ($summary['status'] === 'coverage_runs_out')
            <div class="fs-4 text-warning-emphasis" data-summary="first_gap_year">{{ $summary['first_gap_year'] }}</div>
            <div class="text-muted">Underinsured from (cover stops keeping up)</div>
        @else
            <div class="fs-4" data-summary="self_insured_year">{{ $summary['self_insured_year'] ?? '—' }}</div>
            <div class="text-muted">Self-insured from (need reaches $0)</div>
        @endif
    </div>
</div>
<div class="text-center text-muted mt-2">
    <span data-summary="peak">
        @if ($summary['peak_year'] !== null)
            Peak need <x-money :amount="$summary['peak_need']" /> in {{ $summary['peak_year'] }}
        @endif
    </span>
    {{-- The shortfall in a sentence, whenever the tile above is showing its
         year. This is also where the self-insured year goes once the tile has
         given its slot up, so nothing on the card is lost. It is its own line
         rather than an extra clause on the four-state sentence below, which
         answers a different question — whose policies were counted, out of
         which plan. --}}
    @if ($summary['first_gap_year'] !== null)
        <div class="small text-warning-emphasis" data-summary="shortfall">
            @if ($summary['current_gap'] > 0)
                Your cover falls short from {{ $summary['first_gap_year'] }}
            @else
                Covered today, but your cover falls short from {{ $summary['first_gap_year'] }}
            @endif
            @if ($summary['last_gap_year'] < $summary['end_year'])
                through {{ $summary['last_gap_year'] }}
            @endif
            {{-- The peak year is only worth naming when it is not the year just
                 named: level cover against a flat need is widest immediately,
                 and "short from 2031 ... short in 2031" reads as a stutter. --}}
            &mdash; by as much as <x-money :amount="$summary['peak_gap']" />
            @if ($summary['peak_gap_year'] !== $summary['first_gap_year'])
                in {{ $summary['peak_gap_year'] }}.
            @else
                right away.
            @endif
            @if ($summary['self_insured_year'] !== null)
                The need reaches $0 in {{ $summary['self_insured_year'] }}.
            @endif
        </div>
    @endif
    {{-- What the coverage and gap figures above describe: whose policies were
         counted, and out of which plan. Four distinct states, because each has a
         different fix — and one of them, the baseline, is not a problem at all. --}}
    <div class="small">
        @if ($summary['insured_name'] === null)
            <span class="text-warning">No insured assigned</span> — this scenario models one
            person's death, and only their policies count as coverage. Set one from
            <a href="{{ route('insurance.scenarios.index') }}">Manage Scenarios</a>.
        @elseif ($summary['active_plan_name'] === null)
            <strong>No coverage</strong> is this scenario's baseline, so the gap above is your
            whole need. Make a plan active on the
            <a href="{{ route('insurance.plans.index', $scenario) }}">Coverage Plans</a> tab
            once you hold one.
        @elseif (! $summary['active_plan_covers_insured'])
            Your active plan, <strong>{{ $summary['active_plan_name'] }}</strong>, holds no
            policies on <strong>{{ $summary['insured_name'] }}</strong> — so there is no coverage
            in force for this scenario.
        @else
            Coverage on <strong>{{ $summary['insured_name'] }}</strong> from your active plan,
            <strong>{{ $summary['active_plan_name'] }}</strong>.
        @endif
    </div>
</div>
