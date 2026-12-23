<?php

namespace App\Guidance\Rules;

use App\Guidance\Cadence;
use App\Guidance\GuidanceRule;
use App\Guidance\Nudge;
use App\Models\Budget;
use App\Models\Category;
use App\Models\User;
use App\Support\UserClock;

/**
 * Step two of first-run: categories exist but this year has no budget.
 *
 * Annually rather than Once, because dismissing it in 2026 says nothing about
 * 2027 — the question is asked again of each new year, which is exactly what a
 * calendar-period cadence is for.
 */
class CreateBudgetRule extends GuidanceRule
{
    public function key(): string
    {
        return 'create-budget';
    }

    public function label(): string
    {
        return 'Create this year\'s budget';
    }

    public function helpKey(): ?string
    {
        return 'budget-planner';
    }

    public function description(): string
    {
        return 'Whether this year has a budget for your spending to be measured against.';
    }

    public function priority(): int
    {
        return 20;
    }

    public function cadence(): Cadence
    {
        return Cadence::Annually;
    }

    /**
     * What keeps this from stacking under SetUpCategoriesRule on a brand-new
     * account: there is nothing to budget until there are rows to budget against.
     */
    public function dormantReason(User $user): ?string
    {
        return Category::forUser()->doesntExist()
            ? 'once you have categories'
            : null;
    }

    public function evaluate(User $user): ?Nudge
    {
        $year = (int) UserClock::today()->year;

        if (Budget::forUser()->where('year', $year)->exists()) {
            return null;
        }

        return new Nudge(
            key: $this->key(),
            title: "You have no {$year} budget yet",
            body: 'Put a figure against each category and the tracking worksheet, the '
                .'budget report and the dashboard all have something to measure against. '
                .'You can copy last year\'s and adjust it.',
            ctaLabel: "Build the {$year} budget",
            // The year is explicit, the two dashboard budget widgets' rule: this
            // nudge speaks for the calendar year, and a bare /budget would follow
            // the remembered year instead — which may be the one the user was
            // reading, not the one that has no budget.
            ctaUrl: route('budget.index', ['year' => $year]),
            context: ['year' => $year],
        );
    }
}
