<?php

namespace App\Http\Controllers\Concerns;

use App\Models\RetirementAccount;
use App\Models\RetirementMilestone;
use App\Models\RetirementPlan;
use App\Models\RetirementStrategy;
use App\Retirement\MilestoneContext;
use App\Retirement\MilestoneRegistry;
use App\Services\PaymentCapacityService;
use App\Services\RetirementAxis;
use App\Services\RetirementBudgetReconciler;
use App\Services\RetirementProjector;
use App\Support\CurrentUser;
use App\Support\RetirementAssumptions;
use App\Support\UserClock;
use Illuminate\Support\Collection;

/**
 * The payload every retirement tab needs: the situation, the accounts, the
 * strategy library, and — where there is anything to draw — the axis and what
 * the budget can fund.
 *
 * Fetched once per request, the same arrangement BuildsDebtContext and
 * BuildsInsuranceContext use. The tab strip alone reads $accounts on every one
 * of the three pages (it gates the Strategies tab on them), so even the pages
 * that do not project still need the collection.
 *
 * The situation is nullable and every view guards on it. A user who has never
 * opened this page has no retirement_plans row, and the category-onboarding
 * rule's first-run experience applies here too: nothing is seeded, so no plan
 * is the normal opening state rather than an edge case.
 */
trait BuildsRetirementContext
{
    protected function retirementContext(RetirementProjector $projector, RetirementAxis $axis): array
    {
        $plan = RetirementPlan::forUser()->first();
        // The category is eager-loaded because both the Accounts tab's rows and
        // the reconciler's per-line names reach for it — a query apiece
        // otherwise, and the reconciler falls back to it when a linked category
        // carries no budget row at all.
        $accounts = RetirementAccount::forUser()->with('category')->orderBy('name')->get();
        // Eager-loaded because RetirementStrategyApplier::preview() asks each
        // strategy for its own milestones, and the Strategies tab builds a
        // preview per card — a query apiece otherwise.
        $strategies = RetirementStrategy::forUser()->with('milestones')->orderBy('name')->get();

        // Every milestone the user owns, in one query, split by the views and
        // by the axis on `strategy_id`. Fetching per strategy would be a query
        // per card, and the axis needs the situational ones N times over
        // anyway — every course inherits them.
        $milestones = RetirementMilestone::forUser()
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        // Situational milestones only — the same set every course inherits and
        // the axis already feeds the current-course series. Passing them is
        // what keeps the Outlook badge agreeing with the curve underneath it: a
        // pension starting at 67 changes whether the money lasts, so a badge
        // that could not see it would judge a different plan than the one drawn.
        $projection = $plan
            ? $projector->project(
                $plan,
                $accounts,
                null,
                $milestones->filter(fn ($m) => $m->strategy_id === null)->values(),
            )
            : null;

        // The axis needs a birth date to know where retirement falls, so it
        // waits on the situation exactly as the projection does. Accounts may
        // be empty — a curve of zero is still a truthful drawing of "nothing
        // is invested", and it is the one that makes the point.
        $capacity = $plan
            ? app(PaymentCapacityService::class)->forContributions($accounts)
            : null;

        // The same reconciliation the capacity is built from, carried through
        // so the axis can state it in words under the slider. Asked once here
        // rather than twice, and it answers null the moment nothing is linked.
        $reconciliation = app(RetirementBudgetReconciler::class)->forUser($accounts);

        $curve = $plan ? $axis->build($plan, $accounts, $strategies, $capacity, $milestones) : null;

        return [
            'plan' => $plan,
            'accounts' => $accounts,
            'strategies' => $strategies,
            'milestones' => $milestones,
            // The registry drives the Kind picker and every card's copy, so no
            // view or JS module carries a second list of the milestone kinds.
            'milestoneTypes' => app(MilestoneRegistry::class)->available(),
            'milestoneNarration' => $plan
                ? $this->narrateMilestones($milestones, $plan, $accounts, $strategies, $projector)
                : [],
            'projection' => $projection,
            'capacity' => $capacity,
            'reconciliation' => $reconciliation,
            'stage' => $plan ? $projector->lifeStage($plan) : null,
            'curve' => $curve,
            // Every course evaluated at where the two sliders actually sit, so
            // the cards and tables render real figures server-side. The browser
            // recomposes the same expression as the sliders move; this is the
            // no-flash half of the same arrangement the view-preference rule
            // uses — the page is correct before any module runs.
            'composed' => $curve === null ? [] : $this->composeAll($axis, $curve),
        ];
    }

    /**
     * Each milestone described, and told where what it says differs from what
     * it does.
     *
     * Keyed by id so a card reads its own rows out of one map. Unlike the debt
     * side's narrate() this needs no running walk over the accounts: a
     * milestone states percentages, rates and dated sums, which mean the same
     * thing wherever in the plan they land, so the stored accounts are enough.
     * That is a direct dividend of reallocation being a percentage — the
     * decision the affine-basis rule forced — since three stacked dollar
     * figures would have had the same "all three read alike" problem the
     * action-narration rule exists to fix.
     *
     * Notices are asked against the course the milestone actually belongs to:
     * whether a shift lands after retirement depends on when *that* course
     * retires, and asking the situation's own date would mislabel a milestone
     * on a strategy that retires five years earlier.
     *
     * @param  Collection<int, RetirementMilestone>  $milestones
     * @param  Collection<int, RetirementAccount>  $accounts
     * @return array<int, array{summary: string, notices: list<string>}>
     */
    private function narrateMilestones(
        Collection $milestones,
        RetirementPlan $plan,
        Collection $accounts,
        Collection $strategies,
        RetirementProjector $projector,
    ): array {
        if ($milestones->isEmpty()) {
            return [];
        }

        $today = UserClock::today();
        $registry = app(MilestoneRegistry::class);
        $horizon = $projector->monthsToDeath($plan, $today);
        $blended = $projector->blendedReturn($accounts);
        $currentMonths = $projector->monthsToRetirement($plan, $today);

        $situation = RetirementAssumptions::forCurrentCourse($plan, $currentMonths, $horizon, $blended);

        $narration = [];

        foreach ($milestones as $milestone) {
            if (! $registry->has((string) $milestone->type)) {
                continue;
            }

            $handler = $registry->get((string) $milestone->type);

            // Read out of the collection the page already fetched rather than
            // through the relation, which would be a query per milestone.
            $strategy = $milestone->strategy_id === null
                ? null
                : $strategies->firstWhere('id', $milestone->strategy_id);

            $assumptions = $strategy === null
                ? $situation
                : RetirementAssumptions::forStrategy(
                    $strategy,
                    $plan,
                    RetirementAssumptions::monthsToAge($plan, $strategy->retirementAge($plan), $today),
                    $horizon,
                    $blended,
                );

            $context = new MilestoneContext($today, $plan, $assumptions);
            $params = (array) ($milestone->params ?? []);

            $narration[(int) $milestone->id] = [
                'summary' => $handler->summary($accounts, $params),
                'unsettled' => $handler->unsettled($params),
                'notices' => $handler->notices($accounts, $params, $context->at(
                    $context->resolveMonth($milestone->anchor, (int) $milestone->anchor_offset),
                )),
            ];
        }

        return $narration;
    }

    /**
     * Each course composed at the contribution and spend the sliders open on.
     *
     * @param  array<string, mixed>  $curve
     * @return array<string, array<string, mixed>>
     */
    private function composeAll(RetirementAxis $axis, array $curve): array
    {
        $contribution = (float) $curve['contribution']['current'];
        $annualSpend = (float) $curve['spend']['current'] * 12;

        $composed = [];

        foreach ($curve['series'] as $series) {
            $composed[$series['key']] = $axis->compose($series, $contribution, $annualSpend);
        }

        return $composed;
    }

    /**
     * A strategy the signed-in user owns, or a 404. Mirrors ownedPlan() on the
     * debt side: route-model binding is scoped by BelongsToUser, and this is
     * the defense-in-depth second ask that every write goes through anyway.
     */
    protected function ownedStrategy(?RetirementStrategy $strategy): ?RetirementStrategy
    {
        if ($strategy !== null && $strategy->user_id !== CurrentUser::id()) {
            abort(404);
        }

        return $strategy;
    }
}
