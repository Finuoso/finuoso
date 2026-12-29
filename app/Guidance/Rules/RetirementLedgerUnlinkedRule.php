<?php

namespace App\Guidance\Rules;

use App\Guidance\Cadence;
use App\Guidance\GuidanceRule;
use App\Guidance\Nudge;
use App\Models\Account;
use App\Models\RetirementAccount;
use App\Models\User;
use App\Support\UnlinkedInvestments;

/**
 * An investment ledger and a retirement account with no link between them. If
 * they are the same account, net worth counts its money twice (the ledger link
 * rule in docs/retirement-rules.md).
 *
 * It cannot know that they are, so it says what happens *if* they are and never
 * which ones: two holdings can share a balance, and a brokerage account may not
 * be retirement money at all. A ledger the reader has said is not for retirement
 * is never named again. Dismissing the nudge answers for no ledger: it hides the
 * message for the year, or until a ledger it did not name turns up.
 *
 * Disjoint from retirement-unplanned by construction: that one speaks only while
 * there is no retirement account, and this one needs an unlinked one.
 * retirement-balances-stale may speak beside it, about a different question: how
 * old a typed balance is, rather than whether it is counted twice.
 */
class RetirementLedgerUnlinkedRule extends GuidanceRule
{
    public function key(): string
    {
        return 'retirement-ledger-unlinked';
    }

    public function label(): string
    {
        return 'Investment accounts net worth may count twice';
    }

    public function description(): string
    {
        return 'Whether an investment account you track could also be in the retirement planner with no link between the two, so net worth counts it twice.';
    }

    public function helpKey(): ?string
    {
        return 'retirement';
    }

    public function priority(): int
    {
        return 55;
    }

    public function cadence(): Cadence
    {
        return Cadence::Annually;
    }

    public function requiresAccounts(): bool
    {
        return true;
    }

    public function dormantReason(User $user): ?string
    {
        return RetirementAccount::forUser()->doesntExist()
            ? 'once you add a retirement account'
            : null;
    }

    public function evaluate(User $user): ?Nudge
    {
        if (UnlinkedInvestments::retirementAccounts()->isEmpty()) {
            return null;
        }

        $ledgers = UnlinkedInvestments::ledgers();

        if ($ledgers->isEmpty()) {
            return null;
        }

        $one = $ledgers->count() === 1;
        // Named in the body too: /guidance draws the label in place of the title.
        $names = $ledgers->count() > 3
            ? "{$ledgers->count()} of your investment accounts"
            : $ledgers->pluck('name')->join(', ', ' and ');

        return new Nudge(
            key: $this->key(),
            title: $one
                ? "Net worth may count {$ledgers->first()->name} twice"
                : "Net worth may count {$ledgers->count()} investment accounts twice",
            body: 'An account you entered both as an investment account and in the retirement planner '
                .'counts twice in your net worth until you link the two. '
                .$names.($one ? ' is' : ' are').' not linked to a retirement account. On the retirement '
                .'Accounts tab, link '.($one ? 'it if you' : 'any you').' also entered there, or say '
                .'it is not for retirement.',
            ctaLabel: 'Link your accounts',
            ctaUrl: route('retirement.accounts').'#unlinkedInvestments',
            context: [
                'records' => $ledgers->map(fn (Account $ledger) => 'account:'.$ledger->id)->all(),
            ],
        );
    }

    public function rearmsWhen(): ?string
    {
        return 'It comes back sooner if another investment account turns up without a link.';
    }

    /** Back for a ledger the dismissed nudge did not name, debt-unplanned's test. */
    public function rearms(Nudge $nudge, array $answered): bool
    {
        if (! isset($answered['records'])) {
            return false;
        }

        return array_diff($nudge->context['records'], $answered['records']) !== [];
    }
}
