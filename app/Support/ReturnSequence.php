<?php

namespace App\Support;

/**
 * One simulated market: a monthly series of return shocks a projection walk adds
 * to whatever rate it is otherwise earning.
 *
 * A shock is an **additive monthly delta**, not a rate of its own, and
 * RetirementProjector::simulate() applies it *after* the milestone timeline has
 * run for that month. That ordering is the whole reason a milestone survives
 * simulation: a ReturnChange sets the base rate at 60 and the shock rides on top
 * of it, so the rate a milestone asked for is the rate the money compounds at.
 *
 * **Two σs, not one — and only two.** The months before retirement and the
 * months after are drawn against different volatilities. A more conservative
 * post-retirement allocation earns less and bounces less, and both figures come
 * off the *same* source for each course — a stated mix through
 * MarketAssumptions, or RiskProfile::volatilityForReturn() as the fallback — so
 * they cannot disagree about which way risk went.
 *
 * The limitation to know: both are fixed **before** the walk starts, so a
 * ReturnChange at 75 lowers the rate and leaves the width of the fan around it
 * exactly where it was. A milestone changes the return and not the volatility.
 * Fixing that means σ becoming a series driven by the timeline and carried on
 * ProjectionState, the way the rate already is — a change to the engine's shape
 * rather than to this file. See the Monte Carlo rule in
 * docs/retirement-rules.md, which states it as a known limitation; this docblock
 * used to claim the opposite.
 *
 * **Monthly draws rather than annual.** Sequence-of-returns damage comes from
 * *when* a bad stretch lands relative to withdrawals rather than from bad years
 * clustering, so what matters is resolution, and 720 draws resolve the first
 * five years of retirement — where the damage is done — far better than 60. The
 * conversion is the ordinary one: monthly iid draws at σ/√12 compound to an
 * annual σ of σ.
 *
 * **The draws are centered so the *median* future grows at the stated rate**, not
 * so the average of them does. Those are different numbers, and reading the
 * stated return as the arithmetic mean of the draws was wrong here for one
 * reason: nothing else in this app reads it that way. ProjectionState::seed()
 * turns expected_return_pct into a monthly rate and both engine walks compound
 * it, so the solid line, the health score, the required pot and the sustainable
 * spend all take "7%" to mean *the rate the money actually grows at*. A
 * multiplicative walk drawn with arithmetic mean μ has a median that compounds
 * at roughly μ − σ²/2, so drawing at the stated rate made the fan sag beneath
 * the very line it was meant to straddle — 15% below it at forty years and σ of
 * 10, with the success rate carrying a matching penalty the user never entered.
 * Hence the drift below. See the Monte Carlo rule in docs/retirement-rules.md
 * for the measurements.
 *
 * Inflation is deliberately *not* stochastic. One source of randomness is one
 * thing to explain, and a second would roughly double the copy the page owes the
 * reader for a modest change in the answer.
 *
 * The generator is its own, seeded, and never touches mt_srand(): global RNG
 * state is not this object's to move, and a fan that changed every time it was
 * drawn would be a number nobody could trust. See the Monte Carlo rule in
 * docs/retirement-rules.md.
 */
final class ReturnSequence
{
    /**
     * Noise and drift are held apart rather than summed here, and that is
     * load-bearing: antithesis() negates everything it is given, and an
     * antithetic partner must carry the *opposite noise* around the *same*
     * drift. Folding the two together would have each pair straddle the
     * uncorrected rate and cancel the correction exactly.
     *
     * @param  list<float>  $shocks  one per month, index 0 drawn and never read
     * @param  list<float>  $drifts  one per month, matching $shocks
     */
    private function __construct(
        private readonly array $shocks,
        private readonly array $drifts,
    ) {}

    /**
     * Draw a fresh sequence: one shock per month, at the σ belonging to the side
     * of `$retireAt` that month falls on.
     *
     * A single series rather than one per phase. The earlier shape drew both a
     * full accumulation series and a full drawdown series and let the walk pick
     * between them, which is the same answer for exactly twice the normals — and
     * normals are the bulk of a run's cost. Splicing here needs only the
     * retirement month, which the course already knows.
     */
    public static function draw(
        RandomSource $random,
        int $months,
        int $retireAt,
        float $accumulationSigmaPct,
        float $drawdownSigmaPct,
    ): self {
        $accumulation = self::monthlySigma($accumulationSigmaPct);
        $drawdown = self::monthlySigma($drawdownSigmaPct);

        $shocks = [];
        $drifts = [];

        for ($m = 0; $m <= $months; $m++) {
            $sigma = $m <= $retireAt ? $accumulation : $drawdown;

            $shocks[] = $sigma <= 0.0 ? 0.0 : $random->normal() * $sigma;
            $drifts[] = self::drift($sigma);
        }

        return new self($shocks, $drifts);
    }

    /**
     * This sequence with every shock negated — its antithetic partner.
     *
     * Running a drawn path and its mirror as a pair is what lets a given trial
     * count buy steadier deciles: the pair's mean shock is exactly zero by
     * construction, so the sampling error that would otherwise shift the whole
     * fan up or down cancels rather than accumulating. It costs one array_map
     * and no draws at all.
     *
     * The drift is carried across unchanged — it is not noise and has nothing to
     * mirror. Negating it would leave each pair centered on the uncorrected rate,
     * which is the whole of what the drift exists to move.
     */
    public function antithesis(): self
    {
        return new self(
            array_map(static fn (float $shock): float => -$shock, $this->shocks),
            $this->drifts,
        );
    }

    /**
     * The shock for one month.
     *
     * Month zero is never asked for — the walk applies no rate before its first
     * step — and a month past the end answers zero rather than throwing, so a
     * horizon that outruns the draw degrades to the deterministic path instead
     * of failing.
     */
    public function at(int $month): float
    {
        return ($this->shocks[$month] ?? 0.0) + ($this->drifts[$month] ?? 0.0);
    }

    /**
     * A sequence of nothing but zeros.
     *
     * Not merely a test fixture. It is the degenerate case the Monte Carlo
     * oracle rests on — with σ of zero every simulated path *is* the
     * deterministic walk, so the percentiles collapse onto simulate()'s own
     * answer and any deviation proves a shock has been wired in somewhere it
     * should not be. The drift below is zero at σ of zero, so it leaves that
     * oracle exactly where it was.
     */
    public static function flat(int $months): self
    {
        return new self(array_fill(0, $months + 1, 0.0), array_fill(0, $months + 1, 0.0));
    }

    private static function monthlySigma(float $sigmaPct): float
    {
        return $sigmaPct <= 0.0 ? 0.0 : ($sigmaPct / 100) / sqrt(12);
    }

    /**
     * The monthly nudge that makes the *median* path grow at the stated rate.
     *
     * σ_m²/2 per month, which is σ²/2 a year since σ_m² = σ²/12 — the standard
     * first-order correction between an arithmetic mean and the compound rate it
     * delivers.
     *
     * First-order, and deliberately so. The exact median-preserving formulation
     * draws the *log* return, which would mean the shock replaced the rate
     * rather than riding on top of it — and riding on top is what keeps every
     * milestone meaning what it said. Measured, the additive form leaves the
     * median about 2% above the deterministic line at forty years, against the
     * 15% it was below beforehand; that residual is far inside the width of the
     * fan it sits in. Should a σ well past 20% ever be reachable — the clamped
     * table cannot produce one today — the answer is to draw log returns, not to
     * enlarge this term.
     */
    private static function drift(float $monthlySigma): float
    {
        return $monthlySigma <= 0.0 ? 0.0 : $monthlySigma * $monthlySigma / 2;
    }
}
