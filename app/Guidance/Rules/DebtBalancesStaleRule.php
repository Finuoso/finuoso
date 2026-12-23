<?php

namespace App\Guidance\Rules;

use App\Guidance\Cadence;
use App\Guidance\GuidanceRule;
use App\Guidance\Nudge;
use App\Models\User;
use App\Services\StaleFigureReview;
use App\Support\UserClock;
use Illuminate\Support\Carbon;

/**
 * Debt figures nobody has vouched for in months.
 *
 * Catalog item 1.8, and the ROADMAP entry that surfaced it on 2026-09-01:
 * `balance` and `minimum_payment` are typed by hand and never revisited, so
 * every payoff date, every plan comparison and every "this balance costs you"
 * line is only as good as the last time somebody opened the form. This asks
 * rather than corrects — `RetirementBalancesStaleRule`'s stance, and for the
 * same reason: the app has no way to know a real balance.
 *
 * **Unlinked debts only, and that is the disjointness argument.**
 * `debt-charges-unmodelled` and `debt-charges-drifted` both require an
 * `account_id`; this requires its absence, so the three cannot speak about one
 * debt at once. Per-family suppression is still unbuilt (catalog §0.1), which
 * makes disjointness-by-construction the bar every recent rule in this family
 * has had to meet, and a priority tiebreak would not have met it — priority
 * only decides which nudge the banner carries, while the Next Steps widget and
 * /guidance list several.
 *
 * It is also the honest line rather than a convenient one. For a **linked**
 * debt the app does not need to ask: `Account::owedBalance()` is right there,
 * and the balance review offers it without anybody having to be nudged. The
 * ROADMAP entry named the same asymmetry — an unlinked debt "has nothing
 * playing that role". Note `requiresAccounts()` stays **false**: with Accounts
 * switched off `AccountLinkReleaser` has nulled every `account_id`, so those
 * readers hold nothing but unlinked debts and are exactly who this serves.
 *
 * **The signal is the candidate set, not `max(updated_at)`**, and this is a
 * correction to the catalog's own wording. `RetirementBalancesStaleRule` may
 * use `max` legitimately because those accounts sum into one pot, so the
 * freshest is a fair proxy for "did they sit down with their statements".
 * Debts are independent records each feeding its own payoff date: under `max`,
 * renaming one card yesterday would silence this while four mortgages rot.
 *
 * **Cadence deviates from the F=Hygiene class table, deliberately.** That table
 * says Annually, and every shipped F rule follows it — but those watch figures
 * that move once a year. A three-month question answered annually sleeps
 * through three quarters of the drift it exists to notice. So: Monthly cadence,
 * with a 90-day snooze, which is the question's own window. The two axes are
 * checked independently, so "not now" buys a quarter while a dismissal stands
 * for a month.
 *
 * Four writers move `updated_at` and none of them is a reader confirming a
 * figure: `DebtAccountController::update()` (a rename or an APR edit — though
 * it now also touches deliberately on a no-op save, which is a *true*
 * confirmation), `AccountLinkReleaser` when Accounts is switched off,
 * `DebtPlanApplier::write()` on every debt an applied plan touches, and the
 * close-out. Accepted rather than solved, the trade `RevisitSavingsGoalRule`
 * already made: a dedicated reviewed-at column would be exact and is not worth
 * a migration for a nudge. It is why the copy says *nothing has changed since*
 * rather than *you have not checked since*.
 */
class DebtBalancesStaleRule extends GuidanceRule
{
    public function __construct(private StaleFigureReview $review) {}

    public function key(): string
    {
        return 'debt-balances-stale';
    }

    public function label(): string
    {
        return 'Debt balances not checked lately';
    }

    public function description(): string
    {
        return 'Debts Finuoso cannot read from an account, whose balances nothing has moved in months.';
    }

    public function priority(): int
    {
        return 68;
    }

    public function cadence(): Cadence
    {
        return Cadence::Monthly;
    }

    public function snoozeDays(): int
    {
        return 90;
    }

    public function helpKey(): ?string
    {
        return 'debt-advisor';
    }

    public function dormantReason(User $user): ?string
    {
        return $this->review->debtCandidates()->whereNull('account_id')->doesntExist()
            ? 'once you add a debt Finuoso cannot read from one of your accounts'
            : null;
    }

    public function evaluate(User $user): ?Nudge
    {
        $months = $this->months();
        $stale = $this->review->staleDebtCandidates($months)->get();

        if ($stale->isEmpty()) {
            return null;
        }

        // Oldest first out of staleDebtCandidates(), so the head of the list is
        // the date to quote. Naming the *worst* one is what stops a portfolio
        // where three debts are fine and one is two years old reading as mildly
        // out of date.
        $oldest = Carbon::parse($stale->first()->updated_at);
        $since = UserClock::local($oldest)->format('F Y');
        $count = $stale->count();

        return new Nudge(
            key: $this->key(),
            title: $count > 1
                ? "{$count} debt balances have not moved since {$since}"
                : "Is what you owe on {$stale->first()->name} still right?",
            body: $count > 1
                ? "Nothing has changed on {$count} of your debts since {$since}, and Finuoso cannot "
                    .'see the payments you have made against them. Every payoff date and plan '
                    .'comparison it shows you is built on those figures.'
                : "Nothing has changed on {$stale->first()->name} since {$since}, and Finuoso cannot "
                    .'see the payments you have made against it. Its payoff date is built on that '
                    .'figure.',
            ctaLabel: 'Update your balances',
            ctaUrl: route('balances.index'),
            context: [
                'debt_ids' => $stale->pluck('id')->all(),
                'months' => $months,
                'oldest' => $oldest->toDateString(),
            ],
        );
    }

    private function months(): int
    {
        return (int) config('finuoso.debt.balance_stale_months');
    }
}
