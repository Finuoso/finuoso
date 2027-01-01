{{--
    The headline figures for one plan or for the baseline — stats only, no
    charts, for the reason the manage-scenarios screen gives: the point of this
    page is comparing plans at a glance, and a chart each is both slow and more
    page than that needs.

    @param $row  one entry from DebtPlanProjector::compare()
--}}
@if ($row['never_pays_off'])
    <p class="text-danger mb-0"><strong>Never paid off</strong> at this payment —
        @if ($row['monthly_increase_needed'])
            it needs at least <x-money :amount="$row['monthly_increase_needed']" />/mo more just to
            outpace the interest.
        @else
            the balances only grow.
        @endif
    </p>
@else
    <div class="row text-center g-2">
        <div class="col-6 col-lg-3">
            <div class="text-muted small"><x-debt-free-label :held="$row['held_balance']" :kept="$row['leaves_loans']" /></div>
            <div class="fw-bold">{{ $row['debt_free_date'] }}</div>
            @if ($row['held_balance'] > 0)
                <div class="small text-muted"><x-money :amount="$row['held_balance']" /> still owed</div>
            @endif
        </div>
        <div class="col-6 col-lg-3">
            <div class="text-muted small">Total cost</div>
            <div class="fw-bold"><x-money :amount="$row['total_cost']" /></div>
        </div>
        <div class="col-6 col-lg-3">
            <div class="text-muted small">Monthly</div>
            <div class="fw-bold"><x-money :amount="$row['monthly_total'] + $row['kept_monthly']" /></div>
            {{-- Where the figure came from. Without it a plan following the
                 course and a plan that happens to name the same amount read
                 identically, and the blank field's whole meaning is invisible. --}}
            @unless ($row['is_baseline'])
                <div class="text-muted small">
                    {{ $row['pool_inherited'] ? 'from your current course' : "this plan's own amount" }}
                </div>
            @endunless
        </div>
        <div class="col-6 col-lg-3">
            <div class="text-muted small">vs. current course</div>
            <div class="fw-bold">
                @if ($row['is_baseline'] || ($row['saved'] ?? null) === null)
                    <span class="text-muted">&mdash;</span>
                @elseif ($row['saved'] > 0)
                    <span class="text-success">&minus;<x-money :amount="$row['saved']" /></span>
                @elseif ($row['saved'] < 0)
                    <span class="text-danger">+<x-money :amount="abs($row['saved'])" /></span>
                @else
                    <span class="text-muted">no change</span>
                @endif
            </div>
        </div>
    </div>
@endif
