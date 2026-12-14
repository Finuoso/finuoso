<?php

namespace App\Support;

use App\Enums\FundingGap;
use App\Enums\PaymentTier;

/**
 * How much a user can put toward a debt payment — or a retirement contribution —
 * each month, and what pays for each step of it. Built by
 * App\Services\PaymentCapacityService; read by the offer analyzer and the
 * retirement contribution axis to band their axes.
 *
 * Three things here are load-bearing:
 *
 * **`committed` is a floor, not a band.** It is what the debts in scope already
 * cost every month. Nothing below it is a modellable choice, so the axis starts
 * there and the first band starts there too. It is **zero** on the contribution
 * axis, where contributing nothing is always available, and the first band
 * therefore spans $0 to the budgeted figure rather than sitting above a
 * contractual minimum. Same expression, two floors.
 *
 * **A missing tier is null, never zero, and always carries a reason.** A user
 * with no budget and a user who budgets exactly their minimums are in very
 * different situations, and a silent zero renders them identically — as a
 * narrow green band and a huge red one, which is a confident wrong answer from
 * a tool whose whole job is to stop giving those. blind() is the check callers
 * make before drawing anything at all.
 *
 * **`savings` is a stock; the other three are flows.** That asymmetry is why
 * tierAt() takes a month count: $180/mo out of $4,200 of savings is
 * comfortable for a year and impossible for four, and no threshold on the
 * payment alone can tell those apart.
 *
 * **The stock is one total with a line drawn through it, not two figures.**
 * `savings` still means everything saved, exactly as it always did, and
 * `savingsPastTarget` is the part of it no goal has a claim on any more. The
 * in-goals part is *derived* (`savings - savingsPastTarget`) rather than
 * stored, so the two halves cannot drift and every existing reader of `savings`
 * keeps its meaning unchanged. Both are null together — that null means "no
 * savings goals at all", which is a different statement from a zero, per the
 * missing-tier rule above. A **zero** `savingsPastTarget` beside a real
 * `savings` is the ordinary case and a true statement in its own right: money
 * is saved, none of it is past a target.
 *
 * And one invariant the builder is responsible for, written here because this
 * is where it is read: **fundedCeiling() must not move when a debt is tagged to
 * a budget category.** Tagging changes which pool pays a minimum, never how
 * much money exists. PaymentCapacityService::for() nets the untagged minimums
 * out of `unallocated` to make that true; see the payment-capacity rule in
 * docs/debt-rules.md for the arithmetic and for what it looked like when it was
 * not true.
 */
final readonly class PaymentCapacity
{
    private function __construct(
        public int $year,
        /** What the debts in scope already cost per month — the axis floor. Zero for contributions. */
        public float $committed,
        /**
         * Budget headroom above that floor: the debt lines' surplus over the
         * minimums, or — the floor being zero — the whole of what is budgeted
         * for retirement. Null: nothing linked, or linked to a category
         * carrying no budget.
         */
        public ?float $debtBudget,
        /**
         * Monthly income the budget assigns to nothing. Deliberately RAW: an
         * over-budgeted year is genuinely negative, and the copy should be able
         * to say so even though the ceilings clamp it away.
         */
        public ?float $unallocated,
        /** Total saved. A balance, not a rate. Null: no goals. */
        public ?float $savings,
        /**
         * The part of that total saved *past* every goal's target — money the
         * goals are done with. Between 0 and `savings`; null exactly when
         * `savings` is, since both mean "there are no goals here".
         */
        public ?float $savingsPastTarget,
        /** @var array<string, string> PaymentTier value => why it is absent */
        public array $missing,
        /**
         * How far the debt categories fall *below* their debts' minimums —
         * the other side of debtBudget's max(0, ...), which would otherwise
         * render "no room left" and "does not even cover the minimums"
         * identically. Reported so the copy can name it; the ceilings are
         * unaffected, since `committed` is a floor either way.
         */
        public float $shortfall = 0.0,
        /**
         * Whether anything names the budget category that pays it — a debt on
         * one axis, a retirement account on the other. Not derivable from
         * `debtBudget`, which is null for *both* "nothing linked" and "linked
         * to a category carrying no budget" — two states needing opposite
         * instructions. Read by fundingGap() and nothing else.
         */
        public bool $debtsLinked = false,
        /**
         * The minimums of debts that name no budget category, which
         * PaymentCapacityService::for() counts as paid out of `unallocated`.
         * Reported, not a tier: the ceilings are unaffected. It is here so the
         * copy can say what that conservative reading costs. A budget line that
         * already pays those debts is invisible until the debts are linked to
         * it, and linking can raise fundedCeiling() by that line's budget (the
         * unlinked-line rule in docs/debt-rules.md). Zero on the contribution
         * axis, which nets nothing.
         */
        public float $unlinkedMinimums = 0.0,
    ) {}

    /**
     * `$savingsPastTarget` defaults to "none of it", which is the conservative
     * reading and the one a forgetful caller should get: it understates what is
     * spare and never overstates it, so an omission costs a reader a green-ish
     * band they were entitled to rather than telling them a goal's money is
     * free. PaymentCapacityService always passes it.
     *
     * @param  array<string, string>  $missing
     */
    public static function make(
        int $year,
        float $committed,
        ?float $debtBudget,
        ?float $unallocated,
        ?float $savings,
        ?float $savingsPastTarget = null,
        array $missing = [],
        float $shortfall = 0.0,
        bool $debtsLinked = false,
        float $unlinkedMinimums = 0.0,
    ): self {
        return new self(
            $year,
            round($committed, 2),
            $debtBudget === null ? null : round($debtBudget, 2),
            $unallocated === null ? null : round($unallocated, 2),
            $savings === null ? null : round($savings, 2),
            // Clamped into the total rather than trusted: the two halves are a
            // subdivision, and a past-target figure above the stock it is part
            // of would make drawAt()/tierAt() disagree about the same dollars.
            // Null whenever there is no stock to subdivide, so the pair is
            // null together and "no goals" stays one state.
            $savings === null ? null : round(min(max(0, $savingsPastTarget ?? 0), $savings), 2),
            $missing,
            round($shortfall, 2),
            $debtsLinked,
            round(max(0, $unlinkedMinimums), 2),
        );
    }

    /**
     * The most that can be paid without spending anything the budget has not
     * already promised to this job — the debt lines, or the retirement line.
     */
    public function budgetCeiling(): float
    {
        return round($this->committed + max(0, $this->debtBudget ?? 0), 2);
    }

    /**
     * The most that can be paid out of income at all. Above this, a payment is
     * coming out of a balance.
     */
    public function fundedCeiling(): float
    {
        return round($this->budgetCeiling() + max(0, $this->unallocated ?? 0), 2);
    }

    /** How much of a given payment comes out of savings each month. */
    public function drawAt(float $payment): float
    {
        return round(max(0, $payment - $this->fundedCeiling()), 2);
    }

    /**
     * How many whole months of savings a payment consumes. Null when nothing is
     * being drawn, or when there is no savings figure to draw from — two
     * different reasons for "no number", both of which the caller phrases
     * differently, hence the null rather than a 0 or an INF.
     *
     * Still measured against the **whole** stock, which is what "how long can I
     * keep this up" means. Its shorter twin below answers the other question.
     */
    public function runwayMonths(float $payment): ?int
    {
        $draw = $this->drawAt($payment);

        if ($draw <= 0 || $this->savings === null) {
            return null;
        }

        return (int) floor($this->savings / $draw);
    }

    /**
     * How many whole months the draw lasts before it starts costing a goal.
     *
     * The actionable half of the runway, and the reason the split is worth
     * having in prose as well as in paint: "savings covers this for 31 months"
     * and "it stops being spare money after 4" are both true, and only the
     * second one tells the reader what they are about to spend. Zero is a real
     * answer here and is *not* null — it means the very first month is already
     * into goal money, which is precisely the case worth saying out loud.
     *
     * Null on the same two conditions as runwayMonths(), so a caller that has
     * one has the other.
     */
    public function goalFreeMonths(float $payment): ?int
    {
        $draw = $this->drawAt($payment);

        if ($draw <= 0 || $this->savingsPastTarget === null) {
            return null;
        }

        return (int) floor($this->savingsPastTarget / $draw);
    }

    /** What is saved that a goal still has a claim on. The other half of the stock. */
    public function savingsInGoals(): ?float
    {
        return $this->savings === null
            ? null
            : round($this->savings - ($this->savingsPastTarget ?? 0), 2);
    }

    /**
     * Which pool pays for this payment level.
     *
     * $months is how long the level has to be sustained — the caller passes the
     * *longer* of the courses on screen, because the bands are one background
     * painted once and the reading that cannot mislead is the conservative one.
     * A null $months means the balance never clears, so the draw never stops and
     * no finite savings balance covers it.
     */
    public function tierAt(float $payment, ?int $months): PaymentTier
    {
        if ($payment <= $this->budgetCeiling() + 0.005) {
            return PaymentTier::DebtBudget;
        }

        if ($payment <= $this->fundedCeiling() + 0.005) {
            return PaymentTier::Unallocated;
        }

        if ($this->savings === null || $months === null) {
            return PaymentTier::Unfunded;
        }

        // Sustaining the level is what is being tested, so the whole cost of
        // sustaining it is weighed against each pool in turn — not the monthly
        // draw against a monthly share. A level that eats the spare money in
        // four months and then keeps going is not funded by the spare money.
        $cost = $this->drawAt($payment) * $months;

        if ($cost <= ($this->savingsPastTarget ?? 0) + 0.005) {
            return PaymentTier::SavingsPastTarget;
        }

        return $cost <= $this->savings + 0.005
            ? PaymentTier::SavingsInGoals
            : PaymentTier::Unfunded;
    }

    /**
     * The same capacity with part of the savings already spent — a lump sum
     * applied at month 0 is money that cannot also fund the monthly payment,
     * and without this the analyzer would spend it twice.
     *
     * **A lump sum spends the past-target money first**, which is the same
     * order a reader would spend it in and the only order that keeps the two
     * halves consistent: subtracting the same amount from both, each clamped at
     * zero, is exactly "free money first, then goal money". A $3,000 lump
     * against $4,200 saved of which $1,200 is spare leaves $1,200 total and
     * $0 spare — the lump ate all the spare money and $1,800 of goal money, and
     * what is left is all committed. Taking it off the total alone would leave
     * the spare figure intact and let the axis band the same $1,200 twice,
     * which is this method's own bug one level down.
     */
    public function withSavingsReserved(float $amount): self
    {
        if ($this->savings === null || $amount <= 0) {
            return $this;
        }

        return new self(
            $this->year,
            $this->committed,
            $this->debtBudget,
            $this->unallocated,
            round(max(0, $this->savings - $amount), 2),
            $this->savingsPastTarget === null
                ? null
                : round(max(0, $this->savingsPastTarget - $amount), 2),
            $this->missing,
            $this->shortfall,
            $this->debtsLinked,
            $this->unlinkedMinimums,
        );
    }

    /**
     * True when nothing in the budget can speak to affordability at all. Callers
     * must draw no bands in this state: a band built from `committed` alone
     * would say "your budget covers exactly your minimums", which is not what
     * the absence of a budget means.
     */
    public function blind(): bool
    {
        return $this->debtBudget === null && $this->unallocated === null;
    }

    /**
     * What the budget cannot say about this axis, and what would close it —
     * null once a linked category actually carries a budget, which is the one
     * state with nothing to report.
     *
     * The four cases and their severities are documented on the enum. This is
     * the only place they are decided: the Overview used to re-derive two of
     * them in Blade from the reconciler, which is a second source of truth for
     * a fact this object already holds.
     */
    public function fundingGap(): ?FundingGap
    {
        if ($this->debtBudget !== null) {
            return null;
        }

        if ($this->unallocated === null) {
            return $this->debtsLinked ? FundingGap::LinkedNoBudget : FundingGap::NoBudget;
        }

        return $this->debtsLinked ? FundingGap::LinkedUnbudgeted : FundingGap::Unlinked;
    }

    /** Why a tier is absent, for copy that names the gap instead of hiding it. */
    public function missingReason(PaymentTier $tier): ?string
    {
        return $this->missing[$tier->value] ?? null;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'year' => $this->year,
            'committed' => $this->committed,
            'debt_budget' => $this->debtBudget,
            'unallocated' => $this->unallocated,
            'savings' => $this->savings,
            'savings_past_target' => $this->savingsPastTarget,
            'savings_in_goals' => $this->savingsInGoals(),
            'shortfall' => $this->shortfall,
            'budget_ceiling' => $this->budgetCeiling(),
            'funded_ceiling' => $this->fundedCeiling(),
            'blind' => $this->blind(),
            'funding_gap' => $this->fundingGap()?->value,
            'missing' => $this->missing,
        ];
    }
}
