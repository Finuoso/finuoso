<?php

namespace Tests\Unit;

use App\Support\ChargeNotice;
use App\Support\ChargeObservation;
use Tests\TestCase;

class ChargeNoticeTest extends TestCase
{
    private function observation(float $interestLeftOut): ChargeObservation
    {
        // A card still being paid down: $300 a month charged, the balance
        // falling from $3,000 to $2,400.
        return ChargeObservation::make(
            accountId: 1,
            months: array_map(fn (int $m) => ['month' => "2026-0{$m}", 'label' => "M{$m}", 'charged' => 300.0], range(1, 6)),
            grossCharges: 1800,
            openingOwed: 3000,
            closingOwed: 2400,
            topCategories: [['name' => 'Groceries', 'total' => 1800]],
            windowStart: '2026-01-01',
            windowEnd: '2026-06-30',
            interestLeftOut: $interestLeftOut,
        );
    }

    public function test_a_reading_names_the_interest_it_left_out(): void
    {
        $notice = ChargeNotice::forObservation($this->observation(270));

        $this->assertSame('info', $notice->level);
        $this->assertStringContainsString('leaves out the $270.00 of interest charged', $notice->caveat);
    }

    public function test_no_interest_recognized_means_no_caveat(): void
    {
        // Nothing was left out, so there is nothing to explain.
        $this->assertNull(ChargeNotice::forObservation($this->observation(0))->caveat);
    }
}
