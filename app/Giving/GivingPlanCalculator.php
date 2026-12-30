<?php

namespace App\Giving;

use App\Enums\GivingAllocationMode;
use App\Enums\GivingLineSource;
use App\Models\GivingAllocation;
use App\Models\GivingPlan;
use App\Models\GivingPlanLine;

/**
 * The giving arithmetic, and the only place it lives (docs/giving-rules.md).
 * Query-free: it is handed the pool and the year's allocations.
 *
 * - A dollar row comes to its value times its cadence's times a year.
 * - A percentage row is that share of the **pool**, so it moves when the pool
 *   does and a dollar row stays put.
 * - Going past the pool is allowed. The summary says by how much; nothing here
 *   clamps, because a total over the plan is a fact to show, not an error.
 */
final class GivingPlanCalculator
{
    /**
     * @param  float|null  $pool  the plan's pool, or null when the year has no plan
     * @param  iterable<GivingAllocation>  $allocations
     */
    public function summarize(?float $pool, iterable $allocations): GivingSummary
    {
        $rows = [];
        $allocated = 0.0;
        $percentSum = 0.0;

        foreach ($allocations as $allocation) {
            $annual = $this->annual($allocation, $pool);
            if ($allocation->mode === GivingAllocationMode::Percent) {
                $percentSum += (float) $allocation->value;
            }
            $allocated += $annual;
            $rows[$allocation->giving_cause_id] = [
                'annual' => $annual,
                'share' => $pool > 0 ? round($annual / $pool * 100, 1) : null,
            ];
        }

        $allocated = round($allocated, 2);

        return new GivingSummary(
            pool: $pool,
            allocated: $allocated,
            percentSum: round($percentSum, 2),
            rows: $rows,
            bar: $this->bar($pool, $allocated),
        );
    }

    /** What one allocation comes to over the year. A percentage of no pool is nothing. */
    public function annual(GivingAllocation $allocation, ?float $pool): float
    {
        $value = (float) $allocation->value;

        return match ($allocation->mode) {
            GivingAllocationMode::Percent => round(($pool ?? 0.0) * $value / 100, 2),
            GivingAllocationMode::Amount => round($value * $allocation->cadence->timesPerYear(), 2),
        };
    }

    /**
     * How the plan falls across its budget lines (the lines rule). The extra
     * lines take their own shares, and the main line takes what they leave: all
     * of it, or no more than its own setting, with the rest on no line. Causes
     * are counted against the line each comes out of.
     *
     * @param  iterable<GivingAllocation>  $allocations
     */
    public function lines(?GivingPlan $plan, iterable $allocations): GivingLines
    {
        if ($plan === null) {
            return new GivingLines([], 0.0, 0.0, 0.0);
        }

        $pool = (float) $plan->pool_amount;
        $planned = [];
        $extras = 0.0;
        foreach ($plan->extraLines() as $line) {
            $planned[$line->category_id] = $this->lineAmount($line, $pool);
            $extras += $planned[$line->category_id];
        }

        $left = max(0.0, round($pool - $extras, 2));
        $setting = $plan->mainSetting();
        $wanted = $setting === null ? $left : $this->lineAmount($setting, $pool);
        if ($plan->category_id !== null) {
            $planned = [$plan->category_id => min($left, $wanted)] + $planned;
        }

        $used = [];
        $offLineUsed = 0.0;
        foreach ($allocations as $allocation) {
            $annual = $this->annual($allocation, $pool);
            $id = $allocation->off_line ? null
                : (isset($planned[$allocation->category_id ?? 0]) ? $allocation->category_id : $plan->category_id);
            if ($id === null) {
                $offLineUsed += $annual;
            } else {
                $used[$id] = ($used[$id] ?? 0.0) + $annual;
            }
        }

        $lines = [];
        foreach ($planned as $id => $amount) {
            $isMain = $id === $plan->category_id;
            $row = $isMain ? $setting : $plan->extraLines()->firstWhere('category_id', $id);
            $lines[] = new GivingLine(
                category: $isMain ? $plan->category : $row->category,
                isMain: $isMain,
                setting: $row,
                planned: $amount,
                used: round($used[$id] ?? 0.0, 2),
            );
        }

        $offLine = round($pool - array_sum($planned), 2);
        // The rest of the plan asks for nothing, so only the settings can come up short.
        $short = round($extras + ($setting === null ? 0.0 : $wanted) - $pool, 2);

        return new GivingLines(
            lines: $lines,
            offLine: $offLine < GivingSummary::TOLERANCE ? 0.0 : $offLine,
            offLineUsed: round($offLineUsed, 2),
            short: $short < GivingSummary::TOLERANCE ? 0.0 : $short,
        );
    }

    /** One line's share over the year. A share of the plan is worked out here, since it moves with the plan. */
    public function lineAmount(GivingPlanLine $line, float $pool): float
    {
        return $line->source === GivingLineSource::PlanShare
            ? round($pool * (float) $line->pct / 100, 2)
            : (float) $line->amount;
    }

    /**
     * Every allocation's value scaled so the total lands on the pool. One factor
     * for every row: a percentage row's dollars are linear in its value just as an
     * amount row's are, so scaling each value by pool ÷ allocated scales the
     * total by it too. Rounding to cents can leave the total a few cents off,
     * which the confirm modal says.
     *
     * @param  iterable<GivingAllocation>  $allocations
     * @return array<int, float> allocation id => new value
     */
    public function scaledToFit(float $pool, iterable $allocations): array
    {
        $allocated = $this->summarize($pool, $allocations)->allocated;
        if ($allocated <= 0) {
            return [];
        }

        $factor = $pool / $allocated;
        $scaled = [];
        $total = 0.0;
        $absorber = null;
        foreach ($allocations as $allocation) {
            $scaled[$allocation->id] = round((float) $allocation->value * $factor, 2);
            $total += $this->annual($allocation->replicate()->forceFill(['value' => $scaled[$allocation->id]]), $pool);

            // The largest dollar row given once a year takes the rounding
            // remainder, since a cent there is a cent of the year exactly.
            if ($allocation->mode === GivingAllocationMode::Amount && $allocation->cadence->timesPerYear() === 1
                && ($absorber === null || $scaled[$allocation->id] > $scaled[$absorber])) {
                $absorber = $allocation->id;
            }
        }

        $residual = round($pool - $total, 2);
        if ($absorber !== null && $residual !== 0.0) {
            $scaled[$absorber] = max(0.0, round($scaled[$absorber] + $residual, 2));
        }

        return $scaled;
    }

    /**
     * The fill-and-split widths the savings goals draw past their target: under
     * the pool the bar fills to the allocated share; over it the bar is full and
     * splits at the pool line, so the overage reads as its own segment.
     *
     * @return array{fill: float, overage: float}
     */
    private function bar(?float $pool, float $allocated): array
    {
        if (! $pool || $pool <= 0) {
            return ['fill' => 0.0, 'overage' => 0.0];
        }

        if ($allocated <= $pool) {
            return ['fill' => round($allocated / $pool * 100, 1), 'overage' => 0.0];
        }

        $fill = round($pool / $allocated * 100, 1);

        return ['fill' => $fill, 'overage' => round(100 - $fill, 1)];
    }
}
