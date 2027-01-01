<?php

namespace App\Guidance\Rules;

use App\Enums\GoalTargetSource;
use App\Enums\IncomePattern;
use App\Guidance\Arrival;
use App\Guidance\Cadence;
use App\Guidance\GuidanceRule;
use App\Guidance\Nudge;
use App\Models\DebtAccount;
use App\Models\SavingsGoal;
use App\Models\Situation;
use App\Models\User;
use App\Services\GoalTargetEstimator;
use App\Support\EmergencyLadder;

/**
 * An emergency fund sized for steady pay by someone whose pay varies.
 *
 * It reads the months the reader chose, never the balance, so it is about the
 * plan rather than progress. It steps aside twice, so one fund never draws two
 * nudges: while a debt at the ladder's rate is open, when a small cushion is the
 * right size on purpose (emergency-cushion and high-apr-vs-savings speak), and
 * while goal-target-drifted has something to say about the same goal.
 */
class EmergencyFundVariableIncomeRule extends GuidanceRule
{
    public function __construct(private GoalTargetEstimator $estimator) {}

    public function key(): string
    {
        return 'emergency-fund-variable-income';
    }

    public function label(): string
    {
        return 'An emergency fund that fits pay that varies';
    }

    public function description(): string
    {
        return 'Whether your emergency fund covers enough months for an income that goes up and down.';
    }

    public function helpKey(): ?string
    {
        return 'savings-goals';
    }

    public function priority(): int
    {
        return 62;
    }

    public function cadence(): Cadence
    {
        return Cadence::Annually;
    }

    public function dormantReason(User $user): ?string
    {
        return Situation::current()->income_pattern !== IncomePattern::Variable
            ? 'once your situation says your income goes up and down'
            : null;
    }

    public function evaluate(User $user): ?Nudge
    {
        if (DebtAccount::forUser()->open()->payingDown()->where('apr_pct', '>=', EmergencyLadder::highRate())->exists()) {
            return null;
        }

        $suggested = (int) config('finuoso.savings.variable_income_months');
        $funds = SavingsGoal::forUser()->open()
            ->where('target_source', GoalTargetSource::MonthsOfExpenses)
            ->with('accounts')->ordered()->get();

        foreach ($funds as $fund) {
            $months = (int) ($fund->targetDerivation()->params['months'] ?? $suggested);

            if ($months >= $suggested) {
                continue;
            }

            $drift = $this->estimator->drift($fund);

            if ($drift !== null && GoalTargetEstimator::meaningful($drift)) {
                continue;
            }

            return new Nudge(
                key: $this->key(),
                title: "Is {$months} ".($months === 1 ? 'month' : 'months').' of emergency savings enough?',
                body: "{$fund->name} is sized to cover {$months} ".($months === 1 ? 'month' : 'months')
                    .' of expenses, and your income goes up and down. The usual advice is three to six months, '
                    ."with the longer end for pay that varies, so {$suggested} would carry you through a longer slow spell.",
                ctaLabel: 'Change the months',
                ctaUrl: Arrival::url(route('savings-goals.index'), $this->key(), $fund->id, 'months'),
                context: ['goal_id' => $fund->id, 'months' => $months],
            );
        }

        return null;
    }
}
