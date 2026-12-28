<?php

namespace Tests\Unit;

use App\Enums\AccountType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * A credit card's or a loan's negative balance is its normal state (money owed), so
 * only a positive figure there is the unusual case worth flagging — everything else keeps
 * the plain negative-is-red reading. See AccountType::balanceColorClass().
 */
class AccountTypeTest extends TestCase
{
    public function test_a_liability_flags_a_positive_balance_not_a_negative_one(): void
    {
        foreach ([AccountType::CreditCard, AccountType::Loan] as $type) {
            $this->assertSame('', $type->balanceColorClass(-500.0));
            $this->assertSame('', $type->balanceColorClass(0.0));
            $this->assertSame('text-warning-emphasis', $type->balanceColorClass(25.0));
        }
    }

    public function test_a_loan_is_owed_and_never_money_on_hand(): void
    {
        $this->assertTrue(AccountType::Loan->isLiability());
        $this->assertTrue(AccountType::Loan->canBeOwed());
        $this->assertFalse(AccountType::Loan->canBeAsset());
        $this->assertSame('Oth L', AccountType::Loan->qifType());
    }

    #[DataProvider('names')]
    public function test_a_name_is_read_for_a_provider_that_does_not_say(string $name, AccountType $expected): void
    {
        $this->assertSame($expected, AccountType::guessFromName($name));
    }

    /** @return array<string, array{string, AccountType}> */
    public static function names(): array
    {
        return collect([
            'TOTAL CHECKING (3282)' => AccountType::Checking,
            'Credit Union Checking' => AccountType::Checking,
            'Blue Federal Credit Union' => AccountType::Checking,
            'Cash Management' => AccountType::Checking,
            'Premier Savings' => AccountType::Savings,
            'Money Market' => AccountType::Savings,
            '12 Month CD' => AccountType::Savings,
            'Cash Rewards Credit Card' => AccountType::CreditCard,
            'Home Equity Line of Credit' => AccountType::Loan,
            'Mortgage' => AccountType::Loan,
            'Student Loan' => AccountType::Loan,
            'Auto Loan' => AccountType::Loan,
            'Acme 401(k)' => AccountType::Investment,
            'Roth IRA' => AccountType::Investment,
            'Individual Brokerage' => AccountType::Investment,
            'Health Savings Account' => AccountType::Other,
            'Miranda Family' => AccountType::Checking,
        ])->map(fn (AccountType $type, string $name) => [$name, $type])->all();
    }

    public function test_every_other_type_flags_a_negative_balance(): void
    {
        foreach (AccountType::cases() as $type) {
            if ($type->isLiability()) {
                continue;
            }

            $this->assertSame('text-danger', $type->balanceColorClass(-100.0), "{$type->value} should flag a negative balance");
            $this->assertSame('', $type->balanceColorClass(100.0), "{$type->value} should not flag a positive balance");
            $this->assertSame('', $type->balanceColorClass(0.0), "{$type->value} should not flag a zero balance");
        }
    }
}
