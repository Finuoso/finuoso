<?php

namespace App\Enums;

/**
 * What is funding a monthly debt payment, in five steps down from "you already
 * planned for this" to "nothing we can see pays for this".
 *
 * The order is the point. Each tier spends a *different* pool, and the pools are
 * disjoint rather than nested:
 *
 *   DebtBudget       — headroom inside the categories already budgeted to pay
 *                      debt. Committed to this job and not yet used by it.
 *   Unallocated      — income the budget assigns to nothing at all. Real,
 *                      spendable, not currently promised to another line.
 *   SavingsPastTarget— a *stock*, and the part of it no goal still has a claim
 *                      on: what is saved beyond every target set. Paying here
 *                      draws a balance down, so it is survivable for a while and
 *                      then it is not — which is why the savings tiers are the
 *                      only ones whose test involves time.
 *   SavingsInGoals   — the same stock, past that line: money that is still
 *                      funding a goal, and spending it costs the goal.
 *   Unfunded         — beyond all four.
 *
 * **Why savings is two tiers rather than one.** It was one for a release, and
 * one tier meant a half-funded emergency fund and a holiday pot $3,000 over
 * target were the same dollars to tierAt(): every dollar saved, for any reason,
 * at any stage, equally available to throw at a debt. That is exactly the claim
 * HighAprVersusSavingsRule spends a paragraph of copy refusing to make ("keep
 * enough back for emergencies, or the balance comes straight back at the same
 * rate"), so the arithmetic and the copy disagreed. Splitting the stock lets
 * both say the same thing, and lets the copy be concrete about which part is
 * genuinely spare instead of hedging about all of it.
 *
 * Only the first two are funded(), and **that boundary did not move** — this is
 * a subdivision of the old savings tier, not a promotion out of it. Neither
 * savings tier may become funded(): OfferAnalyzer's best-affordable-move
 * considers only funded() tiers precisely so the app never *recommends* a
 * drawdown, per the debt-savings contact rule. A drawdown is shown and
 * described, never recommended, because clearing 22% debt with 4% savings wins
 * on paper every time and is still wrong for someone who then re-borrows it.
 *
 * There is no color method here. Bands are painted from one SCSS map keyed by
 * these values (.viz-band[data-tier]), so the chart and its legend cannot drift
 * apart. The funded pair stays one green at two strengths — "both of these are
 * fine, one of them you had already planned for" — and the savings pair is
 * deliberately **not** built that way. Two strengths of one hue says the two
 * differ in degree; these differ in kind, since one costs a goal and the other
 * costs nothing anyone was counting on. So SavingsInGoals **keeps the amber**
 * the single savings tier always had, and SavingsPastTarget takes a new teal
 * (--viz-spare) *above* it. That direction matters: the band a reader already
 * knows keeps its meaning, and the split only ever adds a better tier over the
 * top of it rather than re-pointing an existing color at something milder.
 *
 * Teal specifically, and not a free choice. Green is spoken for — it means
 * *funded out of income* here, and this is a balance — while
 * goal-progress.blade.php already paints the past-target segment of a savings
 * bar with .bg-info, so teal is where "past the target" already lives. Using it
 * here keeps one color on one meaning across both features, which is the
 * reservation SavingsGoalStatus's docblock makes; a fresh hue would have spent
 * it instead.
 */
enum PaymentTier: string
{
    case DebtBudget = 'debt_budget';

    case Unallocated = 'unallocated';

    case SavingsPastTarget = 'savings_past_target';

    case SavingsInGoals = 'savings_in_goals';

    case Unfunded = 'unfunded';

    public function label(): string
    {
        return match ($this) {
            self::DebtBudget => 'Within your debt budget',
            self::Unallocated => 'Uses unallocated income',
            self::SavingsPastTarget => 'Savings past your goal targets',
            self::SavingsInGoals => 'Money inside your savings goals',
            self::Unfunded => 'Beyond what we can see funding',
        };
    }

    /**
     * The short form, for a chip beside a figure rather than a legend row.
     */
    public function shortLabel(): string
    {
        return match ($this) {
            self::DebtBudget => 'Budgeted',
            self::Unallocated => 'Unallocated income',
            self::SavingsPastTarget => 'Savings past target',
            self::SavingsInGoals => 'Inside a goal',
            self::Unfunded => 'Unfunded',
        };
    }

    /**
     * As *type*. Plain .text-warning is #ffc107, which the Budget Remaining rule
     * already documents as unreadable on a light surface, so the deeper savings
     * tier takes Bootstrap 5.3's -emphasis variant; its neighbors are legible
     * unqualified. Unallocated is deliberately not green: it is fine, but it is
     * not the tier you had planned for, and two greens in running text read as
     * one. The savings pair separates on hue here exactly as it does in the
     * bands, and for the same reason — a difference in kind, not in degree —
     * so the one that costs a goal keeps the warning color and the one that
     * costs nothing takes the informational one.
     */
    public function textClass(): string
    {
        return match ($this) {
            self::DebtBudget => 'text-success',
            self::Unallocated => 'text-body-secondary',
            self::SavingsPastTarget => 'text-info-emphasis',
            self::SavingsInGoals => 'text-warning-emphasis',
            self::Unfunded => 'text-danger',
        };
    }

    /**
     * Whether a payment at this level is paid for out of income. False for both
     * savings tiers — those are paid for out of a balance, which runs out.
     */
    public function funded(): bool
    {
        return $this === self::DebtBudget || $this === self::Unallocated;
    }

    /** Whether this level draws on a balance rather than on income. */
    public function fromSavings(): bool
    {
        return $this === self::SavingsPastTarget || $this === self::SavingsInGoals;
    }

    /**
     * How bad this tier is, as an orderable number — 0 best, 4 worst.
     *
     * Exists for PaymentAxis::zones()'s ratchet. That scan used to latch on
     * Unfunded alone, which was enough while savings was one tier: the two
     * budget ceilings are monotone thresholds on the payment, so the only
     * non-monotone step was the savings test, and the only thing below it was
     * Unfunded. With savings split, `draw x months` can clear the past-target
     * pool at one point and not the next, so an honest per-point scan can go
     * past-target, in-goals, past-target and stripe the band. Same failure the
     * old latch existed to prevent, one tier higher, so the latch generalizes
     * to a rank rather than gaining a second special case.
     */
    public function rank(): int
    {
        return match ($this) {
            self::DebtBudget => 0,
            self::Unallocated => 1,
            self::SavingsPastTarget => 2,
            self::SavingsInGoals => 3,
            self::Unfunded => 4,
        };
    }
}
