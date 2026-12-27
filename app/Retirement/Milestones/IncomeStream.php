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
 * **How it rises is asked, never assumed from a blank** (`rises`). With prices,
 * the plan's own inflation, or at a rate of its own: either way the amount is in
 * today's dollars and grows from today, the reading the retirement spend figure
 * takes, so $2,800 at 2.5% is worth $2,800 now and whatever that compounds to by
 * the time it starts. Or not at all, a fixed sum in that year's money, which is
 * what many pensions pay.
 *
 * A row from before the question existed carries no `rises`. It keeps the figure
 * it always had (its rate, or flat when that was blank), and a blank one is
 * asked about once in the list: see unsettled().
 */
class IncomeStream extends Milestone
{
    public const RISES_INFLATION = 'inflation';

    public const RISES_RATE = 'rate';

    public const RISES_NEVER = 'none';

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
            'rises' => ['nullable', 'in:'.self::RISES_INFLATION.','.self::RISES_RATE.','.self::RISES_NEVER],
            'growth_pct' => ['required_if:params.rises,'.self::RISES_RATE, 'nullable', 'numeric', 'min:0', 'max:20'],
            'end_anchor' => ['nullable', 'string', 'in:age,year,retirement'],
            'end_offset' => ['required_with:params.end_anchor', 'nullable', 'integer', 'min:-60', 'max:2200'],
        ];
    }

    public function messages(): array
    {
        return [
            'end_offset.required_with' => 'Say when the income stops, or leave the end blank for one that never does.',
            'monthly_amount.required' => 'Say how much arrives each month.',
            'growth_pct.required_if' => 'Say how much it rises each year.',
        ];
    }

    public function apply(ProjectionState $state, array $params, MilestoneContext $context): void
    {
        $growth = match ($this->rises($params)) {
            self::RISES_INFLATION => $context->spendGrowth(),
            self::RISES_RATE => (float) ($params['growth_pct'] ?? 0) / 100,
            default => 0.0,
        };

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

        $text = match ($this->rises($params)) {
            self::RISES_INFLATION => sprintf('%s a month in today’s money, rising with prices.', $amount),
            self::RISES_RATE => sprintf('%s a month in today’s money, rising %s%% a year.', $amount, $this->pct($params['growth_pct'] ?? 0)),
            default => sprintf('%s a month, never rising.', $amount),
        };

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

    public function unsettled(array $params): ?array
    {
        if (($params['rises'] ?? null) !== null || ($params['growth_pct'] ?? '') !== '') {
            return null;
        }

        return [
            'question' => sprintf(
                'This stays at %s every year, so it buys less as prices rise. Should it rise with them?',
                Number::currency((float) ($params['monthly_amount'] ?? 0)),
            ),
            'choices' => [
                ['label' => 'Rise with prices', 'params' => ['rises' => self::RISES_INFLATION] + $params],
                ['label' => 'Keep it fixed', 'params' => ['rises' => self::RISES_NEVER] + $params],
            ],
        ];
    }

    /** How the amount rises, reading a row from before that was asked by the rate it carries. */
    private function rises(array $params): string
    {
        return $params['rises']
            ?? ((float) ($params['growth_pct'] ?? 0) > 0 ? self::RISES_RATE : self::RISES_NEVER);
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

        // "until age 72", not "until at age 72".
        return $anchor === null ? null : preg_replace('/^(at|in) /', '', $anchor->describe((int) $params['end_offset']));
    }
}
