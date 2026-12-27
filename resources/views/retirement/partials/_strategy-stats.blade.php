{{--
    One strategy's headline figures, composed server-side at wherever the two
    sliders currently sit. Stats only, no chart — the same choice the insurance
    manage-scenarios cards make, and for the same reason: a wall of cards is
    read by glancing down one column of numbers, and a sparkline in each makes
    that slower rather than richer. The chart is on the Overview, where all of
    them are drawn together and can actually be compared.
--}}
@php($profile = $strategy->risk_profile)

{{-- Every figure below is read at *this strategy's* horizon, not the page's:
     retirementAge() resolves its own override against the situation, so a
     strategy retiring five years early sits five years further along the glide
     path and holds the safer mix that implies. Same resolution the Overview's
     curve and the applier both use, so the three cannot disagree.

     Zero when there is no situation yet — the Strategies tab renders before a
     plan exists — which reads as "at retirement" and is the least misleading
     thing to show when the app has not been told when that is. --}}
@php($years = $plan
    ? \App\Support\RetirementAssumptions::monthsToAge($plan, $strategy->retirementAge($plan)) / 12
    : 0.0)

{{-- The mix, when the strategy states one, is the more informative of the two
     and the one the σ is actually read off. A preset reads the glide path at
     the horizon above; a Custom strategy that gave only a rate has none to show,
     and falls back to the volatility that rate implies.

     This used to print "6.5%±3" — a half-width left over from the removed band,
     which by then described nothing on any chart. See the allocation rule in
     docs/retirement-rules.md. --}}
@php($keeps = $profile->keepsCurrentMix())
@php($projector = app(\App\Services\RetirementProjector::class))
{{-- "Keep my current mix" has no figures of its own: these are the current
     course's, read the way RetirementAxis::courses() reads them. --}}
@php($mix = $keeps ? $projector->blendedAllocation($accounts) : $strategy->mix ?? $profile->allocation($years))
@php($rate = ! $keeps ? $strategy->expectedReturn($years) : ($accounts->isEmpty() ? null : $projector->blendedReturn($accounts)))
@php($swing = match (true) {
    ! $keeps => $strategy->volatility($years),
    $mix !== null => \App\Support\MarketAssumptions::volatilityFor($mix),
    $rate !== null => \App\Enums\RiskProfile::volatilityForReturn($rate),
    default => null,
})

<dl class="row mb-0 small">
    <dt class="col-6 fw-normal text-body-secondary">Risk</dt>
    <dd class="col-6 text-end mb-1">
        {{ $profile->label() }}
        @if ($rate !== null)
            <span class="text-body-secondary">
                ({{ rtrim(rtrim(number_format($rate, 2, '.', ''), '0'), '.') }}%)
            </span>
        @endif
    </dd>

    <dt class="col-6 fw-normal text-body-secondary">Invested in</dt>
    <dd class="col-6 text-end mb-1">
        @if ($mix)
            <span title="Stocks / bonds / cash">{{ $mix->shorthand() }}</span>
            {{-- Said out loud, because without it "Conservative — 72/28/0" reads
                 as a bug rather than as what every glide path says about a
                 thirty-year-old. A preset's mix is a point on a path, and the
                 page has to admit which point. A Custom strategy states one
                 fixed mix and so gets no such line. --}}
            @if ($keeps)
                <span class="text-body-secondary d-block">as your accounts are now</span>
            @elseif (! $strategy->mix)
                <span class="text-body-secondary d-block">at your age today</span>
            @endif
        @else
            <span class="text-body-secondary">not stated</span>
        @endif
        @if ($swing !== null)
            <span class="text-body-secondary d-block"
                  title="How much a year of returns is expected to bounce either side of the rate. The Overview's simulation draws from this.">
                &plusmn;{{ rtrim(rtrim(number_format($swing, 1, '.', ''), '0'), '.') }}% swing
            </span>
        @endif
    </dd>

    <dt class="col-6 fw-normal text-body-secondary">Retires at</dt>
    <dd class="col-6 text-end mb-1">
        {{ $strategy->retirement_age ?? $plan?->target_retirement_age ?? '—' }}
        @unless ($strategy->retirement_age)<span class="text-body-secondary">(yours)</span>@endunless
    </dd>

    <dt class="col-6 fw-normal text-body-secondary">Contribution</dt>
    <dd class="col-6 text-end mb-1">
        @if ($strategy->suggestedContribution() !== null)
            <x-money :amount="$strategy->suggestedContribution()" />/mo
        @else
            <span class="text-body-secondary">whatever you set</span>
        @endif
    </dd>

    @if ($stats)
        <dt class="col-6 fw-normal text-body-secondary">At retirement</dt>
        <dd class="col-6 text-end mb-1 fw-bold" data-strategy-pot="{{ $strategy->id }}">
            <x-money :amount="$stats['at_retirement']" />
        </dd>

        <dt class="col-6 fw-normal text-body-secondary">Money runs out</dt>
        <dd class="col-6 text-end mb-0" data-strategy-depleted="{{ $strategy->id }}">
            @if (! $stats['funded'])
                <span class="text-body-secondary">Nothing saved yet</span>
            @elseif ($stats['depleted_index'] === null)
                {{-- Not "never": the horizon is where the plan stops asking, not
                     where the money stops. Saying never would overclaim past a
                     date the projection does not reach. --}}
                <span class="text-success">Not before {{ end($curve['years']) }}</span>
            @else
                <span class="text-danger">{{ $curve['years'][$stats['depleted_index']] }}</span>
            @endif
        </dd>
    @endif
</dl>
