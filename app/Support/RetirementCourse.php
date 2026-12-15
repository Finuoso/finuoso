<?php

namespace App\Support;

use App\Retirement\MilestoneTimeline;

/**
 * One course on the retirement chart, resolved: its assumptions, its own
 * milestone timeline, and the volatility a simulated path is drawn against.
 *
 * This exists because a course has to be built identically in two places that
 * want different things from it. RetirementAxis::series() turns each one into
 * affine coefficients for the browser; RetirementMonteCarlo runs one of them a
 * thousand times. Before this object the second would have had to reconstruct
 * the first's working — and the part that is easy to get subtly wrong is the
 * timeline, which is built **per course** because a strategy that moves the
 * retirement age moves every retirement-anchored milestone with it. Two copies
 * of that rule is one copy too many; see the timeline rule in
 * docs/retirement-rules.md.
 *
 * The `key` is what the browser names a course by ('current', or
 * 'strategy-{id}'), and is therefore what the simulation endpoint validates
 * against — so a course this list cannot produce is a 404 by construction
 * rather than by a second whitelist.
 */
final class RetirementCourse
{
    public function __construct(
        public readonly string $key,
        public readonly string $label,
        public readonly int $slot,
        public readonly RetirementAssumptions $assumptions,
        public readonly MilestoneTimeline $timeline,
        /** The nominal annual return this course expects, for display. */
        public readonly float $returnPct,
        /** Annual σ of returns while contributing, in percentage points. */
        public readonly float $volatility,
        /** Annual σ of returns after the pot merges. */
        public readonly float $drawdownVolatility,
        /**
         * The mix both σs were read off, when this course states one.
         *
         * Carried for *display* only — nothing here recomputes a rate or a σ
         * from it, because both have already been resolved above through the one
         * chain that is allowed to (RetirementStrategy's getters, or courses()
         * for the current course). It exists so the simulation readout can say
         * what the fan was drawn from, which is the whole of what the reader is
         * owed when a number is derived rather than typed. Null is the ordinary
         * state and reads as "no mix stated", never as "holds nothing".
         */
        public readonly ?PortfolioAllocation $mix = null,
        /** The same, for the pot after retirement. */
        public readonly ?PortfolioAllocation $drawdownMix = null,
    ) {}

    /**
     * A stable fingerprint of everything that would change this course's
     * simulated outcome.
     *
     * The cache key is built from this, which is what makes a cached fan
     * self-invalidating: edit an account, move a milestone, change the
     * retirement age, and the fingerprint moves with it, so a stale entry is
     * never found rather than being found and having to be purged. That is the
     * difference from GuidanceEvaluator's cache, which is keyed by user alone
     * and therefore has to lean on a TTL.
     *
     * Account balances and rates come in from the caller, since a course does
     * not hold them.
     *
     * The two mixes are deliberately **not** in here. They change no outcome —
     * everything they determine has already been resolved into `return`, `post`
     * and `sigma` above — so fingerprinting them would split the cache on a
     * distinction the answer cannot see. If a mix is ever allowed to affect a
     * walk directly, it belongs here that same day.
     *
     * @param  list<array<int, mixed>>  $accountTuples
     * @return array<string, mixed>
     */
    public function fingerprint(array $accountTuples): array
    {
        return [
            'key' => $this->key,
            'months' => $this->assumptions->monthsToRetirement,
            'horizon' => $this->assumptions->horizonMonths,
            'return' => $this->assumptions->returnPct,
            'post' => $this->assumptions->postRetirementReturnPct,
            'growth' => $this->assumptions->spendGrowthPct,
            'tax' => $this->assumptions->retirementTaxPct,
            'sigma' => [$this->volatility, $this->drawdownVolatility],
            'milestones' => $this->timeline->fingerprint(),
            'accounts' => $accountTuples,
        ];
    }
}
