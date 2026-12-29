<?php

namespace App\Support;

use App\Models\Account;
use App\Models\RetirementAccount;
use Illuminate\Database\Eloquent\Collection;

/**
 * Investment ledgers and retirement accounts that nothing says are the same
 * account, so net worth counts both. Read by the nudge that says so, the list
 * on the retirement Accounts tab and the write that list posts to, so the three
 * cannot disagree about what is on offer.
 *
 * Two separate lists, never pairs: nothing here may match a ledger to an account
 * by name or amount. See the ledger link rule in docs/retirement-rules.md.
 */
final class UnlinkedInvestments
{
    /**
     * The investment ledgers no retirement account is linked to, less any the
     * reader has said are not for retirement. Closed ones too, since net worth
     * counts what a closed ledger still holds.
     *
     * @return Collection<int, Account>
     */
    public static function ledgers(): Collection
    {
        return Account::visible()->maybeRetirement()->doesntHave('retirementAccount')->orderBy('name')->get();
    }

    /** @return Collection<int, RetirementAccount> */
    public static function retirementAccounts(): Collection
    {
        return RetirementAccount::forUser()->whereNull('account_id')->orderBy('name')->get();
    }
}
