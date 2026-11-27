<?php

namespace Tests\Unit;

use App\Services\HistoryPlausibilityService;
use Tests\TestCase;

/**
 * The judgment calls, pinned. Every one of these is a decision that could
 * reasonably have gone the other way, which is exactly why they are worth a test
 * apiece rather than a single happy path.
 *
 * Extends Tests\TestCase rather than PHPUnit's, because the thresholds are read
 * from config — deliberately, following finuoso.budget_variance, so tuning them
 * never means editing a class.
 */
class HistoryPlausibilityServiceTest extends TestCase
{
    private HistoryPlausibilityService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = new HistoryPlausibilityService;
    }

    public function test_a_figure_far_below_the_other_years_is_flagged(): void
    {
        // The case this exists for: $200 typed against a category that runs $1,200.
        $flags = $this->service->check(2023, [7 => 200.0], [7 => [2024 => 1200.0, 2025 => 1200.0]], []);

        $this->assertSame('low', $flags[7]['level']);
        $this->assertSame(1200.0, $flags[7]['reference']);
        $this->assertSame('tracked', $flags[7]['from']);
    }

    public function test_a_figure_far_above_the_other_years_is_flagged(): void
    {
        $flags = $this->service->check(2023, [7 => 5000.0], [7 => [2024 => 1200.0]], []);

        $this->assertSame('high', $flags[7]['level']);
    }

    public function test_a_figure_within_the_band_is_not_flagged(): void
    {
        $this->assertSame([], $this->service->check(2023, [7 => 1000.0], [7 => [2024 => 1200.0]], []));
    }

    public function test_the_reference_is_the_median_not_the_mean(): void
    {
        // One freak year must not move the baseline everything else is judged
        // against — the whole failure mode of averaging a three-year sample.
        $flags = $this->service->check(2023, [7 => 400.0], [7 => [2021 => 1000.0, 2022 => 1000.0, 2024 => 9000.0]], []);

        $this->assertSame(1000.0, $flags[7]['reference']);
    }

    public function test_an_even_number_of_years_takes_the_middle_pair(): void
    {
        $flags = $this->service->check(2023, [7 => 100.0], [7 => [2021 => 1000.0, 2022 => 2000.0]], []);

        $this->assertSame(1500.0, $flags[7]['reference']);
    }

    public function test_the_year_being_backfilled_is_never_its_own_reference(): void
    {
        // Otherwise a re-run compares the new figure against the old one, which
        // flags every genuine correction and nothing else.
        $flags = $this->service->check(2023, [7 => 200.0], [7 => [2023 => 200.0, 2024 => 1200.0]], []);

        $this->assertSame(1200.0, $flags[7]['reference']);
    }

    public function test_the_current_budget_is_the_fallback_reference(): void
    {
        $flags = $this->service->check(2023, [7 => 200.0], [], [7 => 1200.0]);

        $this->assertSame('budget', $flags[7]['from']);
        $this->assertSame(1200.0, $flags[7]['reference']);
    }

    public function test_no_reference_produces_no_flag(): void
    {
        // Silence rather than a guess: with nothing to compare against there is
        // no honest thing to say.
        $this->assertSame([], $this->service->check(2023, [7 => 200.0], [], []));
    }

    public function test_a_small_reference_is_below_the_noise_floor(): void
    {
        // A category costing $60 a year clears 2.5x on a rounding difference.
        config(['finuoso.backfill.plausibility.min_reference' => 120]);

        $this->assertSame([], $this->service->check(2023, [7 => 10.0], [7 => [2024 => 60.0]], []));
    }

    public function test_a_zero_entry_against_real_history_is_flagged(): void
    {
        $flags = $this->service->check(2023, [7 => 0.0], [7 => [2024 => 1200.0]], []);

        $this->assertSame('low', $flags[7]['level']);
        $this->assertSame(0.0, $flags[7]['ratio']);
    }

    public function test_the_check_is_direction_agnostic_unlike_budget_variance(): void
    {
        // BudgetVarianceService only colors the unfavorable direction. Here the
        // question is whether the number is true, not whether it is good, so an
        // income category flags in both directions exactly as an expense does.
        $flags = $this->service->check(2023, [7 => 100.0, 8 => 9000.0], [
            7 => [2024 => 1200.0],
            8 => [2024 => 1200.0],
        ], []);

        $this->assertSame('low', $flags[7]['level']);
        $this->assertSame('high', $flags[8]['level']);
    }

    public function test_a_zero_year_is_not_taken_as_a_tracked_reference(): void
    {
        $this->assertSame([], $this->service->check(2023, [7 => 200.0], [7 => [2024 => 0.0]], []));
    }

    public function test_thresholds_come_from_config(): void
    {
        config(['finuoso.backfill.plausibility.low_ratio' => 0.9]);

        $flags = $this->service->check(2023, [7 => 1000.0], [7 => [2024 => 1200.0]], []);

        $this->assertSame('low', $flags[7]['level']);
    }
}
