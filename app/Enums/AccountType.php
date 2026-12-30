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
    /** Money borrowed and paid down: a mortgage, a car or student loan, a home equity line. */
    case Loan = 6;

    public function label(): string
    {
        return match ($this) {
            self::Checking => 'Checking',
            self::Savings => 'Savings',
            self::CreditCard => 'Credit Card',
            self::Cash => 'Cash',
            self::Investment => 'Investment',
            self::Other => 'Other',
            self::Loan => 'Loan',
        };
    }

    /**
     * Can hold a positive balance worth counting as money on hand.
     *
     * Other answers yes to both this and canBeOwed(): a brokerage account and a
     * home equity line from before the Loan type are both typed Other, so the
     * type cannot rule either out.
     */
    public function canBeAsset(): bool
    {
        return ! $this->isLiability();
    }

    /**
     * The money a budget is spent from day to day. A transfer's category is read
     * from this side: To Savings goes up as money leaves checking and down as it
     * comes back (the category side rule in docs/transfer-rules.md).
     */
    public function isEveryday(): bool
    {
        return $this === self::Checking || $this === self::Cash;
    }

    /** What the transaction dialog has to know of an account to word its note on a transfer's category. */
    public function transferKind(): string
    {
        return match (true) {
            $this->isEveryday() => 'everyday',
            $this === self::Savings => 'savings',
            $this === self::CreditCard => 'card',
            default => '',
        };
    }

    /**
     * Money owed and nothing else, so a balance is entered as the amount owed
     * and stored negative, and never counts as cash or savings.
     */
    public function isLiability(): bool
    {
        return $this === self::CreditCard || $this === self::Loan;
    }

    /**
     * The best reading of an account's name, for a feed whose provider does not
     * say what the account is (SimpleFIN). A provider that does say is believed
     * instead (ProviderAccount::$type). Loans are asked before cards because
     * "Home Equity Line of Credit" is not a card, and a credit union is not one
     * either.
     */
    public static function guessFromName(string $name): self
    {
        return match (true) {
            (bool) preg_match('/\b(?:mortgage|heloc|loans?|home equity|line of credit)\b/i', $name) => self::Loan,
            (bool) preg_match('/\bhsa\b|health savings/i', $name) => self::Other,
            (bool) preg_match('/\b(?:401\s*\(?k\)?|403\s*\(?b\)?|457\s*\(?b\)?|(?:roth|sep|simple)?\s*ira|roth|brokerage|investments?)(?!\w)/i', $name) => self::Investment,
            (bool) preg_match('/checking|cash management/i', $name) => self::Checking,
            (bool) preg_match('/saving|money market|certificate of deposit|\bcd\b/i', $name) => self::Savings,
            (bool) preg_match('/credit(?!\s+union)/i', $name) => self::CreditCard,
            default => self::Checking,
        };
    }

    /** Can carry a balance owed. */
    public function canBeOwed(): bool
    {
        return $this->isLiability() || $this === self::Other;
    }

    /**
     * CSS class for a balance shown as this account's own. A liability account's
     * negative balance is its normal state (money owed), so only a positive figure
     * there is the unusual case worth flagging — everything else keeps the plain
     * negative-is-red reading.
     */
    public function balanceColorClass(float $balance): string
    {
        return $this->isLiability()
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
            self::Loan => 'Oth L',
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
            self::CreditCard, self::Loan => 'Pmt',
            default => '+',
        };
    }
}
