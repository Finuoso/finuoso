<?php

namespace App\Guidance\Rules;

use App\Guidance\Cadence;
use App\Guidance\Channel;
use App\Guidance\GuidanceRule;
use App\Guidance\Nudge;
use App\Models\Budget;
use App\Models\Category;
use App\Models\User;
use App\Support\UserClock;
use App\Support\YearParam;

/**
 * The time-of-year case: it is November or December and next year has no budget.
 *
 * The two months are the whole rule — planning next year in March is not
 * something to be prompted about, and planning it in January is late. Annually,
 * so a dismissal in November stands through December and the question returns
 * with the next autumn.
 */
class PlanNextYearRule extends GuidanceRule
{
    /** Inclusive month window. November is when the question starts being useful. */
    private const FROM_MONTH = 11;

    public function key(): string
    {
        return 'plan-next-year';
    }

    public function label(): string
    {
        return 'Plan next year\'s budget';
    }

    public function helpKey(): ?string
    {
        return 'budget-planner';
    }

    public function description(): string
    {
        return 'Whether next year has a budget yet, once this year has enough in it to copy from.';
    }

    public function priority(): int
    {
        return 40;
    }

    /** Also in the email digest, for a reader who has stopped signing in (docs/prompt-rules.md). */
    public function channels(): array
    {
        return [Channel::InApp, Channel::Email];
    }

    public function cadence(): Cadence
    {
        return Cadence::Annually;
    }

    /**
     * The most literal "not yet" in the registry: for ten months of every year
     * this rule cannot fire, and saying *All clear* about it was saying the user
     * had planned a budget they had not been asked about.
     *
     * Categories are checked first even though the month is free, inverting the
     * cheapest-first habit deliberately: in January with no categories, "once
     * November arrives" is a misdirection, where "once you have categories" names
     * the thing actually standing in the way.
     */
    public function dormantReason(User $user): ?string
    {
        if (Category::forUser()->doesntExist()) {
            return 'once you have categories';
        }

        return UserClock::today()->month < self::FROM_MONTH
            ? 'once November arrives'
            : null;
    }

    public function evaluate(User $user): ?Nudge
    {
        $next = (int) UserClock::today()->year + 1;

        // YearParam::max() is the current year + 2, so next year is always inside
        // it — checked rather than assumed, since a CTA pointing at a year the
        // planner will not open is a dead end rather than a nudge.
        if ($next > YearParam::max()) {
            return null;
        }

        if (Budget::forUser()->where('year', $next)->exists()) {
            return null;
        }

        return new Nudge(
            key: $this->key(),
            title: "Plan your {$next} budget",
            body: "The year is nearly out and {$next} has no budget yet. Going through it "
                .'line by line, with this year\'s budget and a suggestion from its history '
                .'beside each one, means January starts with something to track against.',
            ctaLabel: "Plan the {$next} budget",
            // The guided form of Manage Budgets' Add (the next-year wizard rule).
            // Safe to send here unconditionally: the rule only speaks once
            // categories exist and while the year has no budget, the two things
            // the wizard itself refuses without.
            ctaUrl: route('budget.plan.start', ['year' => $next]),
            context: ['year' => $next],
        );
    }
}
