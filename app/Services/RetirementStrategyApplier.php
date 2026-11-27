<?php

namespace App\Services;

use App\Enactment\RetirementEnactment;
use App\Models\EnactmentItem;
use App\Models\RetirementAccount;
use App\Models\RetirementMilestone;
use App\Models\RetirementPlan;
use App\Models\RetirementStrategy;
use App\Retirement\MilestoneRegistry;
use App\Support\MarketAssumptions;
use App\Support\Money;
use App\Support\PortfolioAllocation;
use App\Support\RetirementAssumptions;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Makes a strategy real: its assumptions written onto the actual accounts and
 * the actual situation.
 *
 * This is the mechanism that lets the retirement planner have no active-strategy
 * pointer, exactly as DebtPlanApplier is for the debt advisor. A pointer would
 * let the chosen strategy and the real records drift apart while the page
 * insisted they agreed; applying collapses the difference instead, and the
 * strategy stays live, editable and in the comparison afterwards, marked with
 * applied_at.
 *
 * **One-way, no undo, no snapshot.** The safety is preview(), which is pure and
 * is rendered into a confirm modal listing every field that will change, before
 * anything is written. The same arrangement DebtPlanApplier uses, for the same
 * reason: a stored rollback of a handful of scalars costs more than it saves,
 * and a user who can see the whole change before agreeing to it does not need
 * one.
 *
 * A strategy only writes what it actually states. Every nullable column means
 * "inherit", so a strategy with no retirement age of its own does not move the
 * retirement date, and one with no contribution does not touch the accounts'
 * contributions. This is why preview() can be empty, and why the modal says so
 * rather than offering a button that would do nothing.
 *
 * The one judgment worth naming: a preset risk profile *does* state a return,
 * so applying Moderate writes 6.5% onto every account. That flattens a
 * portfolio holding an aggressive 401(k) beside a conservative bond fund, and
 * it is the honest reading — "I have moved everything to a moderate mix" is
 * what choosing a risk profile and applying it means. It is not silent: every
 * account whose rate changes is one line in the preview.
 *
 * **A Custom strategy's own mix and/or rate get written too**, resolved the
 * same way `RetirementStrategy::expectedReturn()` and `RetirementAxis::courses()`
 * already resolve them (`$strategy->mix ?? risk_profile->allocation(...)`, and a
 * stated rate as the account's override). A preset never has a stored mix or
 * rate of its own — the controller discards anything typed into those columns
 * — so this is additive for Custom and changes nothing for a preset.
 */
class RetirementStrategyApplier
{
    public function __construct(
        private MilestoneRegistry $milestoneTypes,
        private RetirementEnactment $enactment,
        private EnactmentRecorder $recorder,
    ) {}

    /**
     * Every change applying would make, as rows a confirm modal can render.
     *
     * Pure. Reads nothing it does not write and writes nothing at all.
     *
     * @param  Collection<int, RetirementAccount>  $accounts
     * @return array{accounts: list<array<string, string>>, situation: list<array<string, string>>, milestones: list<array{when: string, what: string}>, empty: bool}
     */
    public function preview(RetirementStrategy $strategy, RetirementPlan $plan, Collection $accounts): array
    {
        $situation = [];
        $accountRows = [];

        $age = $strategy->retirement_age;

        if ($age !== null && $age !== (int) $plan->target_retirement_age) {
            $situation[] = [
                'label' => 'Retirement age',
                'from' => (string) $plan->target_retirement_age,
                'to' => (string) $age,
            ];
        }

        foreach ($this->contributionTargets($strategy, $accounts) as $id => $target) {
            $account = $accounts->firstWhere('id', $id);

            if ($account === null || $this->same((float) $account->monthly_contribution, $target)) {
                continue;
            }

            $accountRows[] = [
                'name' => $account->name,
                'kind' => 'Monthly contribution',
                'from' => Money::plain($account->monthly_contribution),
                'to' => Money::plain($target),
            ];
        }

        // A preset states a *mix*, and applying it writes that mix rather than
        // the rate the mix implies. The rate follows from it —
        // RetirementAccount::resolvedReturn() blends the stated allocation once
        // the override is cleared — so the projection lands in the same place
        // it always did, while the account now records what it is supposed to
        // hold instead of only what it is assumed to earn. That is what lets
        // the rebalance follow-up compare rather than ask.
        //
        // A Custom strategy states its own mix and/or its own rate — either
        // answer will do, per validation — so this resolves the strategy's own
        // stored mix first and only falls back to the preset's glide-path mix
        // when it has none, exactly the order expectedReturn() and
        // RetirementAxis::courses() already use.
        $mix = $strategy->mix ?? $this->presetMix($strategy, $plan);
        $rate = $strategy->expected_return_pct !== null ? (float) $strategy->expected_return_pct : null;

        if ($mix !== null || $rate !== null) {
            foreach ($accounts as $account) {
                // What apply() would leave expected_return_pct holding: the
                // strategy's own rate if it states one, else cleared (only
                // reachable here alongside a mix — see the write loop below).
                $writtenRate = $rate;
                $noopMix = $mix === null || $mix->equals($account->mix);
                $noopRate = $account->expected_return_pct === null
                    ? $writtenRate === null
                    : ($writtenRate !== null && $this->same((float) $account->expected_return_pct, $writtenRate));

                if ($noopMix && $noopRate) {
                    continue;
                }

                $toRate = $rate ?? ($mix !== null ? MarketAssumptions::returnFor($mix) : null);

                $accountRows[] = [
                    'name' => $account->name,
                    'kind' => 'How it is invested',
                    'from' => $account->mix?->shorthand() ?? $this->rate($account->resolvedReturn()),
                    'to' => $mix !== null
                        ? $mix->shorthand().' — '.$this->rate($toRate)
                        : $this->rate($toRate),
                ];
            }
        }

        $milestones = $this->milestoneRows($strategy, $accounts);

        return [
            'accounts' => $accountRows,
            'situation' => $situation,
            'milestones' => $milestones,
            'empty' => $accountRows === [] && $situation === [] && $milestones === [],
        ];
    }

    /**
     * The strategy's own milestones, as the rows the confirm modal lists.
     *
     * @param  Collection<int, RetirementAccount>  $accounts
     * @return list<array{when: string, what: string}>
     */
    private function milestoneRows(RetirementStrategy $strategy, Collection $accounts): array
    {
        if ($strategy->id === null) {
            return [];
        }

        $rows = [];

        foreach ($strategy->milestones as $milestone) {
            if (! $this->milestoneTypes->has((string) $milestone->type)) {
                continue;
            }

            $rows[] = [
                'when' => $milestone->whenLabel(),
                'what' => $this->milestoneTypes
                    ->get((string) $milestone->type)
                    ->summary($accounts, (array) ($milestone->params ?? [])),
            ];
        }

        return $rows;
    }

    /**
     * Write the strategy onto the records, in one transaction.
     *
     * @param  Collection<int, RetirementAccount>  $accounts
     */
    public function apply(RetirementStrategy $strategy, RetirementPlan $plan, Collection $accounts): void
    {
        // Computed once and handed to both halves: the follow-ups have to name
        // the same per-account figure the loop below writes, and a second
        // derivation would be free to disagree with it.
        $targets = $this->contributionTargets($strategy, $accounts);

        // Translated before that loop overwrites the very contributions and
        // returns each follow-up describes moving away from. Asked after, every
        // account would already match the strategy and the list would come out
        // empty.
        // Resolved once, here, and handed to both the follow-up sentences and
        // the write below — see RetirementEnactment::for() for why it is not
        // read twice. The strategy's own stored mix wins over a preset's, the
        // same order preview() uses, so a Custom strategy's mix is what gets
        // written rather than being silently skipped.
        $mix = $strategy->mix ?? $this->presetMix($strategy, $plan);
        $rate = $strategy->expected_return_pct !== null ? (float) $strategy->expected_return_pct : null;

        $follow = $this->enactment->for($strategy, $accounts, $targets, $mix);

        DB::transaction(function () use ($strategy, $plan, $accounts, $follow, $targets, $mix, $rate) {
            if ($strategy->retirement_age !== null) {
                $plan->target_retirement_age = $strategy->retirement_age;
                $plan->save();
            }

            foreach ($accounts as $account) {
                $dirty = false;

                if (isset($targets[$account->id])) {
                    $account->monthly_contribution = round($targets[$account->id], 2);
                    $dirty = true;
                }

                if ($mix !== null) {
                    $account->allocation = $mix->toArray();
                    $dirty = true;
                }

                // A stated rate is written as the account's override,
                // whichever way it arrived (bare, or beside a mix) — the same
                // precedence RetirementAccount::resolvedReturn() gives a typed
                // rate over a stated mix. Absent one, any *stale* override is
                // cleared alongside a newly written mix; leaving it would let
                // an old typed rate keep winning and the strategy would appear
                // to have been applied while changing nothing.
                if ($rate !== null) {
                    $account->expected_return_pct = $rate;
                    $dirty = true;
                } elseif ($mix !== null) {
                    $account->expected_return_pct = null;
                    $dirty = true;
                }

                if ($dirty) {
                    $account->save();
                }
            }

            $this->adoptMilestones($strategy);

            $applied = now();

            // Frozen at the moment of writing, before adoptMilestones() or
            // anything above has a chance to matter — this is what
            // driftedSinceApplied() compares the strategy's current columns
            // against, and it is why the badge does not flip on a rename: see
            // RetirementStrategy::appliedFields() for exactly what is kept.
            $strategy->forceFill([
                'applied_at' => $applied,
                'applied_snapshot' => $strategy->appliedFields(),
            ])->save();

            // Inside the transaction with the writes it is about, for the
            // reason DebtPlanApplier gives: the records now assert a
            // contribution nobody has arranged, and this is the record of that.
            $this->recorder->record(
                EnactmentItem::SOURCE_RETIREMENT_STRATEGY,
                $strategy->id,
                (string) $strategy->name,
                $follow,
                $applied,
            );
        });
    }

    /**
     * The strategy's milestones become the situation's own.
     *
     * **This is the one place the retirement applier diverges from
     * DebtPlanApplier, and the divergence is the honest one.** A debt plan's
     * actions have to be *written onto the debts* because DebtPayoffCalculator
     * cannot see a plan — and because the write happens at month 0 while the
     * actions stay on the plan, an applied debt plan projects its own moves a
     * second time and carries a caution line saying so.
     *
     * Nothing here needs writing. A milestone dated 2040 has no effect to
     * commit today, and one dated in the past already fires on the first month
     * of every projection. What adopting a strategy means is adopting its
     * *timeline*, so the rows move: strategy_id becomes null and every course —
     * the current one included — inherits them from the situation. There is no
     * double-application to warn about, because after this the strategy sees
     * exactly the same timeline it did before, now by inheritance.
     *
     * A plain update() rather than a save() per row: nothing observes this
     * model, the rows are already the user's own, and re-parenting eight
     * milestones should not be eight queries inside a transaction.
     */
    private function adoptMilestones(RetirementStrategy $strategy): void
    {
        RetirementMilestone::query()
            ->where('user_id', $strategy->user_id)
            ->where('strategy_id', $strategy->id)
            ->update(['strategy_id' => null]);

        $strategy->unsetRelation('milestones');
    }

    /**
     * What each account's monthly contribution becomes, or an empty map when
     * the strategy suggests no contribution at all.
     *
     * Split by what each account already receives, which is the same weighting
     * RetirementProjector::simulate() uses to move the slider — so the figure
     * the chart drew at this contribution is the figure the accounts end up
     * holding. Evenly when nothing is contributed anywhere, since there is no
     * shape to preserve.
     *
     * The last account absorbs the rounding remainder. Splitting $1,000 three
     * ways and saving 333.33 to each loses a cent from the total the user just
     * agreed to, and a contribution that does not add up to what the confirm
     * modal said is the kind of small wrongness nobody reports and everybody
     * notices.
     *
     * @param  Collection<int, RetirementAccount>  $accounts
     * @return array<int, float>
     */
    private function contributionTargets(RetirementStrategy $strategy, Collection $accounts): array
    {
        $total = $strategy->suggestedContribution();

        return $total === null ? [] : $this->spreadContribution($total, $accounts);
    }

    /**
     * One monthly figure split across the accounts by their current weight.
     *
     * Public because the Overview's model commit writes the same
     * split from the slider, with no strategy involved. Both paths have to
     * agree: a figure the chart drew must land on the accounts as that figure,
     * whichever button committed it.
     *
     * @param  Collection<int, RetirementAccount>  $accounts
     * @return array<int, float>
     */
    public function spreadContribution(float $total, Collection $accounts): array
    {
        if ($accounts->isEmpty()) {
            return [];
        }

        $values = $accounts->values();
        $current = (float) $values->sum('monthly_contribution');
        $count = $values->count();

        $targets = [];
        $assigned = 0.0;

        foreach ($values as $i => $account) {
            if ($i === $count - 1) {
                $targets[$account->id] = round($total - $assigned, 2);

                break;
            }

            $share = $current > 0
                ? (float) $account->monthly_contribution / $current
                : 1 / $count;

            $value = round($total * $share, 2);
            $targets[$account->id] = $value;
            $assigned += $value;
        }

        return $targets;
    }

    private function same(float $a, float $b): bool
    {
        return abs($a - $b) < 0.005;
    }

    /**
     * The mix a preset proposes, read at the horizon this strategy's own
     * retirement age implies.
     *
     * `retirementAge()` resolves the strategy's override against the situation,
     * so a strategy that retires early is further along the glide path and this
     * writes the safer mix that implies — which is the same answer
     * RetirementAxis::courses() draws its curve from. Resolved before apply()
     * moves the plan's own age, since the strategy's answer does not depend on
     * that write.
     */
    private function presetMix(RetirementStrategy $strategy, RetirementPlan $plan): ?PortfolioAllocation
    {
        return $strategy->risk_profile->allocation(
            RetirementAssumptions::monthsToAge($plan, $strategy->retirementAge($plan)) / 12,
        );
    }

    private function rate(float $value): string
    {
        return rtrim(rtrim(number_format($value, 4, '.', ''), '0'), '.').'%';
    }
}
