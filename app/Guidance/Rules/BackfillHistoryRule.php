<?php

namespace App\Guidance\Rules;

use App\Guidance\Cadence;
use App\Guidance\GuidanceRule;
use App\Guidance\Nudge;
use App\Models\Budget;
use App\Models\Category;
use App\Models\TrackingEntry;
use App\Models\User;
use App\Support\TrackingCoverage;
use App\Support\UserClock;

/**
 * The app compares years, and a new account has none to compare.
 *
 * Biggest Movers returns nothing at all until two consecutive years hold
 * tracking, the savings-rate chart is a single column rather than a trend, and
 * the report's per-category gray ramp is dimensioned for six years back. A user
 * who fills in one month and meets five cards saying "appears once…" concludes
 * the app is not worth their time, which is the loss this rule exists to prevent.
 *
 * The gates matter more than the copy. Asking a two-day-old account to type
 * three years of history is the fastest way to lose it, so this stays silent
 * until the user has a reason to believe the work will pay off — and stops the
 * moment they have enough history for the comparisons to appear.
 */
class BackfillHistoryRule extends GuidanceRule
{
    /**
     * Months of the current year that must be tracked before this speaks. Three
     * rather than one: the ask is an investment, and it should follow evidence
     * that the app has become a habit rather than precede it.
     */
    private const ESTABLISHED_MONTHS = 3;

    /**
     * Prior tracked years at which this has nothing left to ask for. Two is not
     * a round number — it is where BudgetReportService::topMovers() stops
     * returning an empty collection and the savings rate becomes a trend.
     */
    private const ENOUGH_YEARS = 2;

    public function key(): string
    {
        return 'backfill-history';
    }

    public function label(): string
    {
        return 'Add past years';
    }

    public function helpKey(): ?string
    {
        return 'backfill-past-years';
    }

    public function description(): string
    {
        return 'Whether there are past years worth filling in, so the report has something to compare against.';
    }

    public function priority(): int
    {
        return 45;
    }

    public function cadence(): Cadence
    {
        return Cadence::Annually;
    }

    /**
     * Ninety days, RevisitSavingsGoalRule's precedent for a slow ask. Thirty
     * would put this back in front of someone who has just decided they do not
     * have the figures to hand, which is not new information a month later.
     */
    public function snoozeDays(): int
    {
        return 90;
    }

    /**
     * All three gates, and the reason this rule was the worst offender for the
     * state they used to collapse into: two of them hold on the exact account —
     * new, empty, nothing tracked — that was being told this was *all clear*.
     *
     * Ordered cheapest-first, and the first two are also what keeps this from
     * stacking under the rules that own the first-run moment: there is nothing to
     * compare until there are categories to compare and a budget measuring them.
     */
    public function dormantReason(User $user): ?string
    {
        $current = (int) UserClock::today()->year;

        if (Category::forUser()->doesntExist()) {
            return 'once you have categories';
        }

        if (! Budget::forUser()->where('year', $current)->exists()) {
            return "once {$current} has a budget";
        }

        if (TrackingCoverage::forYear($current)['months'] < self::ESTABLISHED_MONTHS) {
            return 'once three months of this year are tracked';
        }

        return null;
    }

    public function evaluate(User $user): ?Nudge
    {
        $current = (int) UserClock::today()->year;

        // The three maturity gates are dormantReason()'s now. What is left is the
        // one null that means the user is genuinely done.
        $priorYears = TrackingEntry::forUser()->where('year', '<', $current)
            ->distinct()->count('year');

        if ($priorYears >= self::ENOUGH_YEARS) {
            return null;
        }

        return new Nudge(
            key: $this->key(),
            // Names what the user gets, not what we want them to do. "Your
            // history is incomplete" is a complaint; this is an offer.
            title: $priorYears === 0
                ? 'Add a past year and the budget report starts comparing'
                : 'One more past year completes the budget comparison',
            body: $priorYears === 0
                ? 'Biggest Movers, the savings-rate trend and the year-by-year totals all need a '
                    .'year to measure against, so they are empty until '.($current - 1).' has '
                    .'something in it. A rough estimate counts — you can refine it later, and '
                    .'typing over an estimated figure replaces it.'
                : 'You have one year of history. A second gives the budget report a trend to draw '
                    .'rather than two points, and Biggest Movers something to rank.',
            ctaLabel: 'Add past years',
            ctaUrl: route('backfill.index'),
            context: ['prior_years' => $priorYears, 'suggested_year' => $current - 1],
        );
    }
}
