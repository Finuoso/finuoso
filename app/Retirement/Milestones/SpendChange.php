<?php

namespace App\Retirement\Milestones;

use App\Retirement\Milestone;
use App\Retirement\MilestoneContext;
use App\Retirement\ProjectionState;
use Illuminate\Support\Collection;
use Illuminate\Support\Number;

/**
 * Spend more or less from a given point on — the go-go, slow-go and no-go
 * phases people actually plan for.
 *
 * Two spellings behind one `mode` picker, the App\DebtPlanning\MinimumRule
 * precedent, because "85% of what I planned" and "$500 a month less" are both
 * natural and a form offering two boxes leaves the reader guessing which wins.
 *
 * **Both knobs are absolute rather than cumulative.** Two share milestones of
 * 85% and 70% leave the factor at 70%, not 59.5%; two amount milestones leave
 * the later figure standing. "From 85, spend 70% of what I planned" is what a
 * reader means, and a cumulative reading would make one milestone's effect
 * depend on whether an earlier one is still in the list — which is exactly the
 * kind of quietly wrong answer the narration rule exists to stop.
 *
 * The two are independent and compose: the withdrawal is
 * `plannedSpend * share + amount`, so a plan can say "spend 85% of what I
 * planned, and $400 a month more for care" without either milestone knowing
 * about the other.
 *
 * Spending is a drawdown-side idea, so a change dated before the retirement
 * date simply stands ready and takes effect on the day it starts.
 */
class SpendChange extends Milestone
{
    public const MODE_SHARE = 'share';

    public const MODE_AMOUNT = 'amount';

    public function key(): string
    {
        return 'spend_change';
    }

    public function label(): string
    {
        return 'Change retirement spending';
    }

    public function description(): string
    {
        return 'Spend more or less from this point on, as a share of what you planned or as a flat monthly amount.';
    }

    public function rules(): array
    {
        return [
            'mode' => ['required', 'in:'.self::MODE_SHARE.','.self::MODE_AMOUNT],
            'share_pct' => ['required_if:params.mode,'.self::MODE_SHARE, 'nullable', 'numeric', 'min:0', 'max:500'],
            'amount_monthly' => ['required_if:params.mode,'.self::MODE_AMOUNT, 'nullable', 'numeric', 'min:-999999', 'max:999999'],
        ];
    }

    public function messages(): array
    {
        return [
            'share_pct.required_if' => 'Say what share of your planned spending to use.',
            'amount_monthly.required_if' => 'Say how much a month to add or take off.',
        ];
    }

    public function apply(ProjectionState $state, array $params, MilestoneContext $context): void
    {
        if (($params['mode'] ?? null) === self::MODE_AMOUNT) {
            $state->spendDelta = (float) ($params['amount_monthly'] ?? 0);

            return;
        }

        $state->spendFactor = (float) ($params['share_pct'] ?? 100) / 100;
    }

    public function summary(Collection $accounts, array $params): string
    {
        if (($params['mode'] ?? null) === self::MODE_AMOUNT) {
            $amount = (float) ($params['amount_monthly'] ?? 0);

            return $amount >= 0
                ? sprintf('Spend %s a month more than planned, in today’s money.', Number::currency($amount))
                : sprintf('Spend %s a month less than planned, in today’s money.', Number::currency(abs($amount)));
        }

        return sprintf('Spend %s%% of what you planned.', $this->pct($params['share_pct'] ?? 100));
    }

    public function notices(Collection $accounts, array $params, MilestoneContext $context): array
    {
        if ($context->month < $context->assumptions->monthsToRetirement) {
            return ['This is dated before you retire, so it takes effect on the day you do.'];
        }

        return [];
    }
}
