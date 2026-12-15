<?php

namespace App\Retirement\Milestones;

use App\Retirement\Milestone;
use App\Retirement\MilestoneContext;
use App\Retirement\ProjectionState;
use Illuminate\Support\Collection;

/**
 * Put more or less in from a given point on — "raise it by half at 35 once the
 * loan is gone", "stop at 60 and coast".
 *
 * **A multiplier on the slider's figure, never an amount.** The contribution
 * is the one quantity on the Overview the reader moves live, and a milestone
 * stating "$800 a month from 50" would quietly override whatever the slider
 * says from then on — the slider would still move, and half the trajectory
 * would ignore it. A percentage composes with the handle instead: drag it to
 * $1,000 and "150% from 50" means $1,500 from 50. It is also what keeps the
 * walk affine in C (balance = a + C·b − W·d), since the factor does not depend
 * on C and so scales `b`'s accrual rather than adding to `a`.
 *
 * **Absolute rather than cumulative**, the SpendChange rule: a later 0% means
 * stop, not 0% of an earlier 150%.
 *
 * **The employer match follows the contribution both ways, up to its cap.**
 * The factor scales ProjectionState::matchSlope(), so a cut lowers the match,
 * a stop ends it and a raise lifts it until the cap. Each factor moves where
 * the cap is reached, which is one more break point in the piecewise basis
 * (the match rule in docs/retirement-rules.md).
 *
 * Contributing is an accumulation-side idea, so a change dated at or after the
 * retirement date changes nothing and says so.
 */
class ContributionChange extends Milestone
{
    public function key(): string
    {
        return 'contribution_change';
    }

    public function label(): string
    {
        return 'Change contributions';
    }

    public function description(): string
    {
        return 'Put more or less in from this point on, as a share of the monthly contribution — 0% to stop.';
    }

    public function rules(): array
    {
        return [
            'percent' => ['required', 'numeric', 'min:0', 'max:500'],
        ];
    }

    public function messages(): array
    {
        return [
            'percent.required' => 'Say what share of the monthly contribution to put in.',
            'percent.max' => 'Use a share of at most 500%.',
        ];
    }

    public function apply(ProjectionState $state, array $params, MilestoneContext $context): void
    {
        $state->contributionFactor = max(0.0, (float) ($params['percent'] ?? 100) / 100);
    }

    public function summary(Collection $accounts, array $params): string
    {
        $percent = (float) ($params['percent'] ?? 100);
        $matched = $accounts->contains(fn ($a) => $a->matchThreshold() !== null);

        if ($percent <= 0) {
            return $matched ? 'Stop contributing; the employer match stops too.' : 'Stop contributing.';
        }

        $line = sprintf('Contribute %s%% of the monthly contribution.', $this->pct($percent));

        if (! $matched || $percent == 100) {
            return $line;
        }

        return $percent < 100
            ? $line.' The employer match falls with it.'
            : $line.' The employer match rises with it, up to its limit.';
    }

    public function notices(Collection $accounts, array $params, MilestoneContext $context): array
    {
        if ($context->month >= $context->assumptions->monthsToRetirement) {
            return ['This is dated after you retire, when nothing more goes in, so it changes nothing.'];
        }

        return [];
    }
}
