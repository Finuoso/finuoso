<?php

namespace App\Services;

use App\Models\Asset;
use App\Models\DebtAccount;
use App\Models\SavingsGoal;
use App\Support\UserClock;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;

/**
 * The figures Finuoso holds but cannot observe, and how old each one is.
 *
 * `debt_accounts.balance`, `debt_accounts.minimum_payment` and a manual
 * `savings_goals.current_amount` are all typed by hand and then never revisited.
 * Nothing in the app moves them as payments are made, so every projection built
 * on them is only as good as the last time somebody opened the form. This class
 * is what the balance-review page and its nudge both ask, so the two can never
 * disagree about which records are in question.
 *
 * **A linked debt is no fresher than a manual one, and that is the surprise.**
 * `DebtAccountController` substitutes `$account->owedBalance()` on save, but
 * nothing reads the ledger afterwards — the debt account link rule in
 * docs/debt-rules.md is explicit that the balance is "as fresh as the last save,
 * not continuously live". What a link buys is a trustworthy *suggestion* rather
 * than a live figure, which is exactly how this class uses it.
 *
 * ## This is a co-location, not a sixth debt–savings contact
 *
 * The debt–savings contact rule counts five places where the two features meet,
 * and every one of them is a place where **one side's arithmetic or copy reads
 * the other's data**: a lump sum seeded from a goal's balance, a nudge naming
 * both in one sentence, the capacity service banding on a savings total, a goal
 * target gated on a debt's rate, a close-out writing both because the money
 * moved between them. This class does none of that. It reads each side
 * independently, asks about each independently, and the page writes each
 * independently; no figure here is derived from, compared against, or even
 * adjacent to a figure from the other side.
 *
 * That is the constraint, and it is what keeps the count at five: **no figure on
 * this surface may be computed from, compared against, or named in the same
 * sentence as a figure from the other feature.** The moment it says "your
 * savings could clear this debt" it has become contact six and needs the
 * close-out's justification. Recorded in docs/debt-rules.md as a non-contact so
 * the next reader who greps for `SavingsGoal` gets an answer rather than
 * rediscovering the question.
 *
 * A service rather than a static helper — unlike `CloseoutPartners` it needs the
 * payoff calculator to answer the suggestion, and `PaymentCapacityService` is
 * the precedent for an injectable class that reads across features.
 */
class StaleFigureReview
{
    public function __construct(private DebtPayoffCalculator $calculator) {}

    /**
     * The debts the review page asks about.
     *
     * A debt at or under its `balance_target` is left out. It has stopped
     * moving by the reader's own instruction, and `debt-paid-off` already owns
     * the question of what to do about it — putting it here would invite a
     * review of a number that is finished, and a balance typed under a stored
     * target would break the `lt:balance` invariant the edit form keeps.
     *
     * Oldest first, which is the only order this page wants: it is a worklist,
     * not the Debts tab's ranking by rate.
     */
    public function debtCandidates(): Builder
    {
        return DebtAccount::forUser()
            ->open()
            ->whereRaw('balance > coalesce(balance_target, 0)')
            ->with('account')
            ->orderBy('updated_at');
    }

    /**
     * The narrower set the guidance rule watches: **unlinked debts only**.
     *
     * The page is deliberately wider than the rule, and the seam is the one the
     * registry already uses for this family. `debt-charges-unmodelled` and
     * `debt-charges-drifted` both require `account_id`; this requires its
     * absence, so `debt-balances-stale` is disjoint from them **by
     * construction** rather than by a priority tiebreak — the bar every recent
     * debt rule has had to meet while per-family suppression is unbuilt.
     *
     * It is also the honest line. For a linked debt the app does not need to
     * ask: it can read `owedBalance()` and offer it. The ROADMAP entry that
     * raised all this named the same asymmetry — "an unlinked debt (a mortgage,
     * a personal loan, any card not connected to the ledger) has nothing
     * playing that role".
     *
     * `requiresAccounts()` stays false on the rule for a reason visible here:
     * with Accounts off, `AccountLinkReleaser` has nulled every `account_id`,
     * so those users hold nothing *but* unlinked debts and are precisely the
     * population this must serve.
     */
    public function staleDebtCandidates(int $months, ?Carbon $today = null): Builder
    {
        $today ??= UserClock::today();

        return $this->debtCandidates()
            ->whereNull('account_id')
            ->where('updated_at', '<', $today->copy()->subMonths($months));
    }

    /**
     * Manual savings goals.
     *
     * A linked goal is excluded outright rather than shown read-only:
     * `SavingsGoal::currentAmount()` is a live SUM over its accounts and
     * ignores `current_amount` entirely, so the column is neither stale nor
     * worth confirming — the same filter `CloseoutPartners::leftoverDestinations()`
     * applies, for the same reason.
     */
    public function goalCandidates(): Builder
    {
        return SavingsGoal::forUser()
            ->open()
            ->whereDoesntHave('accounts')
            ->orderBy('updated_at');
    }

    /**
     * The narrower set `goal-balance-stale` watches: manual goals **with a
     * target date** and **no derived target**, untouched for `$months`.
     *
     * The page is wider than the rule here too, and each exclusion hands the
     * goal to a rule that already owns it. An ongoing goal belongs to
     * `revisit-savings-goal`, whose `updated_at` means *target revisited*, which
     * is also why the review never touches an ongoing goal it did not change.
     * A goal with a `target_source` belongs to `goal-target-drifted`, so it never
     * gets two "is this number still right?" nudges. A fully funded goal belongs to `goal-reached`,
     * but that test is cents-exact and lives on the model, so the rule filters
     * it in PHP after this query.
     */
    public function staleGoalCandidates(int $months, ?Carbon $today = null): Builder
    {
        $today ??= UserClock::today();

        return $this->goalCandidates()
            ->whereNotNull('target_date')
            ->whereNull('target_source')
            ->where('updated_at', '<', $today->copy()->subMonths($months));
    }

    /**
     * Every asset, the figure least likely to be fresh: a home's value moves
     * over years and nothing tells Finuoso. Oldest `valued_on` first, the
     * worklist order. Never a suggestion beside it — there is no feed and no
     * rate, so anything offered would be invented (the asset rule in
     * docs/asset-rules.md). Assets are neither debt nor savings, so their
     * presence here leaves the co-location note above untouched.
     */
    public function assetCandidates(): Builder
    {
        return Asset::forUser()->orderBy('valued_on')->orderBy('name');
    }

    /**
     * @return list<array{id: int, name: string, value: float, valuedOn: Carbon}>
     */
    public function assetRows(): array
    {
        return $this->assetCandidates()->get()
            ->map(fn (Asset $asset) => [
                'id' => (int) $asset->id,
                'name' => (string) $asset->name,
                'value' => round((float) $asset->value, 2),
                'valuedOn' => $asset->valued_on,
            ])
            ->values()
            ->all();
    }

    /**
     * One row per debt, with the suggestion the page offers beside it.
     *
     * @return list<array{id: int, name: string, balance: float, minimum: float,
     *     updatedAt: Carbon, linked: ?string, suggestion: ?float, basis: ?string}>
     */
    public function debtRows(?Carbon $today = null): array
    {
        $today ??= UserClock::today();

        return $this->debtCandidates()->get()
            ->map(fn (DebtAccount $debt) => [
                'id' => (int) $debt->id,
                'name' => (string) $debt->name,
                'balance' => round((float) $debt->balance, 2),
                'minimum' => round((float) $debt->minimum_payment, 2),
                'updatedAt' => UserClock::local($debt->updated_at),
                'linked' => $debt->account?->name,
                'suggestion' => $this->suggestion($debt, $today),
                'basis' => $debt->account === null ? 'projected' : 'ledger',
            ])
            ->values()
            ->all();
    }

    /**
     * @return list<array{id: int, name: string, amount: float, updatedAt: Carbon}>
     */
    public function goalRows(): array
    {
        return $this->goalCandidates()->get()
            ->map(fn (SavingsGoal $goal) => [
                'id' => (int) $goal->id,
                'name' => (string) $goal->name,
                'amount' => round((float) $goal->current_amount, 2),
                'updatedAt' => UserClock::local($goal->updated_at),
            ])
            ->values()
            ->all();
    }

    /**
     * What the app can honestly offer for this debt, or null.
     *
     * Two sources and they are different in kind. A **linked** debt is read
     * straight off the ledger, which is a fact. An **unlinked** one is the
     * app's own engine walked forward from the day the figure was last
     * touched — a statement of what its model implies, not an observation, and
     * the page must present it as such.
     *
     * **Whole elapsed months only.** A partial month rounded up would walk one
     * payment too many and suggest a balance lower than the model supports,
     * and understating a debt is the direction of error a debt tool can least
     * afford — `CardChargeObserver`'s complete-months-only reasoning, applied
     * to the other axis. Under a month elapsed there is nothing to say at all.
     *
     * Null too when the walk lands back on the stored figure: a suggestion that
     * repeats what is already in the field is noise beside it.
     */
    private function suggestion(DebtAccount $debt, Carbon $today): ?float
    {
        if ($debt->account !== null) {
            return $debt->account->owedBalance();
        }

        $months = (int) floor(UserClock::day($debt->updated_at)->diffInMonths($today));

        if ($months < 1) {
            return null;
        }

        $walked = $this->calculator->balanceAfterMonths($debt, $debt->updated_at, $months);

        return abs($walked - (float) $debt->balance) < 0.005 ? null : $walked;
    }
}
