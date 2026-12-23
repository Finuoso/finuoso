<?php

namespace App\Guidance\Rules;

use App\Guidance\Cadence;
use App\Guidance\Channel;
use App\Guidance\GuidanceRule;
use App\Guidance\Nudge;
use App\Models\Category;
use App\Models\User;
use App\Support\TrackingProgress;
use App\Support\TrackingStart;
use App\Support\UserClock;

/**
 * The per-month case, and the one the five-minutes-a-month user is here for:
 * last month has gone by and less than half of it is filled in.
 *
 * Half rather than "not finished", because a worksheet is rarely finished — a
 * user who has entered twenty of twenty-four categories does not need telling,
 * and a nudge that fires on every incomplete month is a nudge that gets turned
 * off. Monthly cadence: dismissing December says nothing about January.
 */
class TrackLastMonthRule extends GuidanceRule
{
    /** Below this share of categories entered, last month is worth mentioning. */
    private const THRESHOLD = 0.5;

    public function key(): string
    {
        return 'track-last-month';
    }

    public function label(): string
    {
        return 'Track last month';
    }

    public function helpKey(): ?string
    {
        return 'tracking-worksheet';
    }

    public function description(): string
    {
        return 'Whether last month has been filled in on the tracking worksheet.';
    }

    public function priority(): int
    {
        return 30;
    }

    /** Also in the email digest, for a reader who has stopped signing in (docs/prompt-rules.md). */
    public function channels(): array
    {
        return [Channel::InApp, Channel::Email];
    }

    public function cadence(): Cadence
    {
        return Cadence::Monthly;
    }

    /**
     * There is nothing to track against without categories, and asking a user to
     * fill in a worksheet that has no rows is asking them to do the previous
     * rule's job. TrackingProgress's `total` is the user's category count, so this
     * is the same gate evaluate() used to read off it.
     */
    public function dormantReason(User $user): ?string
    {
        return Category::forUser()->doesntExist()
            ? 'once you have categories'
            : null;
    }

    public function evaluate(User $user): ?Nudge
    {
        // Last month, not this one: the month you are living in is supposed to be
        // half empty. Carbon carries the year back over a January boundary, which
        // is why both halves travel together from here on.
        $last = UserClock::today()->subMonthNoOverflow();
        $year = (int) $last->year;
        $month = (int) $last->month;

        // A month from before the account existed was never this reader's to
        // track: a December newcomer is not asked for November (TrackingStart).
        if (! TrackingStart::expects($user, $year, $month)) {
            return null;
        }

        $progress = TrackingProgress::forMonth($year, $month);

        // dormantReason() is the real gate; this one only keeps the division below
        // safe if the two ever disagree.
        if ($progress['total'] === 0) {
            return null;
        }

        if ($progress['entered'] / $progress['total'] >= self::THRESHOLD) {
            return null;
        }

        $name = $last->format('F Y');

        return new Nudge(
            key: $this->key(),
            title: "Track your {$name} spending",
            body: $progress['entered'] === 0
                ? "Nothing is recorded for {$name} yet. Filling it in is what gives the "
                    .'budget report and the variance hints something to compare against.'
                : "Only {$progress['entered']} of {$progress['total']} categories are filled in "
                    ."for {$name}.",
            ctaLabel: "Open {$name}",
            // Both halves are explicit. The month alone would be wrong every
            // January — last month is in the previous year — and the year alone
            // would land on whichever month the session remembered.
            ctaUrl: route('tracking.index', ['year' => $year, 'month' => $month]),
            context: ['year' => $year, 'month' => $month] + $progress,
        );
    }
}
