<?php

namespace Tests\Unit;

use App\Models\HealthPlan;
use App\Support\HealthComparisonResult;
use App\Support\HealthCoverageChoice;
use App\Support\HealthPlanEstimate;
use App\Support\HealthVerdict;
use Tests\TestCase;

class HealthVerdictTest extends TestCase
{
    /** @param array<string, array<string, float>> $nets plan name => column => net cost */
    private function comparisonResult(array $nets): HealthComparisonResult
    {
        $plans = [];
        $estimates = [];
        $id = 0;

        foreach ($nets as $name => $columns) {
            $plans[++$id] = HealthCoverageChoice::everyone((new HealthPlan)->forceFill(['id' => $id, 'name' => $name]), []);
            foreach ($columns as $column => $net) {
                $estimates[$id][$column] = HealthPlanEstimate::make(
                    planId: $id, level: null, family: true, premiums: $net, premiumTaxSavings: 0.0,
                    medicalOop: 0.0, outsidePlan: 0.0, outsideDentalVision: 0.0, hraReimbursed: 0.0,
                    fsaUsed: 0.0, fsaCarried: 0.0, fsaForfeitedEmployer: 0.0, fsaForfeitedEmployee: 0.0,
                    employerFsa: 0.0, employerHsa: 0.0, hsaEmployee: 0.0, hsaCarriedForward: 0.0,
                    contributionTaxSavings: 0.0, deductibleMetMonth: null, oopMaxMetMonth: null, lines: [],
                );
            }
        }

        return HealthComparisonResult::make($plans, $estimates, [], 2, null);
    }

    private function columns(float $low, float $medium, float $high, float $worst): array
    {
        return compact('low', 'medium', 'high', 'worst');
    }

    public function test_no_plans_has_no_verdict(): void
    {
        $this->assertNull(HealthVerdict::make($this->comparisonResult([])));
    }

    public function test_one_plan_asks_for_a_second(): void
    {
        $verdict = HealthVerdict::make($this->comparisonResult(['PPO' => $this->columns(1, 2, 3, 4)]));

        $this->assertSame('Add another plan to compare.', $verdict->headline);
    }

    public function test_a_plan_that_wins_everywhere_says_so_with_its_margin(): void
    {
        $verdict = HealthVerdict::make($this->comparisonResult([
            'PPO' => $this->columns(7000, 7500, 8000, 14000),
            'HDHP' => $this->columns(4000, 5000, 7000, 10000),
        ]));

        $this->assertSame('success', $verdict->tone);
        $this->assertSame('HDHP costs least in every year you estimated, and in the worst case too.', $verdict->headline);
        $this->assertStringContainsString('$2,500.00', $verdict->detail);
    }

    public function test_an_everyday_winner_that_loses_the_worst_case_is_told_apart(): void
    {
        $verdict = HealthVerdict::make($this->comparisonResult([
            'PPO' => $this->columns(7000, 7500, 8000, 9000),
            'HDHP' => $this->columns(4000, 5000, 7000, 10000),
        ]));

        $this->assertSame('HDHP costs least in every year you estimated.', $verdict->headline);
        $this->assertStringContainsString('PPO caps what you could pay lower', $verdict->detail);
        $this->assertStringContainsString('$9,000.00 against $10,000.00', $verdict->detail);
    }

    public function test_a_crossover_names_where_the_answer_changes(): void
    {
        $verdict = HealthVerdict::make($this->comparisonResult([
            'PPO' => $this->columns(7000, 7500, 8000, 9000),
            'HDHP' => $this->columns(4000, 5000, 9000, 10000),
        ]));

        $this->assertSame('It depends on the year: HDHP in a low or a likely year; PPO in a high year.', $verdict->headline);
    }

    public function test_a_tie_names_both_plans(): void
    {
        $verdict = HealthVerdict::make($this->comparisonResult([
            'Gold' => $this->columns(5000, 5000, 5000, 9000),
            'Silver' => $this->columns(5000, 5000, 5000, 9000),
        ]));

        $this->assertSame('Gold and Silver tie for the lowest cost in every year you estimated, and in the worst case too.', $verdict->headline);
        $this->assertSame('', $verdict->detail);
    }
}
