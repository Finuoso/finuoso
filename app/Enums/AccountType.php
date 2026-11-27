<?php

namespace App\Enums;

enum AccountType: int
{
    case Checking = 0;
    case Savings = 1;
    case CreditCard = 2;
    case Cash = 3;
    case Investment = 4;
    case Other = 5;

    public function label(): string
    {
        return match ($this) {
            self::Checking => 'Checking',
            self::Savings => 'Savings',
            self::CreditCard => 'Credit Card',
            self::Cash => 'Cash',
            self::Investment => 'Investment',
            self::Other => 'Other',
        };
    }

    /**
     * Can hold a positive balance worth counting as money on hand.
     *
     * Other answers yes to both this and canBeOwed(): a brokerage account and a
     * HELOC are both typed Other, so the type cannot rule either out.
     */
    public function canBeAsset(): bool
    {
        return $this !== self::CreditCard;
    }

    /** Can carry a balance owed. */
    public function canBeOwed(): bool
    {
        return $this === self::CreditCard || $this === self::Other;
    }

    /**
     * CSS class for a balance shown as this account's own. A liability account's
     * negative balance is its normal state (money owed), so only a positive figure
     * there is the unusual case worth flagging — everything else keeps the plain
     * negative-is-red reading.
     */
    public function balanceColorClass(float $balance): string
    {
        return $this === self::CreditCard
            ? ($balance > 0 ? 'text-warning-emphasis' : '')
            : ($balance < 0 ? 'text-danger' : '');
    }

    /**
     * The QIF `!Type:` header this account exports under.
     *
     * Investment maps to `Oth A` rather than `Invst` on purpose: a QIF investment
     * record demands an action field (Buy/Sell/Div/…) and a security name, and a
     * Finuoso transaction is a plain dated cash movement with no lot behind it. An
     * `Invst` header over records that carry no `N` action reads as a corrupt file;
     * `Oth A` reads as exactly what we have.
     */
    public function qifType(): string
    {
        return match ($this) {
            self::Checking, self::Savings => 'Bank',
            self::CreditCard => 'CCard',
            self::Cash => 'Cash',
            self::Investment, self::Other => 'Oth A',
        };
    }

    /** Verb for a money-out transaction, shown on the ledger's amount-direction dropdown. */
    public function outflowLabel(): string
    {
        return match ($this) {
            self::CreditCard => 'Chg',
            default => '−',
        };
    }

    /** Verb for a money-in transaction, shown on the ledger's amount-direction dropdown. */
    public function inflowLabel(): string
    {
        return match ($this) {
            self::CreditCard => 'Pmt',
            default => '+',
        };
    }
}
