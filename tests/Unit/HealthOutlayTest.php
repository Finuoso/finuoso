<?php

namespace Tests\Unit;

use App\Enums\AssetClass;
use App\Services\HealthPlanCostCalculator;
use App\Support\HealthOutlay;
use Tests\TestCase;
use Tests\Unit\Concerns\BuildsHealthModels;

class HealthOutlayTest extends TestCase
{
    use BuildsHealthModels;

    /** A plan whose only figure is $2,000 of employer HSA money, all of it left over each year. */
    private function project(?array $mix, int $years = 3): HealthOutlay
    {
        $comparison = $this->comparison(['hsa_allocation' => $mix]);
        $hsa = $this->plan(['name' => 'HDHP', 'hsa_eligible' => true, 'hsa_employer' => 2000]);
        $ppo = $this->plan(['name' => 'PPO', 'premium_per_period' => 100]);
        $member = $this->member()->setRelation('needs', collect());
        $comparison->setRelation('plans', collect([$hsa, $ppo]));
        $comparison->setRelation('members', collect([$member]));

        return HealthOutlay::project($comparison, (new HealthPlanCostCalculator)->compare($comparison), $years);
    }

    public function test_the_leftover_compounds_and_only_its_growth_is_subtracted(): void
    {
        $outlay = $this->project([AssetClass::Cash->value => 100]); // 3% a year

        $hdhp = $outlay->plans[0]['levels']['medium'];
        // The spreadsheet's "Outlay over time" shape: in at each year's end,
        // then compounding — 2,000; 2,000 × 1.03 + 2,000; and so on.
        $this->assertSame([2000.0, 4060.0, 6181.8], $hdhp['balance']);
        // Each year nets −$2,000 (the employer's money); by year three the
        // balance has also earned 60 + 121.80.
        $this->assertSame([-2000.0, -4060.0, -6181.8], $hdhp['cost']);
        $this->assertTrue($outlay->plans[0]['hsa']);
    }

    public function test_a_plan_without_an_hsa_is_its_year_times_the_years(): void
    {
        $ppo = $this->project(null)->plans[1];

        $this->assertSame([1200.0, 2400.0, 3600.0], $ppo['levels']['high']['cost']);
        $this->assertSame([0.0, 0.0, 0.0], $ppo['levels']['high']['balance']);
        $this->assertFalse($ppo['hsa']);
    }

    public function test_the_rate_follows_the_stated_mix_and_nothing_stated_is_cash(): void
    {
        $unstated = $this->project(null);
        $this->assertSame(AssetClass::Cash->expectedReturn(), $unstated->ratePct);
        $this->assertFalse($unstated->mixStated);

        $stocks = $this->project([AssetClass::Stocks->value => 100]);
        $this->assertSame(AssetClass::Stocks->expectedReturn(), $stocks->ratePct);
        $this->assertTrue($stocks->mixStated);
        $this->assertSame('100/0/0', $stocks->mix);
    }

    public function test_years_run_from_the_plan_year(): void
    {
        $outlay = $this->project(null, 30);

        $this->assertSame(2026, $outlay->years[0]);
        $this->assertCount(30, $outlay->years);
        $this->assertCount(30, $outlay->plans[0]['levels']['low']['cost']);
        $this->assertTrue($outlay->hasHsa());
    }
}
