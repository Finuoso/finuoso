<?php

namespace App\Mcp\Figures;

use App\Models\RetirementAccount;
use App\Models\RetirementMilestone;
use App\Models\RetirementPlan;
use App\Services\RetirementProjector;
use App\Services\RetirementStrategyApplier;
use App\Support\Money;
use App\Support\UserClock;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Support\Collection;

/**
 * The retirement outlook on the current course, restated, and the same
 * question asked at a different contribution or spend.
 *
 * Both go through RetirementProjector::outlook(), the one place the app asks
 * whether the money lasts (docs/retirement-rules.md), with the situation's
 * milestones and none of a strategy's — the RetirementPotDepletesRule reading.
 *
 * **A what-if is computed on unsaved copies.** The plan and its accounts are
 * cloned, the copies are moved, and nothing is ever saved: a contribution is
 * spread across the accounts the way the Overview's commit spreads it
 * (RetirementStrategyApplier::spreadContribution()), so the answer is the one
 * the reader would see by dragging the slider to that figure and saving.
 */
class RetirementFigures
{
    public function __construct(
        private RetirementProjector $projector,
        private RetirementStrategyApplier $applier,
    ) {}

    /** @return array<string, mixed>|null null when the user has no retirement situation */
    public function current(): ?array
    {
        [$plan, $accounts, $milestones] = $this->load();

        return $plan === null ? null : $this->restate($plan, $accounts, $milestones);
    }

    /**
     * @return array{current: array<string, mixed>, what_if: array<string, mixed>}|null
     */
    public function whatIf(?float $monthlyContribution, ?float $spendMonthly): ?array
    {
        [$plan, $accounts, $milestones] = $this->load();

        if ($plan === null) {
            return null;
        }

        $movedPlan = clone $plan;
        if ($spendMonthly !== null) {
            $movedPlan->retirement_spend_monthly = $spendMonthly;
        }

        $movedAccounts = $accounts->map(fn (RetirementAccount $account) => clone $account);
        if ($monthlyContribution !== null && $movedAccounts->isNotEmpty()) {
            $spread = $this->applier->spreadContribution($monthlyContribution, $movedAccounts);
            foreach ($movedAccounts as $account) {
                $account->monthly_contribution = $spread[$account->id];
            }
        }

        return [
            'current' => $this->restate($plan, $accounts, $milestones),
            'what_if' => $this->restate($movedPlan, $movedAccounts, $milestones),
        ];
    }

    /** @return array{0: ?RetirementPlan, 1: Collection<int, RetirementAccount>, 2: Collection<int, RetirementMilestone>} */
    private function load(): array
    {
        return [
            RetirementPlan::forUser()->first(),
            RetirementAccount::forUser()->get(),
            RetirementMilestone::forUser()->whereNull('strategy_id')->get(),
        ];
    }

    /** @return array<string, mixed> */
    private function restate(RetirementPlan $plan, Collection $accounts, Collection $milestones): array
    {
        $today = UserClock::today();
        $outlook = $this->projector->outlook($plan, $accounts, $milestones, $today);
        $money = fn (?float $value) => $value === null ? null : Money::plain($value);

        return [
            'retirement_year' => $this->projector->retirementYear($plan, $today),
            'retirement_age' => (int) $plan->target_retirement_age,
            'life_expectancy' => (int) $plan->life_expectancy,
            'accounts' => $accounts->count(),
            // Added after the tool shipped: how many of them are also ledgers
            // the assistant may see listed as accounts, so it adds neither twice.
            'accounts_linked_to_ledger' => $accounts->whereNotNull('account_id')->count(),
            'monthly_contribution' => Money::plain($outlook->contribution),
            'retirement_spend_monthly' => $money($outlook->annualSpend === null ? null : $outlook->annualSpend / 12),
            'projected_pot' => Money::plain($outlook->projectedPot),
            // Added after the tool shipped: the rate projected_pot is net of.
            'retirement_tax_rate_pct' => Money::plain((float) $plan->retirement_tax_rate_pct),
            'required_pot' => $money($outlook->requiredPot),
            'target' => $money($outlook->target()),
            'has_own_target' => $outlook->hasOwnTarget(),
            'health_score' => $outlook->score(),
            'status' => $outlook->status(),
            'shortfall' => $money($outlook->shortfall()),
            'required_monthly_contribution' => $money($outlook->requiredContribution),
            // Added after the tool shipped: employer match the current
            // contributions leave unpaid, below each account's full-match level.
            'employer_match_monthly' => Money::plain((float) $accounts->sum(fn ($a) => $a->matchOn())),
            'employer_match_unclaimed_monthly' => Money::plain((float) $accounts->sum(fn ($a) => $a->matchUnclaimed())),
            'contribution_gap' => $money($outlook->contributionGap()),
            'sustainable_spend_monthly' => $money($outlook->sustainableSpendMonthly),
            'spend_gap' => $money($outlook->spendGap()),
            'runs_out_in' => $outlook->depletedIndex === null ? null : $today->year + $outlook->depletedIndex,
            'situation_milestones' => $milestones->count(),
        ];
    }

    /**
     * The output schema for one restated outlook, shared by both tools.
     *
     * @return array<string, mixed>
     */
    public static function schema(JsonSchema $schema): array
    {
        return [
            'retirement_year' => $schema->integer(),
            'retirement_age' => $schema->integer(),
            'life_expectancy' => $schema->integer(),
            'accounts' => $schema->integer(),
            'accounts_linked_to_ledger' => $schema->integer()->description('How many of those retirement accounts take their balance from an account ledger the user also keeps. The same money, so never add the two; the balance is the ledger\'s as of the last save here.'),
            'monthly_contribution' => $schema->string(),
            'retirement_spend_monthly' => $schema->string()->nullable()->description('Null when the user has not said what retirement will cost.'),
            'projected_pot' => $schema->string()->description('The pot at retirement after the retirement tax rate on pre-tax accounts: what the accounts are worth once withdrawn.'),
            'retirement_tax_rate_pct' => $schema->string()->description('Effective income tax rate on withdrawals from pre-tax accounts, % (no brackets).'),
            'required_pot' => $schema->string()->nullable(),
            'target' => $schema->string()->nullable(),
            'has_own_target' => $schema->boolean(),
            'health_score' => $schema->integer()->nullable(),
            'status' => $schema->string()->description('on_track, at_risk, off_track or unknown'),
            'shortfall' => $schema->string()->nullable(),
            'required_monthly_contribution' => $schema->string()->nullable()->description('Total monthly contribution that makes the money last, with each employer match worked out from that contribution up to its limit.'),
            'employer_match_monthly' => $schema->string()->description('Employer match paid each month at the current contributions: each account\'s match rate times its contribution, up to its limit.'),
            'employer_match_unclaimed_monthly' => $schema->string()->description('Employer match the current contributions leave unpaid each month; zero when every match is full.'),
            'contribution_gap' => $schema->string()->nullable(),
            'sustainable_spend_monthly' => $schema->string()->nullable(),
            'spend_gap' => $schema->string()->nullable(),
            'runs_out_in' => $schema->integer()->nullable()->description('The year the money runs out, or null when it lasts.'),
            'situation_milestones' => $schema->integer(),
        ];
    }
}
