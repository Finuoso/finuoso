<?php

namespace Tests\Unit;

use App\Services\BackfillEstimator;
use PHPUnit\Framework\TestCase;

/**
 * The estimator holds no state and touches no database, which is the point of
 * it: the arithmetic a backfill turns on is testable without a request.
 */
class BackfillEstimatorTest extends TestCase
{
    private BackfillEstimator $estimator;

    protected function setUp(): void
    {
        parent::setUp();
        $this->estimator = new BackfillEstimator;
    }

    public function test_an_annual_figure_is_taken_as_given(): void
    {
        $this->assertSame(
            [7 => 1200.0],
            $this->estimator->annualTotals([7 => ['mode' => 'annual', 'amount' => 1200]]),
        );
    }

    public function test_a_typical_month_is_multiplied_by_twelve(): void
    {
        $this->assertSame(
            [7 => 1200.0],
            $this->estimator->annualTotals([7 => ['mode' => 'monthly', 'amount' => 100]]),
        );
    }

    public function test_a_skipped_row_is_absent_rather_than_zero(): void
    {
        $totals = $this->estimator->annualTotals([
            7 => ['mode' => 'skip', 'amount' => 999],
            8 => ['mode' => 'annual', 'amount' => 0],
        ]);

        // The distinction the whole merge rests on: skip writes nothing, while an
        // explicit zero is a real answer and must survive as one.
        $this->assertArrayNotHasKey(7, $totals);
        $this->assertSame(0.0, $totals[8]);
    }

    public function test_a_blank_amount_is_treated_as_skip(): void
    {
        $this->assertSame([], $this->estimator->annualTotals([
            7 => ['mode' => 'annual', 'amount' => null],
            8 => ['mode' => 'annual', 'amount' => ''],
        ]));
    }

    public function test_a_missing_mode_defaults_to_skip(): void
    {
        $this->assertSame([], $this->estimator->annualTotals([7 => ['amount' => 500]]));
    }

    public function test_twelve_months_sum_to_exactly_the_annual_figure(): void
    {
        // $1,000 / 12 is $83.33, and twelve of those is $999.96 — a four-cent hole
        // in the very column the user will check this against.
        $months = $this->estimator->months([7 => 1000.0])[7];

        $this->assertSame(83.33, $months[1]);
        $this->assertSame(83.37, $months[12]);
        $this->assertSame(1000.0, round(array_sum($months), 2));
    }

    public function test_a_clean_division_leaves_december_alone(): void
    {
        $months = $this->estimator->months([7 => 1200.0])[7];

        $this->assertSame(array_fill(1, 12, 100.0), $months);
    }

    public function test_every_month_of_the_year_is_produced(): void
    {
        $months = $this->estimator->months([7 => 600.0])[7];

        $this->assertSame(range(1, 12), array_keys($months));
    }

    public function test_a_stored_figure_seeds_ahead_of_any_other_year(): void
    {
        $seeds = $this->estimator->seeds(2023, [7 => [2023 => 900.0, 2024 => 1500.0]], [7 => 2000.0], [7 => [1 => 900.0]]);

        $this->assertSame(['amount' => 900.0, 'from' => 'stored', 'year' => 2023, 'fully_entered' => false], $seeds[7]);
    }

    public function test_a_stored_figure_is_marked_fully_entered_with_all_twelve_months_present(): void
    {
        $seeds = $this->estimator->seeds(2023, [7 => [2023 => 1200.0]], [], [7 => array_fill(1, 12, 100.0)]);

        $this->assertTrue($seeds[7]['fully_entered']);
    }

    public function test_a_stored_figure_stays_partially_entered_under_twelve_months(): void
    {
        $seeds = $this->estimator->seeds(2023, [7 => [2023 => 300.0]], [], [7 => [1 => 100.0, 2 => 200.0]]);

        $this->assertFalse($seeds[7]['fully_entered']);
    }

    public function test_the_nearest_tracked_year_seeds_when_the_year_is_empty(): void
    {
        $seeds = $this->estimator->seeds(2023, [7 => [2019 => 500.0, 2024 => 1500.0]], [], []);

        $this->assertSame(['amount' => 1500.0, 'from' => 'tracked', 'year' => 2024, 'fully_entered' => false], $seeds[7]);
    }

    public function test_a_tie_on_distance_goes_to_the_later_year(): void
    {
        // 2022 and 2024 are equally close to 2023; the later one is the better
        // guess at what a category costs now.
        $seeds = $this->estimator->seeds(2023, [7 => [2022 => 500.0, 2024 => 1500.0]], [], []);

        $this->assertSame(2024, $seeds[7]['year']);
    }

    public function test_the_current_budget_seeds_when_nothing_is_tracked(): void
    {
        $seeds = $this->estimator->seeds(2023, [], [7 => 2400.0], []);

        $this->assertSame(['amount' => 2400.0, 'from' => 'budget', 'year' => null, 'fully_entered' => false], $seeds[7]);
    }

    public function test_a_category_with_no_evidence_gets_no_seed(): void
    {
        $seeds = $this->estimator->seeds(2023, [7 => [2023 => 0.0]], [7 => 0.0], []);

        $this->assertArrayNotHasKey(7, $seeds);
    }
}
