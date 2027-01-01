<?php

namespace App\Guidance\Rules;

use App\Guidance\Cadence;
use App\Guidance\GuidanceRule;
use App\Guidance\Nudge;
use App\Models\DebtAccount;
use App\Models\DebtPlan;
use App\Models\DebtPlanSetting;
use App\Models\User;
use App\Services\DebtPlanProjector;
use App\Support\CurrentUser;
use App\Support\PromoGoals;
use Illuminate\Support\Number;

/**
 * A saved plan beats the current course and has never been applied — the debt
 * mirror of RetirementStrategyUnappliedRule.
 *
 * The debt plan library has no active-plan pointer, by the same reasoning the
 * retirement rule gives: a pointer lets the chosen thing and the real debts
 * drift apart while the page insists they agree. Applying (DebtPlanApplier)
 * collapses the difference instead, and `applied_at` is the only record that it
 * happened. The cost is that a plan can sit in the library indefinitely being
 * better than what the user is actually doing, with nothing saying so — the
 * comparison table on the Plans tab shows it, but only to someone already
 * looking. This closes that loop, reusing DebtPlanProjector::compare() rather
 * than a second simulation.
 *
 * **Materially better, not merely better.** Same 10% bar as the retirement
 * rule, for the same reason — a few dollars of difference is rounding noise on
 * a decades-long amortization and would nag on nearly every saved plan
 * forever. The one exception is a plan that turns "never pays off" into "pays
 * off": that is the clearest case there is, and gating it behind a dollar
 * threshold would be wrong.
 */
class DebtPlanUnappliedRule extends GuidanceRule
{
    /** How much better a plan has to be before it is worth interrupting for. */
    private const MIN_IMPROVEMENT = 0.10;

    /** Floor below which a plan's edge is rounding noise, for a near-zero baseline. */
    private const MIN_MEANINGFUL_SAVED = 25.0;

    public function __construct(private DebtPlanProjector $projector) {}

    public function key(): string
    {
        return 'debt-plan-unapplied';
    }

    public function label(): string
    {
        return 'A better debt plan you have not applied';
    }

    public function helpKey(): ?string
    {
        return 'debt-advisor';
    }

    public function description(): string
    {
        return 'A saved debt plan that projects materially better than your current course, never applied to your debts.';
    }

    public function priority(): int
    {
        return 65;
    }

    public function cadence(): Cadence
    {
        return Cadence::Annually;
    }

    public function dormantReason(User $user): ?string
    {
        if (DebtAccount::forUser()->open()->doesntExist()) {
            return 'once you have debts to plan around';
        }

        return DebtPlan::forUser()->whereNull('applied_at')->doesntExist()
            ? 'once you save a debt plan you have not applied'
            : null;
    }

    public function evaluate(User $user): ?Nudge
    {
        $debts = PromoGoals::onto(DebtAccount::forUser()->open()->get());

        if ($debts->isEmpty()) {
            return null;
        }

        $plans = DebtPlan::forUser()->whereNull('applied_at')->with('actions')->get();

        if ($plans->isEmpty()) {
            return null;
        }

        $settings = DebtPlanSetting::forUser()->first()
            ?? new DebtPlanSetting(['user_id' => CurrentUser::id()]);

        $comparison = $this->projector->compare($plans, $debts, $settings);
        $baseline = $comparison['baseline'];

        // A baseline that never pays off makes `saved` meaningless (it is a
        // delta against a null total_cost) — the question in that case is
        // simply which unapplied plan converges at all, cheapest first. A
        // plan clearing that is the clearest case there is and always wins,
        // regardless of dollar figures the ordinary branch below would ask for.
        if ($baseline['never_pays_off']) {
            $rescues = collect($comparison['plans'])
                ->filter(fn (array $p) => ! $p['never_pays_off'])
                ->sortBy('total_cost');

            $best = $rescues->first();
        } else {
            $best = null;
            $bestSaved = 0.0;

            foreach ($comparison['plans'] as $projection) {
                if ($projection['saved'] === null || $projection['never_pays_off']) {
                    continue;
                }

                $clearsThreshold = $baseline['total_cost'] > 0
                    ? $projection['saved'] >= $baseline['total_cost'] * self::MIN_IMPROVEMENT
                    : $projection['saved'] >= self::MIN_MEANINGFUL_SAVED
                        && (int) $projection['months_saved'] >= 1;

                if (! $clearsThreshold) {
                    continue;
                }

                if ($best === null || $projection['saved'] > $bestSaved) {
                    $best = $projection;
                    $bestSaved = $projection['saved'];
                }
            }
        }

        if ($best === null) {
            return null;
        }

        $bestSaved = $best['saved'] ?? 0.0;

        $plan = $plans->firstWhere('id', $best['plan_id']);
        $monthsSaved = $best['months_saved'];

        if ($baseline['never_pays_off'] && ! $best['never_pays_off']) {
            $title = '"'.$plan->name.'" pays your debts off — your current course never does';
        } else {
            $monthsClause = $monthsSaved !== null && $monthsSaved > 0
                ? ' and clear them '.$monthsSaved.' month'.($monthsSaved === 1 ? '' : 's').' sooner'
                : '';
            $title = '"'.$plan->name.'" would save '.Number::currency($bestSaved).' on your debts'.$monthsClause;
        }

        return new Nudge(
            key: $this->key(),
            title: $title,
            body: 'You saved this plan but never applied it, so your debts are still running on your '
                .'current course\'s settings. Applying writes its payments onto your real debts, and '
                .'shows you every change before it does.',
            ctaLabel: 'Review the plan',
            ctaUrl: route('debt-plans.index'),
            context: [
                'plan' => $plan->name,
                'current_cost' => $baseline['total_cost'],
                'plan_cost' => $best['total_cost'],
                'saved' => round($bestSaved, 2),
                'months_saved' => $monthsSaved,
            ],
        );
    }
}
