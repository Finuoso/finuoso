<?php

namespace App\Services;

use App\Enums\InsuranceLineItemLink;
use App\Models\Account;
use App\Models\DebtAccount;
use App\Models\InsuranceLineItem;
use App\Models\RetirementAccount;
use App\Models\SavingsGoal;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Turning the Accounts feature off hides the ledger, but four other features
 * read live values out of it: a savings goal linked to accounts reports their
 * combined balance as "saved so far", an insurance line item linked to an
 * account reports what is owed on it, and a debt or a retirement account linked
 * to an account reports its balance. Left in place, those keep computing from a ledger the
 * user can no longer see or correct — a visible number with an invisible source.
 *
 * So the feature can only be turned off once those links are released: each one is
 * frozen at its current value and detached, becoming an ordinary manual figure the
 * user can edit. Nothing is deleted, and re-enabling Accounts leaves the ledger
 * exactly as it was — only the links are gone.
 *
 * "Its current value" is two answers for a line item, not one: an asset row reads
 * what is in the account, everything else reads what is owed on it. Both come from
 * InsuranceLineItem::accountValue(), the same method the projector calls, so a
 * frozen figure is by construction the one that was on screen a moment earlier.
 */
class AccountLinkReleaser
{
    /**
     * Savings goals whose "saved so far" currently comes from linked accounts.
     *
     * No open() needed, and deliberately none added: finishing a goal detaches
     * its accounts, so a closed goal never satisfies has('accounts'). The debt
     * half below is not so lucky — a closed debt keeps its account_id, which is
     * what lets Reopen restore it, so that one has to say open() out loud or
     * releasing would write a balance back onto a paid-off card.
     */
    public function linkedGoals(): Collection
    {
        return SavingsGoal::forUser()->has('accounts')->with('accounts')->orderBy('name')->get();
    }

    /** Insurance line items whose value currently comes from an account balance. */
    public function linkedLineItems(): Collection
    {
        return InsuranceLineItem::forUser()
            ->where('linked_type', InsuranceLineItemLink::Account)
            ->orderBy('name')
            ->get();
    }

    /** Debts whose balance currently comes from a linked account. */
    public function linkedDebts(): Collection
    {
        return DebtAccount::forUser()->open()->whereNotNull('account_id')->with('account')->orderBy('name')->get();
    }

    /** Retirement accounts whose balance currently comes from a linked account. */
    public function linkedRetirementAccounts(): Collection
    {
        return RetirementAccount::forUser()->whereNotNull('account_id')->with('account')->orderBy('name')->get();
    }

    /**
     * Freeze one goal at what its accounts read today, then drop the links.
     *
     * Public because a second caller arrived: App\Services\CloseoutService does
     * exactly this when a goal is finished, for the same reason this class does
     * it when Accounts is switched off — a goal whose "saved so far" is a live
     * SUM over accounts cannot be given a closing balance while it is still
     * reading one, and a finished goal that went on tracking a live balance
     * would keep re-reporting itself as funded.
     *
     * Promoted rather than copied, the RetirementSpendEstimator::groupSpend()
     * move. The clamp at 0 is the third instance of one rule — Account::deleting
     * is the other — and a negative "saved so far" is meaningless the moment it
     * stops tracking a real balance, however it stopped.
     */
    public function releaseGoal(SavingsGoal $goal): void
    {
        $goal->update(['current_amount' => max(0, $goal->currentAmount())]);
        $goal->accounts()->detach();

        // currentAmount() reads the *loaded* relation and memoizes the SUM over
        // it, so a caller asking again after this would still get the pre-detach
        // figure. SavingsGoal::refresh() reloads the relation and drops the memo
        // with it, which is the whole reason that override exists.
        $goal->refresh();
    }

    public function hasLinks(): bool
    {
        return SavingsGoal::forUser()->has('accounts')->exists()
            || InsuranceLineItem::forUser()->where('linked_type', InsuranceLineItemLink::Account)->exists()
            || DebtAccount::forUser()->open()->whereNotNull('account_id')->exists()
            || RetirementAccount::forUser()->whereNotNull('account_id')->exists();
    }

    /**
     * Freeze every account-derived value at what it reads today, then drop the link.
     *
     * @return array{goals: int, line_items: int, debts: int, retirement_accounts: int} how many of each were released
     */
    public function release(): array
    {
        return DB::transaction(function () {
            $goals = $this->linkedGoals();

            foreach ($goals as $goal) {
                $this->releaseGoal($goal);
            }

            $items = $this->linkedLineItems();
            $accounts = $items->isEmpty()
                ? new Collection
                : Account::forUser()->whereIn('id', $items->pluck('linked_id')->filter())->get();

            foreach ($items as $item) {
                $account = $accounts->firstWhere('id', $item->linked_id);

                // A link that was already broken keeps whatever base amount it had.
                $item->update([
                    'base_amount' => $account === null
                        ? $item->base_amount
                        : $item->accountValue($account),
                    'linked_type' => null,
                    'linked_id' => null,
                ]);
            }

            $debts = $this->linkedDebts();
            foreach ($debts as $debt) {
                // account is already eager-loaded and always present here —
                // whereNotNull('account_id') and the FK's nullOnDelete rule out
                // the "already broken" case the line-item branch above has to
                // guard for.
                //
                // The charge forecast is *dropped* rather than frozen, which is
                // the one place this differs from every other release here. A
                // frozen balance is still a true statement about a moment; a
                // frozen charge is a claim about the future drawn from a ledger
                // the user can no longer see, correct, or even check — and it
                // would go on lengthening every payoff date in the app with no
                // way to find out why. Nothing is lost that the ledger cannot
                // say again: re-enabling Accounts and re-opening the debt
                // re-reads it.
                $debt->update([
                    'balance' => $debt->account->owedBalance(),
                    'account_id' => null,
                    'monthly_charge' => null,
                    'charge_derivation' => null,
                ]);
            }

            $retirement = $this->linkedRetirementAccounts();
            foreach ($retirement as $account) {
                $account->update(['balance' => $account->account->heldBalance(), 'account_id' => null]);
            }

            return [
                'goals' => $goals->count(),
                'line_items' => $items->count(),
                'debts' => $debts->count(),
                'retirement_accounts' => $retirement->count(),
            ];
        });
    }
}
