<?php

namespace App\Retirement\Milestones;

use App\Enums\MilestoneAnchor;
use App\Retirement\Milestone;
use App\Retirement\MilestoneContext;
use App\Retirement\ProjectionState;
use Illuminate\Support\Collection;
use Illuminate\Support\Number;

/**
 * Money coming in every month from a date — Social Security, a pension,
 * part-time work, a rental.
 *
 * The single largest thing the drawdown model was missing. Without it every
 * projection has the pot funding *all* of retirement, which over-withdraws by
 * whatever the reader's other income turns out to be, and the depletion year —
 * the whole point of the far half of the chart — is wrong by decades for anyone
 * with a pension.
 *
 * It reduces withdrawals rather than adding to the balance, and it only bites
 * once the drawdown starts: the model tracks contributions and withdrawals, not
 * income, so a stream beginning while the reader is still working has nowhere
 * to land until they stop. A stream whose whole window falls before retirement
 * therefore does nothing, and notices() says so rather than leaving the reader
 * to notice a flat curve.
 *
 * The amount is in **today's dollars** and its own growth runs from today, the
 * same reading the retirement spend figure takes — so a $2,800 stream at 2.5%
 * is worth $2,800 now and whatever that compounds to by the time it starts.
 */
class IncomeStream extends Milestone
{
    public function key(): string
    {
        return 'income_stream';
    }

    public function label(): string
    {
        return 'Income in retirement';
    }

    public function description(): string
    {
        return 'Money arriving every month from this point on — Social Security, a pension, part-time work, a rental. It pays for spending the pot would otherwise cover.';
    }

    public function rules(): array
    {
        return [
            'monthly_amount' => ['required', 'numeric', 'min:0.01', 'max:999999'],
            'growth_pct' => ['nullable', 'numeric', 'min:0', 'max:20'],
            'end_anchor' => ['nullable', 'string', 'in:age,year,retirement'],
            'end_offset' => ['required_with:params.end_anchor', 'nullable', 'integer', 'min:-60', 'max:2200'],
        ];
    }

    public function messages(): array
    {
        return [
            'end_offset.required_with' => 'Say when the income stops, or leave the end blank for one that never does.',
            'monthly_amount.required' => 'Say how much arrives each month.',
        ];
    }

    public function apply(ProjectionState $state, array $params, MilestoneContext $context): void
    {
        $growth = (float) ($params['growth_pct'] ?? 0) / 100;

        $state->incomes[] = [
            'amount' => (float) $params['monthly_amount'],
            'growth' => $growth,
            'from' => $context->month,
            'until' => $this->endMonth($params, $context),
        ];
    }

    public function summary(Collection $accounts, array $params): string
    {
        $amount = Number::currency((float) ($params['monthly_amount'] ?? 0));
        $growth = (float) ($params['growth_pct'] ?? 0);

        $text = $growth > 0
            ? sprintf('%s a month, rising %s%% a year.', $amount, $this->pct($growth))
            : sprintf('%s a month.', $amount);

        $end = $this->endLabel($params);

        return $end === null ? $text : rtrim($text, '.').', until '.$end.'.';
    }

    public function notices(Collection $accounts, array $params, MilestoneContext $context): array
    {
        $retireAt = $context->assumptions->monthsToRetirement;
        $end = $this->endMonth($params, $context);

        if ($end !== null && $end <= $retireAt) {
            return ['This income both starts and stops before you retire, so it changes nothing — the plan only tracks money going in until then.'];
        }

        if ($context->month < $retireAt) {
            return ['This starts before you retire, so it begins paying for spending on the day you do.'];
        }

        return [];
    }

    /** The month the stream stops, or null for one that never does. */
    private function endMonth(array $params, MilestoneContext $context): ?int
    {
        $anchor = $this->endAnchor($params);

        return $anchor === null
            ? null
            : $context->resolveMonth($anchor, (int) $params['end_offset']);
    }

    private function endAnchor(array $params): ?MilestoneAnchor
    {
        $value = $params['end_anchor'] ?? null;

        if ($value === null || $value === '' || ($params['end_offset'] ?? null) === null) {
            return null;
        }

        return MilestoneAnchor::tryFrom((string) $value);
    }

    private function endLabel(array $params): ?string
    {
        $anchor = $this->endAnchor($params);

        return $anchor?->describe((int) $params['end_offset']);
    }
}
