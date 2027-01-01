<?php

namespace App\Services;

use App\Enums\PaymentTier;
use App\Models\DebtAccount;
use App\Models\RetirementAccount;
use App\Models\SavingsGoal;
use App\Support\BudgetRemaining;
use App\Support\PaymentCapacity;
use App\Support\UserClock;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * "How much could this person actually pay each month?" — assembled from the
 * budget, and living in the budget layer on purpose.
 *
 * The debt advisor is the first consumer, not the owner. The debt-savings
 * contact rule already parked competition for one monthly pool as *a
 * budget-level allocation question that does not belong behind a debt page*,
 * and this is the piece that question is built from: the Debts tab's "use it as
 * your extra payment" button, a future allocation surface and any guidance rule
 * that wants to say "you have $340/mo spare" all want the same four figures.
 *
 * Three decisions worth not undoing:
 *
 * **The reconciler is always asked about the whole portfolio.** It sums budget
 * over distinct categories and minimums over whatever debts it is handed, so
 * handing it one card out of three that share a "Credit Cards" line reports
 * that line's entire budget against one card's minimum — a surplus roughly
 * three times the real one. $scope narrows only the floor.
 *
 * **The two budget tiers are disjoint and legitimately stack, once the untagged
 * minimums are netted out.** The debt categories sit inside Expense, so the
 * reconciler's surplus (budgeted to debt, unspent by minimums) and
 * BudgetRemaining (income budgeted to nothing) are different money. But that
 * only holds for a minimum the budget actually covers. An *untagged* debt's
 * minimum is inside neither, so `committed` counted it and `unallocated`
 * counted it again — and tagging that debt moved it into Expense and silently
 * lowered fundedCeiling() by its own minimum. Same money, different answer, for
 * a labeling change. So every dollar of `committed` is charged to exactly one
 * pool here: min(linked budget, linked minimums) to the debt lines, the
 * remainder to unallocated income. fundedCeiling() then reduces to
 * `BudgetRemaining/12 + linked budget`, which does not care how the minimums
 * are distributed across categories — the invariant PaymentCapacity's docblock
 * states, and the whole reason this netting exists.
 *
 * **The savings read is the same call HighAprVersusSavingsRule makes.** Same
 * query, same rounding, deliberately duplicated rather than approximated,
 * because two screens quoting different totals for "what you have saved" is
 * worse than either figure being imperfect. It needs no Account::visible()
 * gate: SavingsGoal::currentAmount() falls back to the stored current_amount,
 * and AccountLinkReleaser already prevents a goal that draws on a hidden ledger
 * from existing.
 *
 * **And it is now a split, not a total.** Every dollar saved used to weigh the
 * same in tierAt(), so a half-funded emergency fund and a holiday pot $3,000
 * over target were equally available to throw at a debt — the exact instruction
 * the debt-savings contact rule requires be withheld, issued by the arithmetic
 * while the copy beside it hedged. savingsSplit() returns the stock and the
 * part of it past every target; PaymentTier carries the two bands. The line is
 * drawn per goal on the model, so both this service and the guidance rule
 * divide it the same way.
 */
class PaymentCapacityService
{
    public function __construct(
        private DebtBudgetReconciler $reconciler,
        private RetirementBudgetReconciler $retirement,
        private BudgetSummaryService $budgets,
    ) {}

    /**
     * @param  Collection<int, DebtAccount>  $debts  every debt the user holds
     * @param  Collection<int, DebtAccount>|null  $scope  whose minimums are the floor
     */
    public function for(
        Collection $debts,
        ?Collection $scope = null,
        ?int $year = null,
        ?Carbon $today = null,
    ): PaymentCapacity {
        $today ??= UserClock::today();
        $year ??= $today->year;

        // A loan kept to its regular payment is paid on top of the amount being
        // judged. Its payment still comes off the spare income below. A scope is
        // the analyzer's own selection, which it pays down whatever its flag.
        $committed = (float) ($scope ?? $debts->where('regular_payment_only', '!=', true))->sum(fn (DebtAccount $d) => (float) $d->minimum_payment);

        $missing = [];

        $reconciliation = $this->reconciler->forUser($debts, $year, $today);
        $linkedBudget = (float) ($reconciliation['budgeted'] ?? 0);
        $linkedMinimums = (float) ($reconciliation['minimums'] ?? 0);

        // Linked but unbudgeted is *not* a $0 headroom. The reconciler answers
        // as soon as any debt names a category, whether or not that category
        // carries a budget row, so its surplus comes back a confident 0.00 —
        // which is enough to make blind() false and start the whole
        // affordability apparatus asserting that every payment above the
        // minimums is unfunded. That is the failure mode blind() exists to
        // prevent, reachable by tagging a single debt. Null with a reason.
        $debtBudget = $reconciliation === null || $linkedBudget <= 0
            ? null
            : (float) $reconciliation['surplus'];

        if ($reconciliation === null) {
            $missing[PaymentTier::DebtBudget->value] = 'no debt is linked to the budget category that pays it';
        } elseif ($linkedBudget <= 0) {
            $missing[PaymentTier::DebtBudget->value]
                = "the categories your debts are linked to have no {$year} budget";
        }

        $cashFlows = $this->budgets->totalsForYear($year)['cashFlows'];
        $unallocated = BudgetRemaining::budgeted($cashFlows)
            // Whatever the debt lines do not cover is already being paid out of
            // the income the budget assigns to nothing, so it is not spare any
            // more. Asked of the whole portfolio and never of $scope, exactly
            // as the debt-budget tier above is: a narrowed floor must not
            // narrow the netting, or the ceiling starts moving with whichever
            // debt the analyzer happens to be about.
            ? BudgetRemaining::of($cashFlows) / 12
                - $this->uncoveredMinimums($debts, $linkedBudget, $linkedMinimums)
            : null;

        if ($unallocated === null) {
            $missing[PaymentTier::Unallocated->value] = "there is no {$year} budget yet";
        }

        [$savings, $savingsPastTarget] = $this->savingsSplit();

        if ($savings === null) {
            // Written to both savings tiers: with no goals at all, neither pool
            // exists, and missingReason() is asked about whichever tier the
            // caller was hoping to paint.
            $missing[PaymentTier::SavingsPastTarget->value] = 'there are no savings goals to draw on';
            $missing[PaymentTier::SavingsInGoals->value] = 'there are no savings goals to draw on';
        }

        return PaymentCapacity::make(
            $year,
            $committed,
            $debtBudget,
            $unallocated,
            $savings,
            $savingsPastTarget,
            $missing,
            (float) ($reconciliation['shortfall'] ?? 0),
            $reconciliation !== null,
            // Reported so the copy can say what the netting above assumed: that
            // these debts are paid out of income budgeted to nothing. Not
            // presumed paid by some other line, which would overstate the
            // ceiling for a debt that really is in no budget line — see the
            // unlinked-line rule in docs/debt-rules.md.
            $unallocated === null
                ? 0.0
                : (float) $debts->sum(fn (DebtAccount $d) => (float) $d->minimum_payment) - $linkedMinimums,
        );
    }

    /**
     * The part of the portfolio's minimums no debt category pays for, and so
     * the part that is coming out of unallocated income.
     *
     * min(budget, minimums) is what the debt lines actually cover: a line
     * budgeted above its debts' minimums covers all of them and the excess is
     * the debtBudget tier, while one budgeted below covers only what it holds
     * and the rest lands here. Everything untagged lands here in full.
     *
     * @param  Collection<int, DebtAccount>  $debts
     */
    private function uncoveredMinimums(Collection $debts, float $linkedBudget, float $linkedMinimums): float
    {
        $all = (float) $debts->sum(fn (DebtAccount $d) => (float) $d->minimum_payment);

        return round(max(0, $all - min($linkedBudget, $linkedMinimums)), 2);
    }

    /**
     * The same question asked of a monthly *contribution* rather than a debt
     * payment — the retirement planner's contribution axis.
     *
     * The second consumer, and the one that pays for this service living in the
     * budget layer rather than behind the debt advisor. Two of the three tiers
     * are literally the same money: unallocated income does not care what it is
     * spent on, and savings is one stock whichever screen draws on it.
     *
     * **`committed` is zero here, and that is the whole shape of the
     * difference.** A debt payment has a contractual floor, so its first band
     * starts at the minimums and `budgetCeiling()` reads
     * `committed + headroom`. Contributing nothing is always available, so this
     * axis starts at zero and the same expression reduces to the budgeted
     * figure itself: the lowest band is *what you have budgeted for
     * retirement*, spanning $0 to that amount.
     *
     * It used to pass the current total contribution as `committed`, which made
     * the lowest band mean "what you already contribute" — a redundant
     * restatement of the axis's own labeled tick — and, far worse, put the
     * contribution inside `fundedCeiling()`. Committing $200 more then reported
     * $200 more affordable headroom, as though deciding to save more created
     * spare income. It does the opposite, which is what the netting below says.
     *
     * **There is deliberately no netting here, and that is the sharpest
     * difference from for().** The debt side subtracts the minimums no category
     * covers, because those are the axis *floor* — paid at every point on it,
     * so charging them to a pool is right. A contribution is not a floor: it is
     * the entire variable the axis chooses, so the part of today's contribution
     * that no budget line covers is money the reader could stop spending by
     * moving the handle down. Subtracting it would charge the same dollars
     * twice — once as a fixed cost and again as the cost of the level the
     * handle is at — and would make the axis's own reach depend on where the
     * reader currently sits, so two visits with an unchanged budget would offer
     * different maxima.
     *
     * So with `B` the budgeted figure, `fundedCeiling()` is simply
     * `B + BudgetRemaining/12`, and two invariants follow. **Committing a
     * bigger contribution does not move it** — both terms are facts about the
     * budget, and what changes is where the handle sits inside the bands, which
     * the tier chip and the readout already say. And **budgeting a contribution
     * does not move it either**: raising the line by a dollar raises `B` by a
     * dollar and lowers BudgetRemaining by the same, since transfers are
     * subtracted there (see App\Support\BudgetRemaining), so the money moves
     * from the pale band to the dark one and the total holds. That second one
     * is the retirement twin of the tagging invariant PaymentCapacity's
     * docblock states.
     *
     * Note what `B` therefore is: `income - everything else`, i.e. the most
     * that could go in at all. It is not lowered by an unlinked account, and
     * that is right — a pre-tax payroll deduction never touches take-home pay,
     * so the budget cannot see it. Null means "the budget does not fund this",
     * not "not filled in yet" — see the migration that adds the column.
     *
     * Note what this deliberately does **not** do: it does not subtract what
     * the debt advisor's current course already spends. Unallocated income is
     * income the budget assigns to nothing, and a budgeted debt payment is
     * already out of it. The overlap is real but softer than a double-count —
     * two screens truthfully report the same spare $340, which is spendable
     * once. Ordering that choice is guidance's job, not this service's; see the
     * shared-capacity rule in docs/retirement-rules.md.
     *
     * For the same reason it does not net out unbudgeted debt minimums the way
     * for() does. That netting exists to keep *the debt axis's* ceiling still
     * while a debt is tagged, and it charges those minimums to a pool this axis
     * has no opinion about. Here they are part of the same softly overlapping
     * "spare $340" the paragraph above already declines to arbitrate, so the two
     * axes can quote different unallocated figures. That is deliberate: on the
     * debt screen the money is going to the debts.
     *
     * @param  Collection<int, RetirementAccount>  $accounts
     */
    public function forContributions(
        Collection $accounts,
        ?int $year = null,
        ?Carbon $today = null,
    ): PaymentCapacity {
        $today ??= UserClock::today();
        $year ??= $today->year;

        $missing = [];

        $reconciliation = $this->retirement->forUser($accounts, $year, $today);
        $budgeted = (float) ($reconciliation['budgeted'] ?? 0);

        // Linked but unbudgeted is *not* a $0 band, exactly as on the debt
        // side: the reconciler answers as soon as any account names a category,
        // budget row or not, so its figure comes back a confident 0.00 — enough
        // to make blind() false and start the affordability apparatus asserting
        // that every contribution above zero is unfunded. Null with a reason.
        $contributionBudget = $reconciliation === null || $budgeted <= 0
            ? null
            : $budgeted;

        if ($reconciliation === null) {
            $missing[PaymentTier::DebtBudget->value]
                = 'no retirement account names the budget line that funds it';
        } elseif ($budgeted <= 0) {
            $missing[PaymentTier::DebtBudget->value]
                = "the categories your accounts are linked to have no {$year} budget";
        }

        $cashFlows = $this->budgets->totalsForYear($year)['cashFlows'];
        $unallocated = BudgetRemaining::budgeted($cashFlows)
            ? BudgetRemaining::of($cashFlows) / 12
            : null;

        if ($unallocated === null) {
            $missing[PaymentTier::Unallocated->value] = "there is no {$year} budget yet";
        }

        [$savings, $savingsPastTarget] = $this->savingsSplit();

        if ($savings === null) {
            // Written to both savings tiers: with no goals at all, neither pool
            // exists, and missingReason() is asked about whichever tier the
            // caller was hoping to paint.
            $missing[PaymentTier::SavingsPastTarget->value] = 'there are no savings goals to draw on';
            $missing[PaymentTier::SavingsInGoals->value] = 'there are no savings goals to draw on';
        }

        return PaymentCapacity::make(
            $year,
            // Not the current contribution: the floor is zero, so the whole of
            // the budgeted figure is headroom above it.
            0.0,
            $contributionBudget,
            $unallocated,
            $savings,
            $savingsPastTarget,
            $missing,
            (float) ($reconciliation['shortfall'] ?? 0),
            $reconciliation !== null,
        );
    }

    /**
     * Total saved across every goal, and how much of that total is past its
     * target. Null — not zero — when the user keeps no goals at all, so the copy
     * can say "nothing here tracks your savings" rather than "you have nothing
     * saved", which is a different and possibly insulting claim.
     *
     * The two figures come off **one** query and one collection, so they cannot
     * be taken from different moments — a linked goal reads a live account
     * balance, and asking twice is asking two questions.
     *
     * The split itself is SavingsGoal's, not this service's: the per-goal
     * arithmetic lives on the model beside currentAmount(), which is what keeps
     * this method a sum rather than a second opinion. That matters more here
     * than anywhere, because HighAprVersusSavingsRule deliberately repeats this
     * *query* and must never repeat this *arithmetic* — two screens quoting
     * different figures for "what is spare" would be worse than either being
     * imperfect, which is the same reason the total was duplicated by call
     * rather than approximated in the first place.
     *
     * @return array{0: ?float, 1: ?float} total, past-target
     */
    private function savingsSplit(): array
    {
        $goals = SavingsGoal::forUser()->open()->with('accounts')->get();

        if ($goals->isEmpty()) {
            return [null, null];
        }

        return [
            round($goals->sum(fn (SavingsGoal $goal) => $goal->currentAmount()), 2),
            round($goals->sum(fn (SavingsGoal $goal) => $goal->pastTargetAmount()), 2),
        ];
    }
}
