<?php

namespace App\Support;

use App\Models\SavingsGoal;
use Carbon\CarbonInterface;

/**
 * What a dated goal costs from here: the amount still to save, spread evenly
 * over the months left before its target date.
 *
 * Not a GoalTargetSource — those answer "what should the target be", and this
 * answers "what does the target cost". There is deliberately no answer for an
 * ongoing goal (nothing to divide by), a funded one (nothing left to save) or
 * one whose date has passed: "save it all this month" is a figure, but not one
 * the reader can act on, and the status badge already says Behind.
 *
 * Months are counted from today to the target date and rounded up, so a goal
 * due in three weeks is one month away rather than zero.
 *
 * The monthly figure is rounded up to the next cent, never to the nearest:
 * $10,000 over 13 months is $769.2308, and thirteen payments of $769.23 leave
 * the goal a cent short on the day. Divided as integer cents, so a pace that
 * comes out exact is not pushed up a cent by float error.
 */
final class GoalPace
{
    public function __construct(
        public readonly float $remaining,
        public readonly int $monthsLeft,
        public readonly float $monthly,
    ) {}

    public static function for(SavingsGoal $goal, ?CarbonInterface $today = null): ?self
    {
        if ($goal->isOngoing()) {
            return null;
        }

        $remaining = $goal->remainingAmount();
        $months = ($today ?? UserClock::today())->copy()->startOfDay()->diffInMonths($goal->target_date, false);

        if ($remaining <= 0 || $months <= 0) {
            return null;
        }

        $monthsLeft = (int) ceil($months);

        $cents = (int) round($remaining * 100);

        return new self($remaining, $monthsLeft, intdiv($cents + $monthsLeft - 1, $monthsLeft) / 100);
    }
}
