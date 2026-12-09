<?php

namespace App\Guidance\Rules;

use App\Guidance\Cadence;
use App\Guidance\GuidanceRule;
use App\Guidance\Nudge;
use App\Models\Category;
use App\Models\User;

/**
 * The zero-data case. Sign-up seeds nothing at all, so this is the first thing
 * every new account is told — see the category-onboarding rule in docs/budget-planner-rules.md.
 *
 * Not dismissible: an account with no categories cannot budget, track, or report
 * on anything, so there is no version of "not now" that leaves the app usable.
 * It needs no completion state either — a single category makes it stop firing.
 */
class SetUpCategoriesRule extends GuidanceRule
{
    public function key(): string
    {
        return 'set-up-categories';
    }

    public function label(): string
    {
        return 'Set up categories';
    }

    public function helpKey(): ?string
    {
        return 'getting-started';
    }

    public function description(): string
    {
        return 'Whether you have any categories at all. Budgeting and tracking both need them.';
    }

    public function priority(): int
    {
        return 10;
    }

    public function cadence(): Cadence
    {
        return Cadence::Once;
    }

    public function dismissible(): bool
    {
        return false;
    }

    public function evaluate(User $user): ?Nudge
    {
        if (Category::forUser()->exists()) {
            return null;
        }

        return new Nudge(
            key: $this->key(),
            title: 'Set up your categories',
            body: 'Categories are the rows of your budget and your tracking worksheet — '
                .'everything else in Finuoso hangs off them. Start from a ready-made set '
                .'and rename what does not fit, or build your own.',
            ctaLabel: 'Set up categories',
            // The planner's empty state hosts the setup modal; that is the only
            // place a first category is created (the /categories page is
            // deprecated and unlinked). No year: the planner resolves the
            // remembered one, and a user with no categories has no year to lose.
            ctaUrl: route('budget.index'),
        );
    }
}
