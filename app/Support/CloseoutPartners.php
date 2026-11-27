<?php

namespace App\Support;

use App\Models\DebtAccount;
use App\Models\SavingsGoal;
use Illuminate\Support\Collection;

/**
 * The records a close-out on one side may name on the other.
 *
 * This is the **fifth contact** between debts and savings goals, and like the
 * other four it is not a link — see the debt–savings contact rule in
 * docs/debt-rules.md. What makes it allowed where a live link is refused is that
 * a close-out is a **moment**: it writes both records once and then neither
 * recomputes from the other, so it owes AccountLinkReleaser no freeze path,
 * because after it runs there is no live value left to release. The refusal in
 * that rule is aimed at a bidirectional link "re-answering a question that stops
 * changing the moment the money moves" — this is that moment, and nothing is
 * asked again afterwards.
 *
 * It lives here rather than on either controller for the reason GoalSeeds does:
 * the rule's real constraint is *"no debt page may read SavingsGoal directly"*,
 * and two pages each reaching into the other's model would break it on one side
 * and duplicate it on the other. One class, both directions, so the ordering and
 * the zero filter cannot diverge either.
 *
 * GoalSeeds is deliberately **not** extended to serve this. Its pairs carry no
 * id on purpose — "the number is captured into the params on click and never
 * read again" — and that id-lessness is a large part of why the lump-sum seam is
 * safe. A close-out needs to write to the record it names, so it needs the id,
 * and that is a different promise; it gets a different method.
 */
final class CloseoutPartners
{
    /**
     * Debts a finishing goal could have paid off.
     *
     * Ordered by rate, which is the order the Debts tab itself uses and the
     * order somebody deciding what to clear would think in. Zero-balance debts
     * are excluded: there is nothing left to pay off, and offering one would
     * invite a close-out that clears nothing.
     *
     * @return list<array{id: int, name: string, amount: float}>
     */
    public static function openDebts(): array
    {
        return DebtAccount::forUser()
            ->open()
            ->orderByDesc('apr_pct')
            ->get()
            ->filter(fn (DebtAccount $debt) => (float) $debt->balance > 0)
            ->map(fn (DebtAccount $debt) => [
                'id' => (int) $debt->id,
                'name' => (string) $debt->name,
                'amount' => round((float) $debt->balance, 2),
            ])
            ->values()
            ->all();
    }

    /**
     * Goals a paid-off debt could have been paid from.
     *
     * Goals holding nothing are filtered out, the GoalSeeds rule — a goal with
     * no balance cannot have paid for anything.
     *
     * @return list<array{id: int, name: string, amount: float}>
     */
    public static function openGoals(): array
    {
        return self::goals()
            ->filter(fn (array $goal) => $goal['amount'] > 0)
            ->values()
            ->all();
    }

    /**
     * Goals a leftover could be moved into.
     *
     * **Manual goals only, and the restriction is not arbitrary**: a linked
     * goal's currentAmount() is a live SUM over its accounts and ignores
     * `current_amount` entirely, so writing the leftover onto one would change a
     * column nothing reads and show the user nothing at all. The honest answer
     * for a linked destination is to move the money in the ledger, which is not
     * something this app does.
     *
     * The closing goal itself is excluded — it is about to stop being a place
     * money can sit.
     *
     * @return list<array{id: int, name: string, amount: float}>
     */
    public static function leftoverDestinations(?SavingsGoal $except = null): array
    {
        return self::goals()
            ->filter(fn (array $goal) => $goal['linked'] === false && $goal['id'] !== $except?->id)
            ->map(fn (array $goal) => ['id' => $goal['id'], 'name' => $goal['name'], 'amount' => $goal['amount']])
            ->values()
            ->all();
    }

    /** @return Collection<int, array{id: int, name: string, amount: float, linked: bool}> */
    private static function goals(): Collection
    {
        return SavingsGoal::forUser()
            ->open()
            ->with('accounts')
            ->ordered()
            ->get()
            ->map(fn (SavingsGoal $goal) => [
                'id' => (int) $goal->id,
                'name' => (string) $goal->name,
                'amount' => round($goal->currentAmount(), 2),
                'linked' => $goal->accounts->isNotEmpty(),
            ]);
    }
}
