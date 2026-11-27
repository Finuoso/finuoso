<?php

namespace Tests\Unit;

use App\Enums\CostShareRule;
use App\Enums\HealthService;
use App\Support\HealthBenefits;
use PHPUnit\Framework\TestCase;

class HealthBenefitsTest extends TestCase
{
    public function test_a_missing_row_reads_as_its_default(): void
    {
        $benefits = HealthBenefits::fromArray(null);

        $this->assertSame(CostShareRule::NoCharge, $benefits->for(HealthService::Preventive)->rule);
        $this->assertSame(CostShareRule::DeductibleThenCoinsurance, $benefits->for(HealthService::Specialist)->rule);
        $this->assertSame([], $benefits->exceptions());
    }

    public function test_unknown_keys_and_rules_are_dropped_rather_than_thrown_on(): void
    {
        $benefits = HealthBenefits::fromArray([
            'astrology' => ['rule' => 'copay', 'copay' => 5],
            'specialist' => ['rule' => 'bribe'],
            'primary_care' => ['rule' => 'copay', 'copay' => '20'],
        ]);

        $this->assertSame(CostShareRule::DeductibleThenCoinsurance, $benefits->for(HealthService::Specialist)->rule);
        $this->assertSame(20.0, $benefits->for(HealthService::PrimaryCare)->copay);
        $this->assertSame(['primary_care'], array_keys($benefits->exceptions()));
    }

    public function test_a_row_without_coinsurance_follows_the_plans_own_rate(): void
    {
        $benefits = HealthBenefits::fromArray(['imaging' => ['rule' => 'deductible_then_coinsurance', 'coinsurance_pct' => null]]);

        $this->assertSame(0.3, $benefits->for(HealthService::Imaging)->coinsuranceRate(30));
        $this->assertSame([], $benefits->exceptions());
    }

    public function test_dental_and_vision_are_never_covered_whatever_is_stored(): void
    {
        $benefits = HealthBenefits::fromArray(['dental' => ['rule' => 'no_charge']]);

        $this->assertSame(CostShareRule::NotCovered, $benefits->for(HealthService::Dental)->rule);
        $this->assertArrayNotHasKey('dental', $benefits->toArray());
    }

    public function test_storage_writes_every_medical_row(): void
    {
        $this->assertSame(
            array_map(fn (HealthService $s) => $s->value, HealthService::medical()),
            array_keys(HealthBenefits::defaults()->toArray()),
        );
    }
}
