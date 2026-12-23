<?php

namespace App\Enactment;

use App\DebtPlanning\ActionRegistry;
use App\Models\DebtAccount;
use App\Models\DebtPlan;
use App\Models\DebtPlanSetting;
use App\Services\DebtPlanProjector;
use App\Support\UserClock;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Number;

/**
 * What applying a debt plan leaves the reader to go and do.
 *
 * Pure: it reads a plan, the debts as they stand and the current course's
 * settings, and returns sentences. It writes nothing and runs no simulation.
 *
 * **Sourced from the plan's actions, not from DebtPlanApplier::preview().**
 * Every diff row the modal shows traces back to an action — apply() writes the
 * projector's own month-0 action walk onto the stored debts and nothing else —
 * so the actions are the complete, non-duplicating source, and they are the
 * only one that knows *why* a balance moved. A row saying a balance fell by
 * $4,000 cannot tell you whether to phone a new issuer or move money from
 * savings; the action can. Reading both would emit each errand twice.
 *
 * The walk mirrors DebtPlanProjector::narrate(): one running clone, each
 * handler asked *before* its own apply(), so an instruction describes the money
 * as it stands at that point in the plan rather than as it was stored. Three
 * $2,000 lump sums at one $2,000 card must not all read alike — that is the
 * action narration rule, and it is the same failure here as on the plan card.
 */
class DebtPlanEnactment
{
    public function __construct(
        private ActionRegistry $actions,
        private DebtPlanProjector $projector,
    ) {}

    /**
     * @param  Collection<int, DebtAccount>  $debts
     * @return list<EnactmentAction>
     */
    public function for(DebtPlan $plan, Collection $debts, DebtPlanSetting $settings, ?Carbon $today = null): array
    {
        $derived = $debts->map(fn (DebtAccount $d) => clone $d)->values();
        $context = $this->projector->context($plan, $today ?? UserClock::today());
        $items = [];

        foreach ($plan->actions ?? [] as $action) {
            // An action type this build does not know contributes nothing,
            // rather than throwing — the degradation rule PlanAction's own
            // docblock sets out. It cannot be narrated either, so the walk
            // simply carries on with the debts untouched.
            if (! $this->actions->has($action->type)) {
                continue;
            }

            $handler = $this->actions->get($action->type);
            $params = $action->params ?? [];

            $items = [...$items, ...$handler->enactment($derived, $params, $context)];

            $derived = $handler->apply($derived, $params, $context)->values();
        }

        return [...$items, ...$this->payment($plan, $settings)];
    }

    /**
     * The one follow-up no action causes: the monthly amount itself.
     *
     * Applying transplants the plan's payment settings onto the current course,
     * and a changed `monthly_pool` is the reader's standing payment — the
     * autopay or transfer that has to actually move for the whole projection to
     * hold. It is also the likeliest of the lot to matter, since every other
     * item here is a one-off and this one repeats every month.
     *
     * The other four settings rows in DebtPlanApplier's diff are deliberately
     * silent: strategy, rollover and the cascade floor are how the app *models*
     * the payoff, and `extra_payment` is folded into what the reader pays
     * rather than being a second instruction. None has a counterparty.
     *
     * @return list<EnactmentAction>
     */
    private function payment(DebtPlan $plan, DebtPlanSetting $settings): array
    {
        $to = $plan->monthly_pool;
        $from = $settings->monthly_pool;

        if ($to === null || (float) $to === (float) $from) {
            return [];
        }

        return [new EnactmentAction(
            kind: EnactmentKind::ChangePayment,
            subject: 'Your monthly payments',
            title: sprintf(
                'Put %s a month towards your debts%s.',
                Number::currency((float) $to),
                // A plan may lower the monthly amount as well as raise it —
                // consolidating at a better rate is the ordinary case — so the
                // direction is read rather than assumed.
                $from === null
                    ? ''
                    : sprintf(
                        ', %s from %s',
                        (float) $to > (float) $from ? 'up' : 'down',
                        Number::currency((float) $from),
                    ),
            ),
            detail: 'Finuoso is projecting every payoff date on this amount going out each month. '
                .'Standing payments and transfers do not change themselves.',
        )];
    }
}
