<?php

namespace App\Guidance\Rules;

use App\Guidance\Cadence;
use App\Guidance\GuidanceRule;
use App\Guidance\Nudge;
use App\Models\RetirementAccount;
use App\Models\RetirementPlan;
use App\Models\RetirementStrategy;
use App\Models\User;
use App\Services\RetirementProjector;
use App\Support\RetirementAssumptions;
use Illuminate\Support\Collection;
use Illuminate\Support\Number;

/**
 * A saved strategy beats the current course and has never been applied.
 *
 * The retirement planner has no active-strategy pointer, by the same reasoning
 * the debt plans rule gives: a pointer lets the chosen thing and the real
 * records drift apart while the page insists they agree. Applying collapses the
 * difference instead, and `applied_at` is the only record that it happened.
 *
 * The cost of that design is that a strategy can sit in the library indefinitely
 * being better than what the user is actually doing, with nothing saying so —
 * the comparison table shows it, but only to someone already looking at the
 * page. This is the rule that closes that loop.
 *
 * **Materially better, not merely better.** A strategy differing by a few
 * thousand dollars across twenty-five years is noise from a rate typed to one
 * decimal place, and nudging on it would make the rule fire for almost every
 * saved strategy forever. Ten per cent is the bar.
 */
class RetirementStrategyUnappliedRule extends GuidanceRule
{
    /** How much better a strategy has to be before it is worth interrupting for. */
    private const MIN_IMPROVEMENT = 0.10;

    public function __construct(private RetirementProjector $projector) {}

    public function key(): string
    {
        return 'retirement-strategy-unapplied';
    }

    public function label(): string
    {
        return 'A better retirement strategy you have not applied';
    }

    public function description(): string
    {
        return 'A saved retirement strategy that projects materially better than your current course, never applied to your accounts.';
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
        if (RetirementPlan::forUser()->doesntExist()) {
            return 'once you set your retirement situation';
        }

        return RetirementStrategy::forUser()->whereNull('applied_at')->doesntExist()
            ? 'once you save a retirement strategy you have not applied'
            : null;
    }

    public function evaluate(User $user): ?Nudge
    {
        $plan = RetirementPlan::forUser()->first();

        if ($plan === null) {
            return null;
        }

        $accounts = RetirementAccount::forUser()->get();

        if ($accounts->isEmpty()) {
            return null;
        }

        $current = $this->projector->project($plan, $accounts)['projected_total'];

        if ($current <= 0) {
            return null;
        }

        $best = null;
        $bestTotal = 0.0;

        foreach (RetirementStrategy::forUser()->whereNull('applied_at')->get() as $strategy) {
            $months = $this->projector->monthsToRetirement($plan);
            // The strategy's own retirement age sets where it sits on the glide
            // path, matching what the Strategies tab shows for the same row.
            $rate = $strategy->expectedReturn(
                RetirementAssumptions::monthsToAge($plan, $strategy->retirementAge($plan)) / 12,
            );
            $contribution = $strategy->suggestedContribution();

            // A strategy that states nothing changes nothing — the same reason
            // the applier previews empty for one, and the page offers no Apply
            // button rather than one that would do nothing.
            if ($rate === null && $contribution === null && $strategy->retirement_age === null) {
                continue;
            }

            $total = $this->totalUnder($accounts, $rate, $contribution, $months, $plan, $strategy);

            if ($total > $bestTotal) {
                $best = $strategy;
                $bestTotal = $total;
            }
        }

        if ($best === null || $bestTotal < $current * (1 + self::MIN_IMPROVEMENT)) {
            return null;
        }

        $gain = round($bestTotal - $current, 2);

        return new Nudge(
            key: $this->key(),
            title: '"'.$best->name.'" would add '.Number::currency($gain).' to your retirement savings',
            body: 'You saved this strategy but never applied it, so your accounts are still running '
                .'on the old assumptions — it projects '.Number::currency($bestTotal).' against '
                .Number::currency($current).' today. Applying writes its contribution and rate onto '
                .'your real accounts, and shows you every change before it does.',
            ctaLabel: 'Review the strategy',
            ctaUrl: route('retirement.strategies.index'),
            context: [
                'strategy' => $best->name,
                'projected' => round($bestTotal, 2),
                'current' => round($current, 2),
                'gain' => $gain,
            ],
        );
    }

    /**
     * What the accounts reach at retirement under a strategy's assumptions.
     *
     * Uses the projector's own future-value primitive per account rather than
     * the axis, because this needs one scalar and the axis builds a whole
     * horizon of coefficients — the pre-gate convention applied inside the rule
     * as well as ahead of it.
     *
     * @param  Collection<int, RetirementAccount>  $accounts
     */
    private function totalUnder(
        $accounts,
        ?float $rate,
        ?float $contribution,
        int $months,
        RetirementPlan $plan,
        RetirementStrategy $strategy,
    ): float {
        if ($strategy->retirement_age !== null) {
            $months = max(0, ($strategy->retirement_age - $plan->birth_date->age) * 12);
        }

        $currentTotal = (float) $accounts->sum('monthly_contribution');
        $total = 0.0;

        foreach ($accounts as $account) {
            // The contribution is split by the same weights the applier would
            // use, so the figure quoted here is the figure applying produces.
            $share = $contribution === null
                ? (float) $account->monthly_contribution
                : ($currentTotal > 0
                    ? $contribution * (float) $account->monthly_contribution / $currentTotal
                    : $contribution / max(1, $accounts->count()));

            // An unsaved copy carrying the strategy's assumptions, so the
            // projector's own primitive answers rather than a second
            // compounding formula living here. replicate() never touches the
            // stored row, and nothing below saves it.
            $under = $account->replicate();
            $under->monthly_contribution = $share;
            // A strategy with no rate of its own keeps the account's, which may
            // be a stated mix: casting its null rate to 0 would project no growth.
            if ($rate !== null) {
                $under->expected_return_pct = $rate;
            }

            // Net of the retirement tax on a pre-tax account, as the current
            // course's projected_total is: the two are compared, so they have
            // to be stated in the same dollars.
            $total += $this->projector->futureValue($under, $months) * $account->spendableShare($plan);
        }

        return round($total, 2);
    }
}
