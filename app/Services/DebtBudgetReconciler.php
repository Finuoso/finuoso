<?php

namespace App\Services;

use App\Models\DebtAccount;
use App\Models\TrackingEntry;
use App\Support\UserClock;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * What the budget says about the debts, against what the payoff plan assumes.
 *
 * "Extra payment" has always been a number the user invents. If they budget
 * $600 a month for debt and their minimums come to $210, the honest extra is
 * $390 — and until now nothing in the app could say so, even though both halves
 * were already stored. This is the sentence that closes that gap:
 *
 *   You budget $600/mo across your linked debt categories. Minimums total
 *   $210. $390/mo is available as extra.
 *
 * Two things are deliberate. It sums over **distinct** categories, because one
 * "Credit Cards" line routinely pays three cards and counting it once per debt
 * would treble the budget. And the per-debt link is only ever an input to this
 * figure and a label on a row — never a per-debt payment override, which would
 * quietly become a second, competing definition of a minimum.
 *
 * The answer is *this year's* budget spread flat, because budgets are annual
 * and per-year while a payoff runs for years. That makes it a seed to type
 * over rather than a series, exactly as BackfillEstimator's figures are.
 *
 * A second, sharper question lives here too: whether the budgeted amount even
 * covers the linked debts' interest (`'interest'`), which is a fact worth an
 * alert rather than a sentence — see the Overview's interest-coverage warning
 * and the debt-budget-link rule in docs/debt-rules.md.
 */
class DebtBudgetReconciler
{
    /**
     * Below this, a gap between the debt budget and what the plan spends is
     * rounding rather than a decision worth putting in front of anybody.
     *
     * Public and living here because two surfaces ask the same question and
     * must answer it the same way: DebtBudgetSurplusRule (which nudges, and
     * whose CTA lands on the Debts tab) and that tab's "Budgeted for debt" card
     * (which offers the button). A card that hides its button at a threshold
     * the nudge has not reached sends the reader somewhere with nothing to do.
     */
    public const MIN_MEANINGFUL_SURPLUS = 25.0;

    public function __construct(
        private BudgetSummaryService $budgets,
        private DebtPayoffCalculator $calculator,
    ) {}

    /**
     * Null when no debt names a category — there is nothing to reconcile, and
     * a row of zeroes would read as "your budget is empty" rather than "you
     * have not linked anything".
     *
     * @param  Collection<int, DebtAccount>  $debts
     */
    public function forUser(Collection $debts, ?int $year = null, ?Carbon $today = null): ?array
    {
        $today ??= UserClock::today();
        $year ??= $today->year;

        $linked = $debts->filter(fn (DebtAccount $d) => $d->category_id !== null);

        if ($linked->isEmpty()) {
            return null;
        }

        $rows = $this->budgets->ytdComparison($year, $today)->keyBy('category_id');
        $categoryIds = $linked->pluck('category_id')->unique()->values();

        $categories = $categoryIds
            ->map(function (int $id) use ($rows, $linked) {
                $row = $rows->get($id);
                $on = $linked->where('category_id', $id);
                $monthly = round((float) ($row->annual_budget ?? 0) / 12, 2);
                $mins = round($on->sum(fn (DebtAccount $d) => (float) $d->minimum_payment), 2);
                // A line that only pays loans kept to their regular payment has
                // no spare to offer: what it holds past the payment is escrow or
                // the like. Its shortfall still counts.
                $beyond = $on->every(fn (DebtAccount $d) => $d->regular_payment_only)
                    ? round(max(0, $monthly - $mins), 2)
                    : 0.0;
                $monthly = round($monthly - $beyond, 2);

                return [
                    'id' => $id,
                    'name' => $row->name ?? $on->first()?->category?->name ?? 'Category',
                    'monthly' => $monthly,
                    'debts' => $on->pluck('name')->values()->all(),
                    // The per-line half of the same two figures the totals
                    // carry, because one "Credit Cards" line paying three cards
                    // is where the totals stop being self-explanatory: the card
                    // that renders this is the only place a reader can see
                    // which line is short and which has room.
                    'minimums' => $mins,
                    'headroom' => round($monthly - $mins, 2),
                    'beyond' => $beyond,
                ];
            })
            ->values();

        $budgeted = round($categories->sum('monthly'), 2);
        $minimums = round($linked->sum(fn (DebtAccount $d) => (float) $d->minimum_payment), 2);
        $tracked = $this->budgets->trackedMonths($year, $today);

        return [
            'year' => $year,
            'categories' => $categories->all(),
            'budgeted' => $budgeted,
            'minimums' => $minimums,
            // The part of both that goes to loans kept to their regular payment,
            // which the monthly amount for debt does not include.
            'kept' => round($linked->where('regular_payment_only', true)->sum(fn (DebtAccount $d) => (float) $d->minimum_payment), 2),
            'surplus' => round(max(0, $budgeted - $minimums), 2),
            // The other side of the surplus's max(0, ...), reported rather than
            // clamped away. A budget that does not even cover the minimums is a
            // *different* state from one with no room left, and piling several
            // debts onto one line is the usual way to reach it — the budget
            // stays put while the minimums add up. Without this the capacity's
            // budgetCeiling() quietly equals `committed` and the green band
            // claims the budget covers payments it does not.
            'shortfall' => round(max(0, $minimums - $budgeted), 2),
            // Whether every debt draws on a linked line. `actual` covers the
            // linked debts only and the course pays them all, so the Debts tab
            // compares the two only when they are about the same debts.
            // Never with a kept loan among them: the course leaves those out.
            'covers_all' => $linked->count() === $debts->count() && ! $linked->contains('regular_payment_only', true),
            // What is really being paid, which is a different question from
            // what was budgeted: an average over the months the reader has
            // *tracked*. Dividing by the calendar's called every untracked
            // month a missed payment, so three months at $406 in December read
            // as $101.50. Null when none of these lines holds an entry, since
            // $0.00 a month would be a claim about payments nobody recorded.
            'actual' => $this->hasEntries($categoryIds, $year, $tracked)
                ? round($categoryIds->sum(fn (int $id) => (float) ($rows->get($id)->actual_ytd ?? 0)) / count($tracked), 2)
                : null,
            // A sharper question than the surplus: is the budgeted amount even
            // enough to outpace what the balances take on, or does spending the
            // whole thing still leave them growing. Scoped to the same linked
            // debts as everything else here.
            //
            // Ongoing charges belong in this figure for the same reason they
            // belong in the calculator's never-pays-off test: a budget that
            // covers the interest and not the spending leaves the balance
            // climbing just the same, and the reader asking "is this enough?"
            // is asking about the balance, not about one of its two inputs.
            'interest' => round(
                $linked->sum(fn (DebtAccount $d) => $this->calculator->currentMonthInterest($d, $today)),
                2,
            ),
            'charges' => round($linked->sum(fn (DebtAccount $d) => $d->monthlyCharge()), 2),
        ];
    }

    /**
     * Whether any linked line was tracked at all in the months averaged over.
     *
     * @param  Collection<int, int>  $categoryIds
     * @param  list<int>  $months
     */
    private function hasEntries(Collection $categoryIds, int $year, array $months): bool
    {
        return $months !== [] && TrackingEntry::forUser()
            ->where('year', $year)
            ->whereIn('month', $months)
            ->whereIn('category_id', $categoryIds)
            ->exists();
    }
}
