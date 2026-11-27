<?php

namespace Tests\Unit;

use App\Enums\BudgetAmountDisplay;
use PHPUnit\Framework\TestCase;

class BudgetAmountDisplayTest extends TestCase
{
    public function test_annual_leaves_the_stored_amount_unchanged(): void
    {
        $this->assertSame(1200.0, BudgetAmountDisplay::Annual->fromStored(1200.0));
    }

    public function test_monthly_divides_the_stored_amount_by_twelve(): void
    {
        $this->assertSame(100.0, BudgetAmountDisplay::Monthly->fromStored(1200.0));
    }

    public function test_monthly_conversion_is_not_always_a_round_number(): void
    {
        $this->assertEqualsWithDelta(83.33, BudgetAmountDisplay::Monthly->fromStored(1000.0), 0.01);
    }
}
