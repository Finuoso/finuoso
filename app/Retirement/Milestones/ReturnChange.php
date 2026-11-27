<?php

namespace App\Retirement\Milestones;

use App\Retirement\Milestone;
use App\Retirement\MilestoneContext;
use App\Retirement\ProjectionState;
use Illuminate\Support\Collection;

/**
 * Change what something earns from a given point on.
 *
 * The other half of the risk:growth story, and the half that works on the far
 * side of the retirement date. AllocationShift moves money between accounts,
 * which only means something while the accounts are separate; after they merge
 * into one pot there is nothing to move between, and "I shifted to something
 * safer at 75" is a statement about the *rate* rather than about which dollars
 * were sold. This says it.
 *
 * The App\DebtPlanning\Actions\RateChange precedent, and the same shape: one
 * target, one rate, no attempt to model why. Before retirement a null target
 * means every account; after it, the target is ignored because the pot is the
 * only balance there is.
 */
class ReturnChange extends Milestone
{
    public function key(): string
    {
        return 'return_change';
    }

    public function label(): string
    {
        return 'Change a rate of return';
    }

    public function description(): string
    {
        return 'Set what an account — or the whole pot, once you have retired — is expected to earn from this point on.';
    }

    public function rules(): array
    {
        return [
            'account_id' => ['nullable', 'integer'],
            'return_pct' => ['required', 'numeric', 'min:0', 'max:30'],
        ];
    }

    public function messages(): array
    {
        return [
            'return_pct.required' => 'Say what it should earn.',
        ];
    }

    public function apply(ProjectionState $state, array $params, MilestoneContext $context): void
    {
        $rate = (float) $params['return_pct'];
        $id = ($params['account_id'] ?? null) === null || $params['account_id'] === ''
            ? null
            : (int) $params['account_id'];

        // Once the pot is one balance the target is meaningless and setRate()
        // moves the drawdown rate whatever it is handed.
        if ($state->retired || $id === null) {
            $state->setRate(null, $rate);

            return;
        }

        $index = $state->indexOf($id);

        // A named account that no longer exists must not fall through to "every
        // account" — that is the surprise the debt registry's quiet degradation
        // rule exists to avoid, not a degradation.
        if ($index === null) {
            return;
        }

        $state->setRate($index, $rate);
    }

    public function summary(Collection $accounts, array $params): string
    {
        $rate = $this->pct($params['return_pct'] ?? 0);
        $name = $this->accountName($accounts, $params['account_id'] ?? null);

        if (($params['account_id'] ?? null) === null) {
            return sprintf('Everything earns %s%% from then on.', $rate);
        }

        return $name === null
            ? sprintf('Set an account that no longer exists to %s%% — this milestone does nothing.', $rate)
            : sprintf('%s earns %s%% from then on.', $name, $rate);
    }

    public function notices(Collection $accounts, array $params, MilestoneContext $context): array
    {
        $notices = [];

        if ($context->isDrawdown() && ($params['account_id'] ?? null) !== null) {
            $notices[] = 'After you retire the accounts are drawn down as one pot, so this sets the whole pot’s rate rather than one account’s.';
        }

        if (($params['account_id'] ?? null) !== null
            && $this->accountName($accounts, $params['account_id']) === null) {
            $notices[] = 'The account this changes no longer exists.';
        }

        return $notices;
    }
}
