<?php

namespace App\Support;

use Illuminate\Support\Carbon;
use Illuminate\Support\Number;

/**
 * What the app says about a savings goal whose recipe no longer produces the
 * figure it was set from.
 *
 * Copy lives here rather than at the call sites for the reason ChargeNotice,
 * PayoffConstraintNotice and TransferOfferVerdict do: the goal card and
 * GoalTargetDriftedRule read the same two numbers, and a second phrasing of one
 * answer is how two surfaces begin disagreeing. It is **advisory only** —
 * nothing here moves a target or refuses a save, which is the whole of the
 * recompute-don't-drive decision.
 *
 * **Both directions speak, and they are different messages.** A recipe that now
 * asks for more is a goal quietly under-aimed and warrants a warning; one that
 * asks for less is a person whose expenses came down, and they have earned the
 * smaller number as much as the other has earned the warning. Saying only the
 * first would make this a device for noticing failure — the same trap
 * ChargeNotice records.
 */
final readonly class GoalTargetNotice
{
    public function __construct(
        public string $level,
        public string $title,
        public string $text,
    ) {}

    /**
     * Null when the move is not worth mentioning. The threshold lives on
     * GoalTargetEstimator so the card that offers the Update button and the rule
     * that sends the reader to it cannot apply different tests — a nudge landing
     * on a page with nothing to press is the failure this shares with
     * DebtBudgetReconciler::MIN_MEANINGFUL_SURPLUS.
     *
     * @param  array{was: float, now: float, delta: float, due?: Carbon|null}  $drift
     */
    public static function forDrift(string $goalName, array $drift): self
    {
        // The bill it saves for has moved on, so the date is the news.
        if (($drift['due'] ?? null) !== null) {
            return new self(
                'info',
                'Your '.$goalName.' savings goal has a new due date',
                'The bill it saves for is next due '.$drift['due']->format('M j, Y').' at '.self::money($drift['now'])
                    .'. Updating the goal takes that amount and date.',
            );
        }

        return $drift['delta'] > 0
            ? new self(
                'warning',
                'Your '.$goalName.' target is aiming lower than it should',
                'It was set at '.self::money($drift['was']).' from your own figures, and the same '
                    .'working now comes to '.self::money($drift['now']).' — '
                    .self::money($drift['delta']).' more. Updating it re-reads your numbers and '
                    .'moves the target.',
            )
            : new self(
                'info',
                'Your '.$goalName.' target could come down',
                'It was set at '.self::money($drift['was']).' from your own figures, and the same '
                    .'working now comes to '.self::money($drift['now']).' — '
                    .self::money(abs($drift['delta'])).' less. Updating it frees that much for '
                    .'something else.',
            );
    }

    private static function money(float $amount): string
    {
        return Number::currency($amount);
    }
}
