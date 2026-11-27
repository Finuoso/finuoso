<?php

namespace Tests\Unit;

use App\Support\Money;
use PHPUnit\Framework\TestCase;

class MoneyTest extends TestCase
{
    public function test_it_formats_as_a_plain_two_place_decimal(): void
    {
        $this->assertSame('1234.50', Money::plain('1234.5'));
        $this->assertSame('-50.00', Money::plain(-50));
        $this->assertSame('0.00', Money::plain(null));
    }

    public function test_it_folds_negative_zero(): void
    {
        // The whole reason this exists: _grid.blade.php decides a cell's ledger
        // variance by comparing two producers' strings, and "-0.00" against
        // "0.00" would paint a dashed border and a hint over nothing.
        $this->assertSame('0.00', Money::plain(-0.004));
        $this->assertSame('0.00', Money::plain(-0.0));
    }

    public function test_it_abbreviates_for_a_narrow_widget(): void
    {
        $this->assertSame('$0', Money::compact(0));
        $this->assertSame('$950', Money::compact(950.4));
        $this->assertSame('$1K', Money::compact(1000));
        $this->assertSame('$1.2K', Money::compact(1234));
        $this->assertSame('$278K', Money::compact(278400));
        $this->assertSame('$1.2M', Money::compact(1234567));
        $this->assertSame('$12M', Money::compact(12345678));
        $this->assertSame('-$1.2M', Money::compact(-1234567));
    }

    public function test_it_rounds_before_choosing_the_unit(): void
    {
        // 999,950 is 999.95K, which rounds to 1,000K — one unit up instead.
        $this->assertSame('$1M', Money::compact(999950));
        $this->assertSame('$1K', Money::compact(999.6));
    }
}
