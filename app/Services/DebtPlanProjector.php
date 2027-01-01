<?php

namespace App\Services;

use App\DebtPlanning\ActionRegistry;
use App\DebtPlanning\PlanContext;
use App\Enums\PayoffStrategy;
use App\Models\DebtAccount;
use App\Models\DebtPlan;
use App\Models\DebtPlanSetting;
use App\Support\UserClock;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Projects a named payoff plan: applies its actions to a copy of the user's
 * debts, then runs the ordinary simulation over the result.
 *
 * The split is deliberate. DebtPayoffCalculator knows nothing about plans and
 * keeps its own hand-checked arithmetic and its thirty unit tests; everything
 * hypothetical — the transfer, the fee, the lump sum — happens here, before it
 * is handed a debt collection that looks exactly like a real one. That is what
 * lets a plan be compared against the user's actual position for free: the
 * baseline is this same method with no plan at all.
 *
 * A null plan is the **"Current course" baseline** — today's debts, today's
 * settings, changing nothing. It is a real answer and is rendered as a
 * selectable row, but it is never synthesized into the plan list, which stays a
 * list of stored rows (the no-coverage-baseline rule the insurance planner
 * follows).
 *
 * Fees are carried separately from interest all the way to the top, because a
 * one-time transfer fee never appears in a payment schedule and a total cost
 * that quietly omitted it would flatter every offer this feature exists to
 * question.
 */
class DebtPlanProjector
{
    /** Slot 1 belongs to the baseline; plans take 2…8, the palette's limit. */
    private const MAX_SLOT = 8;

    public function __construct(
        private DebtPayoffCalculator $calculator,
        private ActionRegistry $actions,
    ) {}

    /**
     * @param  Collection<int, DebtAccount>  $debts
     */
    public function project(
        ?DebtPlan $plan,
        Collection $debts,
        DebtPlanSetting $settings,
        ?Carbon $today = null,
    ): array {
        $today ??= UserClock::today();

        [$derived, $fees] = $this->applyActions($plan, $debts, $today);

        $rollover = $plan !== null ? (bool) $plan->rollover : (bool) $settings->rollover;
        $minApr = $plan !== null ? (float) $plan->min_cascade_apr : (float) $settings->min_cascade_apr;

        $result = $this->calculator->simulate(
            $derived,
            // Every projection runs avalanche — highest rate first, which is the
            // cheapest order. Asking the reader to pick avalanche or snowball
            // put an optimization question in front of them before they had seen
            // a single number, and the answer was always the same one. The
            // stored strategy columns survive so DebtPlanApplier's transplant
            // keeps its shape, but nothing reads them to project any more; the
            // two orders are still compared, as *advice*, at the foot of the
            // Debts tab through strategies() below — and because this is that
            // comparison's avalanche run, the Overview's one-line pointer reads
            // this result's `focus`: month one's ranking, which is where the
            // extra goes. Not `payoffs`, which is the order the debts finish in.
            PayoffStrategy::Avalanche->value,
            $plan !== null ? (float) $plan->extra_payment : (float) $settings->extra_payment,
            $today,
            $rollover,
            // The APR gate rides on the rollover cascade and is inert without it
            $rollover ? $minApr : 0,
            // The baseline has a pool of its own now, so applying a plan can
            // hand its monthly figure over intact — and a plan that named no
            // amount of its own follows that same course rather than dropping
            // to bare minimums, which is what a blank field used to mean by
            // accident. DebtPlan::effectivePool() owns that resolution.
            $plan !== null ? $plan->effectivePool($settings) : $settings->pool(),
            $settings->highInterestApr(),
        );

        $risks = $this->deferredRisks($derived, $result, $today);
        $totalCost = $result['never_pays_off']
            ? null
            : round($result['total_interest'] + $fees, 2);

        return [
            'plan_id' => $plan?->id,
            'name' => $plan?->name ?? 'Current course',
            'is_baseline' => $plan === null,
            'strategy' => ($plan?->strategy ?? $settings->strategy)->value,
            'never_pays_off' => $result['never_pays_off'],
            'monthly_increase_needed' => $result['monthly_increase_needed'],
            // The second lever out of a plan that never converges. Carried
            // beside the first because a screen offering only "pay more" to
            // somebody whose problem is what they keep charging is naming the
            // harder half of the fix.
            'charge_reduction_needed' => $result['charge_reduction_needed'],
            'months' => $result['months'],
            'debt_free_date' => $result['debt_free_date'],
            'held_balance' => $result['held_balance'],
            'total_interest' => $result['total_interest'],
            // Deliberately outside total_cost, exactly as fees are outside
            // total_interest: new spending is neither interest nor a fee, and
            // folding it in would make "what this plan costs" mean one thing
            // for a modeled card and another for every other debt.
            'total_charged' => $result['total_charged'],
            'fees' => round($fees, 2),
            'total_cost' => $totalCost,
            'total_paid' => $result['total_paid'],
            'monthly_total' => $result['monthly_total'],
            // Where that figure came from, so a row can say so. A plan running
            // at the course's amount and one that named the same amount itself
            // are indistinguishable from monthly_total alone, and the whole
            // point of the inheritance is that the reader can tell.
            'pool_inherited' => $plan !== null && $plan->pool() === null,
            'committed_total' => $result['committed_total'],
            'payoffs' => $result['payoffs'],
            'focus' => $result['focus'],
            'extra_to' => $result['extra_to'],
            // What this row does with money past the required payments, and the
            // part of the monthly amount that leaves unspent from month one.
            'scope' => $plan !== null ? $plan->scope() : $settings->scope(),
            'gate' => $rollover ? $minApr : 0.0,
            'idle_now' => $result['schedule'][0]['idle'] ?? 0.0,
            'high_cleared_date' => $result['high_cleared_date'],
            'high_cleared_month' => $result['high_cleared_month'],
            'schedule' => $result['schedule'],
            'deferred_at_risk' => round(array_sum($risks), 2),
            'deferred_risks' => $risks,
            'promo_left' => $result['promo_left'],
            'from_savings' => $result['from_savings'],
            'kept' => $result['kept'],
            'kept_monthly' => $result['kept_monthly'],
            'only_kept' => $result['only_kept'],
            // The date above leaves loans running, so it is not "debt-free".
            'leaves_loans' => $result['kept'] !== [] && ! $result['only_kept'],
            'debts' => $derived,
        ];
    }

    /**
     * Avalanche against snowball *for one plan* — the question the advisor
     * answered before plans existed, now asked of the debts a plan leaves
     * behind rather than of the raw list. A plan names one strategy, so this
     * is what says whether it named the right one.
     *
     * @param  Collection<int, DebtAccount>  $debts
     */
    public function strategies(
        ?DebtPlan $plan,
        Collection $debts,
        DebtPlanSetting $settings,
        ?Carbon $today = null,
    ): array {
        $today ??= UserClock::today();

        [$derived] = $this->applyActions($plan, $debts, $today);

        $rollover = $plan !== null ? (bool) $plan->rollover : (bool) $settings->rollover;
        $minApr = $plan !== null ? (float) $plan->min_cascade_apr : (float) $settings->min_cascade_apr;

        return $this->calculator->compare(
            $derived,
            $plan !== null ? (float) $plan->extra_payment : (float) $settings->extra_payment,
            $today,
            $rollover,
            $rollover ? $minApr : 0,
            $plan !== null ? $plan->effectivePool($settings) : $settings->pool(),
            $settings->highInterestApr(),
        );
    }

    /**
     * The debts a plan actually leaves to be paid — the real ones as its
     * actions have reshaped them. Callers that need to label a schedule or
     * report promo relief want these, never the stored rows.
     *
     * @param  Collection<int, DebtAccount>  $debts
     * @return Collection<int, DebtAccount>
     */
    public function derivedDebts(
        ?DebtPlan $plan,
        Collection $debts,
        ?Carbon $today = null,
        bool $dropPaidOff = true,
    ): Collection {
        return $this->applyActions($plan, $debts, $today ?? UserClock::today(), $dropPaidOff)[0];
    }

    /**
     * What each of a plan's actions says about itself, walked in order over
     * the same collection the projection uses.
     *
     * This exists because the plan card used to call summary() with the
     * *stored* debts for every action, so three $2,000 lump sums on a $2,000
     * card all read "Pay $2,000.00 against X" and the second and third looked
     * as though the engine had ignored them. It never had: applyActions()
     * compounds them, and only the copy was wrong. Narrating against the
     * running collection is the fix, and it is also where an action gets to
     * report what it clamped or spilled.
     *
     * Keyed by action id so a view can look one up without matching on order.
     *
     * @param  Collection<int, DebtAccount>  $debts
     * @return array<int, array{summary: string, notices: list<string>}>
     */
    public function narrate(?DebtPlan $plan, Collection $debts, ?Carbon $today = null): array
    {
        $today ??= UserClock::today();
        $derived = $debts->map(fn (DebtAccount $d) => clone $d)->values();
        $context = $this->context($plan, $today);
        $told = [];

        foreach ($plan?->actions ?? [] as $action) {
            if (! $this->actions->has($action->type)) {
                $told[$action->id] = [
                    'summary' => 'Unknown action — this plan skips it.',
                    'notices' => [],
                    'payments' => null,
                ];

                continue;
            }

            $handler = $this->actions->get($action->type);
            $params = $action->params ?? [];

            // Both asked *before* apply(), so they describe the move against
            // the balances it is about to change rather than the ones it left.
            $told[$action->id] = [
                'summary' => $handler->summary($derived, $params),
                'notices' => $handler->notices($derived, $params, $context),
                'payments' => $handler->payments($derived, $params, $context),
            ];

            $derived = $handler->apply($derived, $params, $context)->values();
        }

        return $told;
    }

    /**
     * Every plan the user owns, plus the baseline they are all measured
     * against. Nothing here is singled out: the comparison table is the
     * answer to "which is better", which is why the pointer that used to mark
     * one row went. A slot assigned from the whole list keeps a plan's color
     * steady as others come and go.
     *
     * @param  Collection<int, DebtPlan>  $plans
     * @param  Collection<int, DebtAccount>  $debts
     */
    public function compare(
        Collection $plans,
        Collection $debts,
        DebtPlanSetting $settings,
        ?Carbon $today = null,
    ): array {
        $today ??= UserClock::today();

        $baseline = $this->project(null, $debts, $settings, $today);
        $baseline['slot'] = 1;

        $series = [];
        foreach ($plans->values() as $index => $plan) {
            $projection = $this->project($plan, $debts, $settings, $today);
            $projection['slot'] = $index + 2 <= self::MAX_SLOT ? $index + 2 : null;
            $monthsSaved = $this->delta($baseline['months'], $projection['months']);
            // Months are whole; only money keeps its cents
            $projection['months_saved'] = $monthsSaved === null ? null : (int) $monthsSaved;
            $projection['saved'] = $this->delta($baseline['total_cost'], $projection['total_cost']);

            $series[] = $projection;
        }

        return [
            'baseline' => $baseline,
            'plans' => $series,
        ];
    }

    /**
     * Clone the debts, run the plan's actions over the copy, and total the
     * one-time fees. Cloning matters: an action mutates balances and rates
     * freely, and none of that may reach the models the request loaded.
     *
     * An unknown action type is skipped rather than fataling — the same
     * degrade-quietly rule the insurance projector's morph-lite links follow,
     * and the reason a retired action class must never be deleted outright.
     *
     * @param  Collection<int, DebtAccount>  $debts
     * @return array{0: Collection<int, DebtAccount>, 1: float}
     */
    private function applyActions(
        ?DebtPlan $plan,
        Collection $debts,
        Carbon $today,
        bool $dropPaidOff = true,
    ): array {
        $derived = $debts->map(fn (DebtAccount $d) => clone $d)->values();
        $context = $this->context($plan, $today);
        $fees = 0.0;

        foreach ($plan?->actions ?? [] as $action) {
            if (! $this->actions->has($action->type)) {
                continue;
            }

            $handler = $this->actions->get($action->type);
            $params = $action->params ?? [];

            // Before apply(): a fee is a percentage of what is about to move
            $fees += $handler->fee($derived, $params);
            $derived = $handler->apply($derived, $params, $context)->values();
        }

        // An action can clear a debt outright; the simulation should not be
        // handed one that is already at or below its target. DebtPlanApplier
        // asks for the unfiltered set, because a debt the plan cleared is
        // precisely the row it has to write a zero onto.
        return [
            $dropPaidOff
                ? $derived->filter(
                    fn (DebtAccount $d) => (float) $d->balance > (float) ($d->balance_target ?? 0),
                )->values()
                : $derived,
            $fees,
        ];
    }

    /**
     * The strategy and date an action runs under. Avalanche, to agree with the
     * order project() simulates in — a spill lands where the following month's
     * cascade would have sent it, so the two must name the same order.
     *
     * Public because App\Enactment\DebtPlanEnactment walks a plan's actions
     * too, and that choice of strategy is load-bearing: a second class
     * constructing its own PlanContext would be a second place deciding where
     * a spilled dollar lands, free to drift from this one.
     */
    public function context(?DebtPlan $plan, Carbon $today): PlanContext
    {
        return new PlanContext($today, PayoffStrategy::Avalanche);
    }

    /**
     * Retroactive interest this projection is exposed to, by debt: each
     * deferred-interest promo it will not clear in time.
     *
     * What the run itself charged, so a card the monthly amount or a savings
     * goal clears by its date is not warned about. A run that never converged
     * may have stopped before the date came, so there the required payments
     * alone answer, except for a card its goal covers.
     *
     * @param  Collection<int, DebtAccount>  $debts
     * @param  array<string, mixed>  $result
     * @return array<int, float>
     */
    private function deferredRisks(Collection $debts, array $result, Carbon $today): array
    {
        if (! $result['never_pays_off'] || $result['deferred_charged'] !== []) {
            return $result['deferred_charged'];
        }

        return $debts->reject(fn (DebtAccount $d) => $d->promoGoal?->covers)
            ->mapWithKeys(fn (DebtAccount $d) => [$d->id => $this->calculator->deferredInterestAtRisk($d, $today)])
            ->filter(fn (float $risk) => $risk > 0)
            ->all();
    }

    /** Improvement over the baseline, or null when either side never finishes. */
    private function delta(int|float|null $baseline, int|float|null $plan): int|float|null
    {
        if ($baseline === null || $plan === null) {
            return null;
        }

        return round($baseline - $plan, 2);
    }
}
