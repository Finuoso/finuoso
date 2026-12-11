<?php

namespace App\Guidance;

use Carbon\CarbonInterface;

/**
 * How often a rule may speak again *after the user has answered it* — dismissed
 * it or marked it done. It says nothing about how often a nudge is shown while
 * it is still open; an open nudge shows every time its rule applies.
 *
 * Deliberately evaluated live (GuidanceEvaluator::speaks) rather than baked into
 * a row at dismiss time as an expiry date. A rule's cadence is a property of the
 * rule, so changing one has to move every existing row with it — a rule
 * downgraded from Annually to Monthly must start speaking again next month, not
 * next year because that is what was written down when the user dismissed it.
 *
 * Snoozing is the other axis and is *not* this: it is a user-chosen delay stored
 * on the row as `snoozed_until`, which is why the two are separate columns.
 */
enum Cadence: string
{
    case Once = 'once';
    case Monthly = 'monthly';
    case Annually = 'annually';
    case Always = 'always';

    /**
     * The start of the current period — an answer given before it has expired.
     * Null for Once, which never expires.
     */
    public function periodStart(CarbonInterface $now): ?CarbonInterface
    {
        return match ($this) {
            self::Once => null,
            self::Monthly => $now->copy()->startOfMonth(),
            self::Annually => $now->copy()->startOfYear(),
            // Nothing shorter than a day: "always" means this rule speaks up
            // whenever it applies, but a Dismiss button that undid itself on the
            // next page load would not be a button. No seed rule uses it.
            self::Always => $now->copy()->startOfDay(),
        };
    }

    /**
     * When an answer given *now* stops standing — the start of the next period.
     *
     * Null for Once, which never expires on its own, and the guidance page says
     * exactly that rather than inventing a date. Derived from periodStart() so
     * the period arithmetic stays in one place: this is the same boundary
     * allowsAgainSince() compares against, one period later.
     */
    public function nextPeriodStart(CarbonInterface $now): ?CarbonInterface
    {
        $start = $this->periodStart($now);

        if ($start === null) {
            return null;
        }

        // periodStart() already returns a copy, so these do not touch $now.
        return match ($this) {
            self::Once => null,
            self::Monthly => $start->addMonth(),
            self::Annually => $start->addYear(),
            self::Always => $start->addDay(),
        };
    }

    /** Whether an answer given at $answeredAt has expired and the rule may speak again. */
    public function allowsAgainSince(?CarbonInterface $answeredAt, CarbonInterface $now): bool
    {
        if ($answeredAt === null) {
            return true;
        }

        $start = $this->periodStart($now);

        return $start !== null && $answeredAt->lessThan($start);
    }

    /**
     * How many days GuidanceRule::snoozeDays() grants by default, before any
     * per-rule override. A flat 30 regardless of cadence used to leave every
     * Monthly rule with "Not now" outlasting "Got it": an answer given two days
     * before month-end is undone in two days (periodStart() rolls over), while a
     * 30-day snooze on the same click ran a month past that. Monthly rules get a
     * week instead — no shorter than dismissing outright, and short enough that
     * "Not now" still reads as the gentler choice, first worked out by
     * TrackLastMonthRule before this became every Monthly rule's default.
     */
    public function defaultSnoozeDays(): int
    {
        return match ($this) {
            self::Monthly => 7,
            self::Once, self::Annually, self::Always => 30,
        };
    }
}
