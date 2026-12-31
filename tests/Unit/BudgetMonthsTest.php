<?php

namespace Tests\Unit;

use App\Support\BudgetMonths;
use PHPUnit\Framework\TestCase;

/** The budget-by-month rule's arithmetic, away from any bill. */
class BudgetMonthsTest extends TestCase
{
    public function test_a_line_with_nothing_dated_is_a_twelfth_a_month(): void
    {
        $months = BudgetMonths::even([1 => '1000.00']);

        $this->assertFalse($months->isUneven(1));
        $this->assertSame(1000 / 12, $months->month(1, 7));
        $this->assertSame(1000.0 * 5 / 12, $months->over(1, [1, 2, 3, 8, 9]));
        $this->assertSame([0.0, 0.0], [$months->annual(9), $months->month(9, 1)], 'a line with no budget');
    }

    public function test_the_same_amount_every_month_leaves_the_line_even(): void
    {
        $this->assertFalse(BudgetMonths::dated([1 => 1200], [1 => array_fill(1, 12, 15.99)])->isUneven(1));
    }

    public function test_dated_amounts_sit_in_their_months_and_the_rest_is_spread(): void
    {
        $months = BudgetMonths::dated([1 => 3600], [1 => [3 => 2400.0]]);

        $this->assertEqualsWithDelta(2500.0, $months->month(1, 3), 0.001);
        $this->assertEqualsWithDelta(100.0, $months->month(1, 4), 0.001);
        $this->assertEqualsWithDelta(2700.0, $months->over(1, [1, 2, 3]), 0.001);
        $this->assertEqualsWithDelta(3600.0, $months->over(1, range(1, 12)), 0.001);
    }

    public function test_dates_worth_more_than_the_budget_share_it(): void
    {
        $months = BudgetMonths::dated([1 => 1000], [1 => [2 => 900.0, 8 => 600.0]]);

        $this->assertEqualsWithDelta(600.0, $months->month(1, 2), 0.001);
        $this->assertEqualsWithDelta(400.0, $months->month(1, 8), 0.001);
        $this->assertEqualsWithDelta(0.0, $months->month(1, 5), 0.001);
    }

    public function test_the_months_in_cents_add_up_to_the_budget(): void
    {
        foreach ([BudgetMonths::even([1 => 1000]), BudgetMonths::dated([1 => 1000], [1 => [2 => 100.0, 5 => 333.33]]), BudgetMonths::dated([1 => 700], [1 => [4 => 800.0]])] as $months) {
            $this->assertSame($months->annual(1) === 1000.0 ? 1000.0 : 700.0, round(array_sum($months->cents(1)), 2));
        }

        $this->assertSame(83.37, BudgetMonths::even([1 => 1000])->cents(1)[12]);
        $this->assertSame(0.0, $months->cents(1)[12], 'the remainder never lands in an empty month');
    }
}
