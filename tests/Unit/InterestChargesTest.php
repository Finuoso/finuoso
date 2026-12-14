<?php

namespace Tests\Unit;

use App\Support\InterestCharges;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class InterestChargesTest extends TestCase
{
    /** @return array<string, array{string}> */
    public static function issuerSpellings(): array
    {
        return [
            'purchases' => ['INTEREST CHARGE ON PURCHASES'],
            'charged to' => ['INTEREST CHARGED TO STANDARD PURCH'],
            'colon' => ['INTEREST CHARGE:PURCHASES'],
            'purchase first' => ['PURCHASE INTEREST CHARGE'],
            'cash advance' => ['CASH ADVANCE INTEREST'],
            'balance transfer' => ['Balance Transfer Interest'],
            'finance charge' => ['FINANCE CHARGE'],
            'pay over time' => ['Interest Charge on Pay Over Time Purchases'],
        ];
    }

    #[DataProvider('issuerSpellings')]
    public function test_an_issuers_interest_line_is_recognized(string $payee): void
    {
        $this->assertTrue(InterestCharges::isInterestPayee($payee));
    }

    /** @return array<string, array{?string}> */
    public static function notInterest(): array
    {
        return [
            'interest earned' => ['INTEREST PAYMENT'],
            'monthly interest paid' => ['Monthly Interest Paid'],
            'a merchant' => ['Amazon.com'],
            'a fee' => ['ANNUAL MEMBERSHIP FEE'],
            'no payee' => [null],
        ];
    }

    #[DataProvider('notInterest')]
    public function test_other_payees_are_not(?string $payee): void
    {
        $this->assertFalse(InterestCharges::isInterestPayee($payee));
    }

    public function test_a_category_named_for_interest_is_recognized_however_it_is_spelled(): void
    {
        foreach (['Interest', 'Credit Card Interest', 'Finance Charges', 'Interest & Finance Charges', 'interest charged'] as $name) {
            $this->assertTrue(InterestCharges::isInterestCategory($name), $name);
        }

        $this->assertFalse(InterestCharges::isInterestCategory('Bank Fees'));
        $this->assertFalse(InterestCharges::isInterestCategory('Credit Card Payment'));
    }
}
