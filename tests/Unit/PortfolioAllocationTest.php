<?php

namespace Tests\Unit;

use App\Enums\AssetClass;
use App\Support\PortfolioAllocation;
use PHPUnit\Framework\TestCase;

class PortfolioAllocationTest extends TestCase
{
    public function test_a_mix_reports_its_weights_and_shares(): void
    {
        $mix = PortfolioAllocation::make(50, 30, 20);

        $this->assertSame(50.0, $mix->weight(AssetClass::Stocks));
        $this->assertSame(0.3, $mix->share(AssetClass::Bonds));
        $this->assertSame('50/30/20', $mix->shorthand());
    }

    /**
     * Normalizing is the degrade for a blob already on disk — an old rounding
     * must not make a projection throw. The *form* refuses a mix that does not
     * add up, so nothing silently rescales what somebody just typed.
     */
    public function test_weights_are_normalized_to_a_hundred(): void
    {
        $mix = PortfolioAllocation::make(1, 1, 2);

        $this->assertSame('25/25/50', $mix->shorthand());
        $this->assertEqualsWithDelta(100.0, array_sum($mix->toArray()), 0.01);
    }

    public function test_a_missing_blob_is_no_allocation_rather_than_an_empty_one(): void
    {
        $this->assertNull(PortfolioAllocation::fromArray(null));
        $this->assertNull(PortfolioAllocation::fromArray([]));
        $this->assertNull(PortfolioAllocation::fromArray(['stocks' => 0, 'bonds' => 0, 'cash' => 0]));
    }

    /**
     * Read-tolerance: a blob written by another release is read by this one.
     * Unknown keys are dropped and missing ones read as zero, so a fourth asset
     * class later needs no migration and no backfill.
     */
    public function test_an_unknown_key_is_dropped_and_a_missing_one_reads_as_zero(): void
    {
        $mix = PortfolioAllocation::fromArray([
            'stocks' => 60,
            'bonds' => 40,
            'property' => 25,
        ]);

        $this->assertSame('60/40/0', $mix->shorthand());
    }

    public function test_a_malformed_blob_reads_as_no_allocation(): void
    {
        $this->assertNull(PortfolioAllocation::fromArray(['stocks' => 'lots', 'bonds' => null]));
    }

    public function test_a_negative_weight_is_refused_rather_than_subtracted(): void
    {
        $mix = PortfolioAllocation::fromArray(['stocks' => 100, 'bonds' => -50, 'cash' => 0]);

        $this->assertSame('100/0/0', $mix->shorthand());
    }

    public function test_equality_tolerates_rounding_but_not_a_real_difference(): void
    {
        $mix = PortfolioAllocation::make(50, 50, 0);

        $this->assertTrue($mix->equals(PortfolioAllocation::make(50, 50, 0)));
        $this->assertFalse($mix->equals(PortfolioAllocation::make(60, 40, 0)));
        $this->assertFalse($mix->equals(null));
    }

    public function test_the_shorthand_rounds_for_reading(): void
    {
        $this->assertSame('33/33/33', PortfolioAllocation::make(1, 1, 1)->shorthand());
    }
}
