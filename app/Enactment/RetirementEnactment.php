<?php

namespace App\Enactment;

use App\Models\RetirementAccount;
use App\Models\RetirementStrategy;
use App\Support\MarketAssumptions;
use App\Support\PortfolioAllocation;
use Illuminate\Support\Collection;
use Illuminate\Support\Number;

/**
 * What applying a retirement strategy leaves the reader to go and do.
 *
 * Reads the strategy and the accounts directly rather than a diff. There is no
 * action registry on this side — the strategies rule is explicit that there
 * should not be one — so this is a plain class rather than the seam the debt
 * half uses.
 *
 * **The contribution split is passed in rather than derived.** It belongs to
 * RetirementStrategyApplier, which is also this class's only caller, so asking
 * that applier for it would be a dependency cycle; and deriving it a second
 * time here would be a second answer to "what does each account receive", free
 * to disagree with the one actually written a few lines later. The applier
 * computes it once and hands the same array to both.
 *
 * Two of the four things a strategy changes emit nothing, and both omissions are
 * deliberate:
 *
 * - **The retirement age.** Deciding to retire at 67 rather than 65 is a plan,
 *   not an errand. There is nothing to go and do today, and an item that can
 *   never honestly be ticked is worse than no item.
 * - **Milestones.** The milestone rule already says a milestone dated 2040 has
 *   no effect to commit today. They are dated intentions at a different grain,
 *   and putting "sell the house" on a list headed *what to go do now* would be
 *   asking for it now.
 */
class RetirementEnactment
{
    /**
     * @param  Collection<int, RetirementAccount>  $accounts
     * @param  array<int, float>  $targets  Contribution per account id, from the applier.
     * @return list<EnactmentAction>
     */
    public function for(
        RetirementStrategy $strategy,
        Collection $accounts,
        array $targets,
        ?PortfolioAllocation $mix = null,
    ): array {
        return [...$this->contributions($accounts, $targets), ...$this->rebalance($strategy, $accounts, $mix)];
    }

    /**
     * One per account whose monthly contribution moves.
     *
     * **The wording forks on whether the account names a budget category**, and
     * only on that, because it is the one signal the app actually holds. A
     * linked account is funded by a transfer the budget can see, so the errand
     * is to move that transfer. An unlinked one is very often a payroll
     * deduction taken before tax, which never touches the budget at all — the
     * reasoning FundingGap::Unlinked already carries, reused rather than
     * reinvented. It stays a *hint* rather than a claim: the app cannot know,
     * so it says "if".
     *
     * @param  Collection<int, RetirementAccount>  $accounts
     * @param  array<int, float>  $targets
     * @return list<EnactmentAction>
     */
    private function contributions(Collection $accounts, array $targets): array
    {
        $items = [];

        foreach ($targets as $id => $target) {
            $account = $accounts->firstWhere('id', $id);

            if ($account === null || abs((float) $account->monthly_contribution - $target) < 0.005) {
                continue;
            }

            $items[] = new EnactmentAction(
                kind: EnactmentKind::ChangeContribution,
                subject: $account->name,
                title: sprintf(
                    'Change what goes into %s from %s to %s a month.',
                    $account->name,
                    Number::currency((float) $account->monthly_contribution),
                    Number::currency($target),
                ),
                detail: $account->category_id === null
                    ? 'Finuoso is already projecting this account at the new amount. If it comes out '
                        .'of your pay before tax, that is a change to make with payroll.'
                    : 'Finuoso is already projecting this account at the new amount, and your budget '
                        .'expects the transfer to match.',
            );
        }

        return $items;
    }

    /**
     * One item for the whole strategy, whenever applying it states a mix.
     *
     * Stating a mix — a preset's own, or a Custom strategy's stated
     * allocation — is a claim about how the money is *invested*: the mix has
     * moved, which is a real act with a real counterparty. A **bare** Custom
     * rate with no mix is different: that is the reader typing what they
     * believe they already earn, not a stated allocation, so there is nothing
     * to go and change — and `$target` arrives null in exactly that case,
     * which is what the guard below is keyed on rather than the risk profile.
     *
     * **This used to be a question, and it is now a comparison where it can be
     * one.** It was worded as a check because the app could not see an
     * allocation: it knew the return it had started assuming and nothing about
     * the holdings behind it, so naming a move would have been invented
     * precision. Accounts state a stocks/bonds/cash mix now, so when every
     * account this touches has stated one, the item says what to move it from
     * and to. When any of them has not, the old wording stands — the app is
     * back to knowing only what it assumes, and the refusal it made then is the
     * right one still.
     *
     * The target mix arrives resolved rather than being read here, and that is
     * deliberate: a preset's mix now depends on how far the strategy's own
     * retirement age is from today, so resolving it twice would be two chances
     * to pick a different horizon and describe a move the applier does not make.
     * RetirementStrategyApplier works it out once and hands it to both halves.
     *
     * Note the accounts arrive here *before* the applier writes to them, which
     * is what lets the sentence quote the mix being left behind. It is frozen
     * at write time either way, so an item written today keeps its wording when
     * the allocation later changes.
     *
     * One item rather than one per account, unchanged: a rebalance is one act
     * with one counterparty even when it spans three accounts.
     *
     * @param  Collection<int, RetirementAccount>  $accounts
     * @return list<EnactmentAction>
     */
    private function rebalance(
        RetirementStrategy $strategy,
        Collection $accounts,
        ?PortfolioAllocation $target,
    ): array {
        if ($target === null) {
            return [];
        }

        $moved = $accounts->filter(
            fn (RetirementAccount $a) => ! $target->equals($a->mix),
        );

        if ($moved->isEmpty()) {
            return [];
        }

        $subject = $moved->count() === 1
            ? $moved->first()->name
            : 'your retirement accounts';

        $stated = $moved->every(fn (RetirementAccount $a) => $a->mix !== null);

        if (! $stated) {
            return [new EnactmentAction(
                kind: EnactmentKind::Rebalance,
                subject: $strategy->name,
                title: sprintf(
                    'Check %s invested to match %s.',
                    $moved->count() === 1 ? $moved->first()->name.' is' : 'your retirement accounts are',
                    $this->mix($target),
                ),
                detail: sprintf(
                    'Applying %s set every account to a %s mix, which is what a %s portfolio is '
                        .'expected to hold. Finuoso does not know how all of this money is actually '
                        .'invested, so it cannot tell whether that is true yet.',
                    $strategy->name,
                    $this->mix($target),
                    strtolower($strategy->risk_profile->label()),
                ),
            )];
        }

        $from = $moved->map(fn (RetirementAccount $a) => $a->mix->shorthand())->unique();

        return [new EnactmentAction(
            kind: EnactmentKind::Rebalance,
            subject: $strategy->name,
            title: sprintf(
                'Move %s to %s.',
                $subject,
                $this->mix($target),
            ),
            detail: sprintf(
                'Held %s when %s was applied. Every figure on the retirement page is now projected '
                    .'at the %s a %s mix is expected to earn, so until the money is actually moved '
                    .'those figures describe a portfolio you do not hold.',
                $from->count() === 1 ? $from->first() : 'a different mix',
                $strategy->name,
                $this->rate(MarketAssumptions::returnFor($target)),
                strtolower($strategy->risk_profile->label()),
            ),
        )];
    }

    /**
     * "50/50/0 (stocks/bonds/cash)" — the mix with its key, since a bare triple
     * means nothing on its own and this sentence may be read weeks later with
     * no screen around it.
     */
    private function mix(PortfolioAllocation $allocation): string
    {
        return $allocation->shorthand().' stocks/bonds/cash';
    }

    private function rate(float $value): string
    {
        return rtrim(rtrim(number_format($value, 2), '0'), '.').'%';
    }
}
