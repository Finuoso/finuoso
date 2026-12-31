<?php

namespace App\Services;

use App\Enums\CashFlow;
use App\Models\Category;
use App\Models\TrackingEntry;
use App\Support\BudgetMonths;
use Illuminate\Support\Collection;

/**
 * Per-cell budget variance for the tracking worksheet: how far a tracked month
 * ran from its share of the year's budget, and in which direction.
 *
 * Budgets are annual (one row per category+year), so a month's target is
 * BudgetByMonth's: a twelfth, except where the line's bills say which months
 * they fall in. Only the *unfavorable* direction colors, per
 * CashFlow::unfavorableWhenOver(); coming in under on an expense is not a
 * problem the grid needs to shout about. The hint carries the cumulative YTD
 * figures too, so a lumpy month (a premium saved as no bill) is explainable rather than
 * a mystery red cell.
 *
 * A *credit* — a month whose tracked amount is negative — is judged not at all;
 * see levelFor(). It still accumulates into $ytd, deliberately, so later months
 * quote a running figure that includes the refund. A year-to-date that can go
 * down is the honest reading of a year with a credit in it.
 */
class BudgetVarianceService
{
    /**
     * @param  Collection<int, Category>  $categories  flat, in any order
     * @param  Collection<string, TrackingEntry>  $entries  keyed "{categoryId}_{month}"
     * @return array<string, array{level: string, hint: string}> keyed "{categoryId}_{month}"
     */
    public function cellStates(Collection $categories, Collection $entries, BudgetMonths $budgets): array
    {
        $warnPct = (float) config('finuoso.budget_variance.warn_pct', 5);
        $alertPct = (float) config('finuoso.budget_variance.alert_pct', 25);

        $states = [];

        foreach ($categories as $category) {
            $annual = $budgets->annual($category->id);
            // No budget, or a zero one, means there is no target to deviate
            // from — and nothing to divide by.
            if ($annual === 0.0) {
                continue;
            }

            $ytd = 0.0;
            $ytdTarget = 0.0;

            for ($month = 1; $month <= 12; $month++) {
                $monthly = $budgets->month($category->id, $month);
                $ytdTarget += $monthly;

                $entry = $entries[$category->id.'_'.$month] ?? null;
                // A blank cell means "not tracked yet", not "spent nothing" —
                // without this every future month of the year would light up.
                if ($entry === null) {
                    continue;
                }

                $amount = (float) $entry->amount;
                $ytd += $amount;

                $delta = $amount - $monthly;
                $level = $this->levelFor($monthly, $amount, $category->cash_flow, $warnPct, $alertPct);

                if ($level === null) {
                    continue;
                }

                $states[$category->id.'_'.$month] = [
                    'level' => $level,
                    'hint' => $this->hint($monthly, $delta, $ytd, $ytdTarget),
                ];
            }
        }

        return $states;
    }

    /**
     * The same warn/alert judgment as cellStates(), applied to a whole prior
     * year rather than one tracked month against its monthly share — the budget
     * planner's Previous Year column, comparing that year's full budget to what
     * was actually tracked against it. No monthly proration to undo here: both
     * figures already are the annual totals cellStates() only sees one slice of.
     */
    public function annualLevel(float $budget, float $actual, CashFlow $flow): ?string
    {
        // No budget, or a zero one, means there is no target to deviate from —
        // and nothing to divide by. Same guard cellStates() applies per category.
        if ($budget === 0.0) {
            return null;
        }

        $warnPct = (float) config('finuoso.budget_variance.warn_pct', 5);
        $alertPct = (float) config('finuoso.budget_variance.alert_pct', 25);

        return $this->levelFor($budget, $actual, $flow, $warnPct, $alertPct);
    }

    private function levelFor(float $target, float $actual, CashFlow $flow, float $warnPct, float $alertPct): ?string
    {
        // A negative actual is a *credit* — a refund, a reversal, a double charge
        // put right — not a deviation from a target, and the percentage below
        // cannot speak about it: once actual and target sit on opposite sides of
        // zero, abs($delta)/$target measures the crossing rather than any
        // overrun. Left unguarded it inverted by cash flow, which is the tell
        // that it was never measuring the intended thing — on Income and
        // Transfer (unfavorableWhenOver() false) every credit was unfavorable and
        // blew straight past alert_pct, painting a red cell at a meaningless
        // percentage, while on Expense it silently never tinted at all.
        //
        // So a credit is excluded exactly as a missing cell is in cellStates():
        // a blank month is "not tracked yet", not "spent nothing". That is also
        // what leaves the cell background uncontested for the .credit tint.
        //
        // Rounded before its sign is read, the convention _grid.blade.php, the
        // tracking-delta component and tracking-totals.js all state.
        if (round($actual, 2) < 0) {
            return null;
        }

        $delta = $actual - $target;
        $unfavorable = $flow->unfavorableWhenOver() ? $delta > 0 : $delta < 0;
        if (! $unfavorable) {
            return null;
        }

        // A month with none of the line's budget in it has nothing to take a
        // share of, and anything there is all of it over.
        if (round($target, 2) === 0.0) {
            return 'alert';
        }

        $pct = abs($delta) / $target * 100;

        return match (true) {
            $pct >= $alertPct => 'alert',
            $pct >= $warnPct => 'warn',
            default => null,
        };
    }

    private function hint(float $monthly, float $delta, float $ytd, float $ytdTarget): string
    {
        return sprintf(
            "Budget/mo: %s · %s%s\nYTD: %s of %s",
            number_format($monthly, 2),
            $delta > 0 ? '+' : '−',
            round($monthly, 2) === 0.0
                ? number_format(abs($delta), 2)
                : number_format(abs($delta) / $monthly * 100, 0).'%',
            number_format($ytd, 2),
            number_format($ytdTarget, 2),
        );
    }
}
