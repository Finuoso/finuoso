<?php

namespace App\Support;

use App\Enums\GoalTargetSource;
use Illuminate\Support\Carbon;

/**
 * What the app thinks a savings goal's target should be, and where it read that.
 *
 * **Never null, and never zero.** The "null with a reason" convention every
 * capacity figure in this app follows (PaymentCapacity::$missing,
 * DebtBudgetReconciler::forUser() answering null rather than a row of zeroes) —
 * folded into one object so the reason travels with the absence instead of
 * having to be re-derived by whoever received the null. `amount` is null when
 * the app cannot answer, and `reason` says why in the user's terms.
 *
 * The distinction matters most for the emergency fund, where the two states
 * look identical in a number and are opposite in meaning: "you have not tracked
 * or budgeted any spending yet" is not "you need $0 of emergency fund", and a
 * $0 buffer is the single worst figure this feature could put on a page.
 *
 * `caution` is the one field that is **not** part of the recipe, and it is
 * deliberately absent from `derivation()`. A verdict on whether saving beside
 * these debts loses money is a statement about the debts *today*, not about how
 * the figure was arrived at; storing it in the blob would make it a second
 * recorded number able to disagree with its own working, which is the trap
 * `GoalTargetDerivation::amount()` recomputes to avoid. It rides along on the
 * recommendation because both readers of one — the modal and the goal card —
 * want it at the same moment they want the figure.
 *
 * Copy is assembled from structured parts rather than from a pre-formatted
 * sentence: money is drawn with the money component on a page and formatted by
 * the notice class in a nudge, so this object carries the figures and the noun
 * and lets each surface render in its own idiom.
 */
final class GoalTargetRecommendation
{
    /**
     * @param  array<string, mixed>  $params
     */
    private function __construct(
        public readonly GoalTargetSource $source,
        public readonly array $params,
        public readonly ?float $amount,
        public readonly float $basis,
        public readonly string $basisNoun,
        public readonly ?string $sourceNote,
        public readonly ?int $sourceYear,
        public readonly ?string $reason,
        public readonly ?SavingsVersusDebt $caution,
    ) {}

    /**
     * @param  array<string, mixed>  $params
     */
    public static function of(
        GoalTargetSource $source,
        array $params,
        float $amount,
        float $basis,
        string $basisNoun,
        ?string $sourceNote = null,
        ?int $sourceYear = null,
        ?SavingsVersusDebt $caution = null,
    ): self {
        return new self(
            $source,
            $params,
            round($amount, 2),
            round($basis, 2),
            $basisNoun,
            $sourceNote,
            $sourceYear,
            null,
            $caution,
        );
    }

    /**
     * @param  array<string, mixed>  $params
     */
    public static function unavailable(GoalTargetSource $source, array $params, string $reason): self
    {
        return new self($source, $params, null, 0.0, '', null, null, $reason, null);
    }

    public function available(): bool
    {
        return $this->amount !== null;
    }

    /**
     * The blob to store beside the figure when the user commits this.
     *
     * Built here rather than in the controller so the recipe that produced a
     * recommendation and the recipe written to the database cannot differ —
     * which is what makes a later drift comparison a statement about the world
     * rather than about a transcription.
     */
    public function derivation(?Carbon $today = null): GoalTargetDerivation
    {
        return GoalTargetDerivation::make(
            $this->source,
            $this->params,
            $this->basis,
            ($today ?? UserClock::today())->toDateString(),
        );
    }
}
