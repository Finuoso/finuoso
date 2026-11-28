<?php

namespace Tests\Unit;

use App\Enums\GivingAllocationMode;
use App\Enums\GivingCadence;
use App\Giving\GivingPlanCalculator;
use App\Giving\GivingSummary;
use App\Models\GivingAllocation;
use PHPUnit\Framework\TestCase;

/**
 * The giving arithmetic (docs/giving-rules.md): dollar rows by cadence, percent
 * rows as a share of the pool, and a total allowed past the plan.
 */
class GivingPlanCalculatorTest extends TestCase
{
    private function allocation(int $cause, string $mode, float $value, string $cadence = 'annual', int $id = 0): GivingAllocation
    {
        $a = new GivingAllocation;
        $a->forceFill([
            'id' => $id ?: $cause,
            'giving_cause_id' => $cause,
            'mode' => GivingAllocationMode::from($mode),
            'value' => $value,
            'cadence' => GivingCadence::from($cadence),
        ]);

        return $a;
    }

    public function test_dollar_rows_follow_their_cadence_and_percent_rows_the_pool(): void
    {
        $summary = (new GivingPlanCalculator)->summarize(6000, [
            $this->allocation(1, 'amount', 100, 'monthly'),
            $this->allocation(2, 'amount', 500, 'once'),
            $this->allocation(3, 'percent', 25),
        ]);

        $this->assertSame(1200.0, $summary->rows[1]['annual']);
        $this->assertSame(500.0, $summary->rows[2]['annual']);
        $this->assertSame(1500.0, $summary->rows[3]['annual']);
        $this->assertSame(20.0, $summary->rows[1]['share']);
        $this->assertSame(3200.0, $summary->allocated);
        $this->assertSame(2800.0, $summary->unallocated());
        $this->assertSame(GivingSummary::STATE_UNDER, $summary->state());
        $this->assertSame(['fill' => 53.3, 'overage' => 0.0], $summary->bar);
    }

    public function test_a_pool_change_moves_percent_rows_only(): void
    {
        $rows = [$this->allocation(1, 'amount', 1000), $this->allocation(2, 'percent', 50)];
        $calculator = new GivingPlanCalculator;

        $this->assertSame(2000.0, $calculator->summarize(2000, $rows)->allocated);
        $this->assertSame(3000.0, $calculator->summarize(4000, $rows)->allocated);
    }

    public function test_going_over_is_reported_and_never_clamped(): void
    {
        $summary = (new GivingPlanCalculator)->summarize(1000, [
            $this->allocation(1, 'amount', 900),
            $this->allocation(2, 'amount', 350),
        ]);

        $this->assertSame(1250.0, $summary->allocated);
        $this->assertSame(250.0, $summary->over());
        $this->assertSame(0.0, $summary->unallocated());
        $this->assertSame(125, $summary->percentOfPool());
        $this->assertSame(GivingSummary::STATE_OVER, $summary->state());
        $this->assertSame(['fill' => 80.0, 'overage' => 20.0], $summary->bar);
    }

    public function test_percentages_past_a_hundred_are_named_on_their_own(): void
    {
        $summary = (new GivingPlanCalculator)->summarize(1000, [
            $this->allocation(1, 'percent', 70),
            $this->allocation(2, 'percent', 45),
        ]);

        $this->assertTrue($summary->percentagesExceedPool());
        $this->assertSame(115.0, $summary->percentSum);
    }

    public function test_exactly_the_pool_is_fully_allocated(): void
    {
        $summary = (new GivingPlanCalculator)->summarize(1000, [
            $this->allocation(1, 'percent', 40),
            $this->allocation(2, 'amount', 50, 'monthly'),
        ]);

        $this->assertSame(GivingSummary::STATE_FULL, $summary->state());
    }

    public function test_no_plan_and_a_zero_pool_answer_without_dividing(): void
    {
        $calculator = new GivingPlanCalculator;
        $rows = [$this->allocation(1, 'amount', 300), $this->allocation(2, 'percent', 10)];

        $none = $calculator->summarize(null, $rows);
        $this->assertSame(GivingSummary::STATE_NO_PLAN, $none->state());
        $this->assertSame(300.0, $none->allocated);
        $this->assertNull($none->rows[1]['share']);
        $this->assertNull($none->percentOfPool());

        $zero = $calculator->summarize(0, $rows);
        $this->assertSame(['fill' => 0.0, 'overage' => 0.0], $zero->bar);
        $this->assertSame(GivingSummary::STATE_OVER, $zero->state());
    }

    public function test_scaling_to_fit_lands_the_total_on_the_pool(): void
    {
        $calculator = new GivingPlanCalculator;
        $rows = [
            $this->allocation(1, 'amount', 100, 'monthly', 11),
            $this->allocation(2, 'percent', 60, 'annual', 12),
        ];

        // 1,200 + 60% of 2,000 = 2,400 against a 2,000 pool: factor 5/6.
        $scaled = $calculator->scaledToFit(2000, $rows);
        $this->assertSame([11 => 83.33, 12 => 50.0], $scaled);

        $rows[0]->value = $scaled[11];
        $rows[1]->value = $scaled[12];
        $this->assertEqualsWithDelta(2000, $calculator->summarize(2000, $rows)->allocated, 0.05);
    }
}
