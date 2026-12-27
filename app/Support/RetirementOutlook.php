<?php

namespace App\Support;

/**
 * Whether the money lasts, and by how much it misses if it does not.
 *
 * This is the honest replacement for a health score measured against a target
 * amount someone typed. A target the user invents is a fact about a text box;
 * what a retirement plan actually has to clear is **the pot the drawdown needs
 * at the retirement date** for the money to reach life expectancy — and that is
 * a pure function of what they plan to spend, how long it has to last, what the
 * pot earns and which milestones land along the way. All four are already
 * stored, so nothing here has to be asked for.
 *
 * Every figure below falls out of the affine basis in one pass, because the
 * whole trajectory is affine in the monthly contribution C and the annual spend
 * W at once (see the affine-basis rule in docs/retirement-rules.md). With T the
 * last horizon index:
 *
 *   ending balance    E  = a[T] + C·b[T] − W·d[T]
 *   projected pot     P  = a_at_retirement + C·b_at_retirement
 *   required pot      P* = P − E/k[T]
 *   required monthly  C* = C − E/b[T]
 *   sustainable spend W* = W + E/d[T]
 *
 * The three inverses are the same statement pulled through three different
 * levers, which is why they can never disagree: each says what it would take
 * for E to land on zero. Two of them can be unavailable, and both absences are
 * real rather than defensive — b[T] is zero once the retirement date has passed
 * (there are no contributing months left to spread a shortfall over, the case
 * retirement-age-reached owns), and d[T] is zero when nothing is ever withdrawn,
 * where no spend is unsustainable.
 *
 * **The depletion index outranks the ratio when they disagree.** E is read
 * straight from the coefficients and so carries no clamp at zero — max(0, …) is
 * not affine and never entered the basis. A path that dips under and is revived
 * by a pension starting later therefore reads E ≥ 0 while the drawn balances
 * hit zero on the way. The balances are what the reader sees, so depletion
 * decides the *status* and the ratio only sizes it; a pot that runs dry can
 * never report on_track, which is the entire point of this class.
 *
 * A null spend is not a zero spend — the same distinction
 * retirement_spend_monthly's nullability exists for. Nobody has said what
 * retirement costs, so there is no question to answer and the status is
 * `unknown` rather than a flattering number computed from an assumption.
 */
final class RetirementOutlook
{
    /** Above this the score is not worth another digit of precision. */
    private const SCORE_CAP = 200;

    private function __construct(
        /** The pot at the exact retirement month, at the stated contribution. */
        public readonly float $projectedPot,
        /** The pot that same month would need to hold for the money to last. */
        public readonly ?float $requiredPot,
        /** Total monthly contribution that would make it last, or null past the date. */
        public readonly ?float $requiredContribution,
        /** Monthly spend the pot can actually carry, or null when nothing is drawn. */
        public readonly ?float $sustainableSpendMonthly,
        /** The first year index the drawn balance hits zero, or null. */
        public readonly ?int $depletedIndex,
        /** What the user says retirement costs, annually. Null when never stated. */
        public readonly ?float $annualSpend,
        /** What is contributed monthly today, across every account. */
        public readonly float $contribution,
        /** A figure the user typed instead, or null to be measured by the need. */
        public readonly ?float $targetOverride = null,
        /**
         * What the pot lands on at the end of the horizon, unclamped — the E of
         * the docblock above. Negative means it ran out and by how much.
         */
        public readonly float $endingBalance = 0.0,
        /** k[T]: what a dollar held at retirement is worth at the horizon. */
        public readonly float $growthFactor = 0.0,
        /** d[T]: what a dollar of annual spend costs the pot by the horizon. */
        public readonly float $spendFactor = 0.0,
        /**
         * a_at_retirement: what today's balances alone grow to by the
         * retirement date, with no further contribution ever added. Kept for
         * the same reason as endingBalance/growthFactor/spendFactor — so
         * App\Explain\Explainers\ProjectedPotExplainer can state the two terms
         * `projectedPot` is made of instead of re-deriving them.
         */
        public readonly float $savedGrowth = 0.0,
        /**
         * contribution · b_at_retirement: what the stated monthly contribution
         * alone grows to by the retirement date. Always `projectedPot -
         * savedGrowth`, by construction.
         */
        public readonly float $contributionGrowth = 0.0,
        /**
         * Whether the pot ever holds anything. False is a plan nobody has saved
         * toward yet, whose shortfall is not news and whose run-out year is the
         * retirement date restated: the page says "Nothing saved yet" instead.
         */
        public readonly bool $funded = true,
    ) {}

    /**
     * @param  array{a: list<float>, b: list<float>, d: list<float>, k: list<float>, a_at_retirement: float, b_at_retirement: float}  $basis
     */
    public static function from(
        array $basis,
        float $contribution,
        ?float $annualSpend,
        ?float $targetOverride = null,
    ): self {
        // The piece the stated contribution sits in: every figure below but
        // the required contribution is read at that contribution, and the
        // required contribution is solved across the pieces.
        $required = $annualSpend === null ? null : RetirementBasis::requiredContribution($basis, $annualSpend);
        $basis = RetirementBasis::at($basis, $contribution);

        $a = $basis['a'];
        $b = $basis['b'];
        $d = $basis['d'];
        $k = $basis['k'];

        $last = count($a) - 1;
        $spend = $annualSpend ?? 0.0;

        $projected = $basis['a_at_retirement'] + $contribution * $basis['b_at_retirement'];

        // Deliberately unclamped: this is the arithmetic answer, and the
        // clamped walk below is the reader's answer. Both are wanted.
        $ending = $a[$last] + $contribution * $b[$last] - $spend * $d[$last];

        // With no spend figure there is no requirement to state, and the
        // arithmetic says so rather than being suppressed: a pot nobody draws
        // on needs to be worth nothing, so every inverse below collapses to
        // zero. Zero is a *wrong answer* rather than a missing one — it would
        // put "needs $0" on the page and score every plan at 200% — so the
        // absence is carried as null, the same null-is-not-zero distinction
        // retirement_spend_monthly draws upstream.
        $answerable = $annualSpend !== null;

        [$depleted, $funded] = self::depletion($a, $b, $d, $contribution, $spend);

        return new self(
            projectedPot: round($projected, 2),
            requiredPot: $answerable && $k[$last] > 0
                ? round($projected - $ending / $k[$last], 2)
                : null,
            requiredContribution: $answerable && $required !== null
                ? round(max(0.0, $required), 2)
                : null,
            sustainableSpendMonthly: $answerable && $d[$last] > 0
                ? round(max(0.0, $spend + $ending / $d[$last]) / 12, 2)
                : null,
            depletedIndex: $depleted,
            annualSpend: $annualSpend,
            contribution: round($contribution, 2),
            targetOverride: $targetOverride,
            // Kept rather than discarded so App\Explain can *state* the three
            // inverses above instead of re-deriving them. An explainer that had
            // to recompute these could disagree with the figure printed beside
            // it, which is the one failure that feature cannot have.
            endingBalance: round($ending, 2),
            growthFactor: $k[$last],
            spendFactor: $d[$last],
            savedGrowth: round($basis['a_at_retirement'], 2),
            contributionGrowth: round($contribution * $basis['b_at_retirement'], 2),
            funded: $funded,
        );
    }

    /**
     * The first year the drawn balance reaches zero, and whether it ever held
     * anything.
     *
     * The same one-line rule RetirementAxis::compose() and its browser mirror
     * both apply, and deliberately a third copy rather than a shared call: this
     * class must be usable from a guidance rule and a dashboard widget, neither
     * of which builds an axis, and threading a composed series through them to
     * borrow four lines would cost more than it saves.
     *
     * **An empty pot has not run out.** Zero counts only once the pot has held
     * money, and below zero always counts, since something is then being drawn
     * that is not there. Exempting year zero alone told a 24-year-old with no
     * accounts that their money ran out next year.
     *
     * @param  list<float>  $a
     * @param  list<float>  $b
     * @param  list<float>  $d
     * @return array{0: int|null, 1: bool}
     */
    private static function depletion(array $a, array $b, array $d, float $contribution, float $spend): array
    {
        $depleted = null;
        $held = false;

        foreach ($a as $i => $base) {
            $value = $base + $contribution * $b[$i] - $spend * $d[$i];

            if ($i > 0 && $depleted === null && ($value < 0 || ($held && $value <= 0))) {
                $depleted = $i;
            }

            $held = $held || $value > 0;
        }

        return [$depleted, $held];
    }

    /**
     * The figure the score is measured against: the user's own, or the need.
     *
     * An override is taken at face value rather than clamped to the required
     * pot. Someone whose adviser handed them a number wants to track against
     * that number, and quietly substituting a different one would make the
     * percentage on screen answer a question they did not ask. Nothing is lost
     * by obliging them, because the two honest signals are unconditional: the
     * required pot is printed beside the score whatever the target says, and a
     * pot that runs dry is demoted out of on_track by status() no matter how
     * flattering the ratio. So the reader can set a target of $1 and still
     * cannot be told they are fine.
     */
    public function target(): ?float
    {
        return $this->targetOverride ?? $this->requiredPot;
    }

    /**
     * What fraction of the target this plan is on course to have.
     *
     * A target at or below zero means the drawdown is already covered without
     * savings — an income milestone carries it, or the stated spend is nothing
     * — and reads as fully funded rather than as a division by zero.
     */
    public function fundedRatio(): ?float
    {
        $target = $this->target();

        if ($this->annualSpend === null || $target === null) {
            return null;
        }

        if ($target <= 0) {
            return self::SCORE_CAP / 100;
        }

        return $this->projectedPot / $target;
    }

    /** The headline percentage, capped — past 200% the extra digits say nothing. */
    public function score(): ?int
    {
        $ratio = $this->fundedRatio();

        return $ratio === null ? null : min(self::SCORE_CAP, max(0, (int) round(100 * $ratio)));
    }

    public function status(): string
    {
        $score = $this->score();

        if ($score === null) {
            return 'unknown';
        }

        $band = match (true) {
            $score >= 100 => 'on_track',
            $score >= 80 => 'at_risk',
            default => 'off_track',
        };

        // Depletion outranks the ratio: what the reader sees run out cannot be
        // reported as on track. See the class docblock.
        return $this->depletedIndex !== null && $band === 'on_track' ? 'at_risk' : $band;
    }

    /** How far short the pot lands, or null when there is no question to answer. */
    public function shortfall(): ?float
    {
        $target = $this->target();

        return $target === null ? null : round(max(0.0, $target - $this->projectedPot), 2);
    }

    /** Whether the user is holding themselves to a figure of their own. */
    public function hasOwnTarget(): bool
    {
        return $this->targetOverride !== null;
    }

    /** Extra monthly contribution that would close it. Null when that lever is gone. */
    public function contributionGap(): ?float
    {
        return $this->requiredContribution === null
            ? null
            : round(max(0.0, $this->requiredContribution - $this->contribution), 2);
    }

    /** Monthly spending that would have to come off the plan instead. */
    public function spendGap(): ?float
    {
        if ($this->annualSpend === null || $this->sustainableSpendMonthly === null) {
            return null;
        }

        return round(max(0.0, $this->annualSpend / 12 - $this->sustainableSpendMonthly), 2);
    }

    /** Whether anything needs saying: the plan misses, on either reading. */
    public function isShort(): bool
    {
        return in_array($this->status(), ['at_risk', 'off_track'], true);
    }
}
