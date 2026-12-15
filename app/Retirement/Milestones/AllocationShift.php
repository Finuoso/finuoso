<?php

namespace App\Retirement\Milestones;

use App\Retirement\Milestone;
use App\Retirement\MilestoneContext;
use App\Retirement\ProjectionState;
use Illuminate\Support\Collection;

/**
 * Move a share of one account into another — the risk:growth milestone.
 *
 * **It is a percentage, and that is the load-bearing decision.** A dollar
 * figure would have to be clamped against what the account actually holds at
 * that month, and what it holds depends on the contribution slider; `min()` is
 * not affine, so folding one in would cost the chart the two live sliders the
 * affine-basis rule exists to protect. A percentage needs no clamp at all —
 * 40% of whatever is there is always available — and it is how a glidepath is
 * actually stated. See docs/retirement-rules.md.
 *
 * The destination may be an account the plan does not have yet, entered as a
 * name and a rate. A fund created this way receives **no contribution and no
 * employer match**: a reallocation moves money that is already there, and
 * redirecting new money as well is a second statement the reader has not made.
 *
 * After retirement this does nothing, and says so. The accounts merge into one
 * pot at the retirement date because a withdrawal order across them is a tax
 * question this app does not model; shifting risk on that side of the line is
 * what ReturnChange is for.
 */
class AllocationShift extends Milestone
{
    public function key(): string
    {
        return 'allocation_shift';
    }

    public function label(): string
    {
        return 'Move money between accounts';
    }

    public function description(): string
    {
        return 'Shift a share of one account into another — into something safer as retirement nears, or into something with more growth.';
    }

    public function rules(): array
    {
        return [
            'from_account_id' => ['required', 'integer'],
            'to_account_id' => ['required_without:params.to_name', 'nullable', 'integer'],
            'to_name' => ['required_without:params.to_account_id', 'nullable', 'string', 'max:60'],
            'to_return_pct' => ['required_with:params.to_name', 'nullable', 'numeric', 'min:0', 'max:30'],
            'percent' => ['required', 'numeric', 'min:0.01', 'max:100'],
        ];
    }

    public function messages(): array
    {
        return [
            'to_account_id.required_without' => 'Choose where the money goes, or name a new account for it.',
            'to_name.required_without' => 'Choose where the money goes, or name a new account for it.',
            'to_return_pct.required_with' => 'Say what the new account is expected to earn.',
            'from_account_id.required' => 'Choose where the money comes from.',
            'percent.required' => 'Say how much of it to move.',
        ];
    }

    public function apply(ProjectionState $state, array $params, MilestoneContext $context): void
    {
        if ($state->retired) {
            return;
        }

        $from = $state->indexOf($this->intOrNull($params['from_account_id'] ?? null));

        if ($from === null) {
            return;
        }

        $to = $this->destination($state, $params, $from);

        if ($to === null) {
            return;
        }

        $state->moveFraction($from, $to, (float) $params['percent'] / 100);
    }

    public function summary(Collection $accounts, array $params): string
    {
        $from = $this->accountName($accounts, $params['from_account_id'] ?? null);

        if ($from === null) {
            return 'Move money out of an account that no longer exists — this milestone does nothing.';
        }

        $percent = $this->pct($params['percent'] ?? 0);

        if (($params['to_account_id'] ?? null) !== null) {
            $to = $this->accountName($accounts, $params['to_account_id']);

            return $to === null
                ? sprintf('Move %s%% of %s into an account that no longer exists — this milestone does nothing.', $percent, $from)
                : sprintf('Move %s%% of %s into %s.', $percent, $from, $to);
        }

        return sprintf(
            'Move %s%% of %s into a new account, %s, earning %s%%.',
            $percent,
            $from,
            $params['to_name'] ?? 'unnamed',
            $this->pct($params['to_return_pct'] ?? 0),
        );
    }

    public function notices(Collection $accounts, array $params, MilestoneContext $context): array
    {
        $notices = [];

        if ($context->isDrawdown()) {
            $notices[] = 'After you retire the accounts are drawn down as one pot, so this moves nothing. Use a rate change to shift risk there.';
        }

        if ($this->accountName($accounts, $params['from_account_id'] ?? null) === null) {
            $notices[] = 'The account this moves money out of no longer exists.';
        }

        if (($params['to_account_id'] ?? null) !== null
            && $this->accountName($accounts, $params['to_account_id']) === null) {
            $notices[] = 'The account this moves money into no longer exists.';
        }

        return $notices;
    }

    /**
     * The index the money lands in — an existing account, or a fund created for
     * it. Null when a named destination has since been deleted, which is the
     * quiet degradation rather than a surprise landing somewhere else.
     */
    private function destination(ProjectionState $state, array $params, int $from): ?int
    {
        $id = $this->intOrNull($params['to_account_id'] ?? null);

        if ($id !== null) {
            return $state->indexOf($id);
        }

        if (($params['to_name'] ?? null) === null) {
            return null;
        }

        // A new fund is a reallocation inside the source account, so it is
        // taxed on the way out exactly as the money it came from.
        return $state->addAccount(
            (string) $params['to_name'],
            (float) ($params['to_return_pct'] ?? 0),
            $state->keep[$from] ?? 1.0,
        );
    }

    private function intOrNull(mixed $value): ?int
    {
        return $value === null || $value === '' ? null : (int) $value;
    }
}
