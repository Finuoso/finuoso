<?php

namespace Tests\Unit;

use App\Enums\AccountType;
use PHPUnit\Framework\TestCase;

/**
 * A credit card's negative balance is its normal state (money owed), so only a
 * positive figure there is the unusual case worth flagging — everything else keeps
 * the plain negative-is-red reading. See AccountType::balanceColorClass().
 */
class AccountTypeTest extends TestCase
{
    public function test_credit_card_flags_a_positive_balance_not_a_negative_one(): void
    {
        $this->assertSame('', AccountType::CreditCard->balanceColorClass(-500.0));
        $this->assertSame('', AccountType::CreditCard->balanceColorClass(0.0));
        $this->assertSame('text-warning-emphasis', AccountType::CreditCard->balanceColorClass(25.0));
    }

    public function test_every_other_type_flags_a_negative_balance(): void
    {
        foreach (AccountType::cases() as $type) {
            if ($type === AccountType::CreditCard) {
                continue;
            }

            $this->assertSame('text-danger', $type->balanceColorClass(-100.0), "{$type->value} should flag a negative balance");
            $this->assertSame('', $type->balanceColorClass(100.0), "{$type->value} should not flag a positive balance");
            $this->assertSame('', $type->balanceColorClass(0.0), "{$type->value} should not flag a zero balance");
        }
    }
}
