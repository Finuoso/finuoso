<?php

namespace App\Enums;

/**
 * The two products that arrive in the mail proposing to fix the same debt.
 *
 * They are genuinely different questions and the analyzer answers both on one
 * axis, so this enum exists to supply the *nouns* — nothing else. A balance
 * transfer has a promotional window with a cliff at the end of it; a
 * consolidation loan has a term and a fixed rate and no cliff at all. What they
 * share is the shape of the comparison: stay where you are, or take this, and
 * either way you pay the same each month.
 *
 * Deliberately not a class-per-kind. Everything that actually differs between
 * them is already expressed as plan actions — a transfer is one BalanceTransfer,
 * a loan is a NewDebt paired with a LumpSum that spends its proceeds — so a
 * polymorphic hierarchy here would carry only these strings.
 */
enum OfferKind: string
{
    case BalanceTransfer = 'balance_transfer';

    case ConsolidationLoan = 'consolidation_loan';

    public function label(): string
    {
        return match ($this) {
            self::BalanceTransfer => 'Balance transfer',
            self::ConsolidationLoan => 'Consolidation loan',
        };
    }

    /** How the verdict refers to the offer in running text. */
    public function noun(): string
    {
        return match ($this) {
            self::BalanceTransfer => 'transfer',
            self::ConsolidationLoan => 'loan',
        };
    }

    /** The alternative course's name on the chart and in the table. */
    public function courseLabel(): string
    {
        return match ($this) {
            self::BalanceTransfer => 'Take the transfer',
            self::ConsolidationLoan => 'Take the loan',
        };
    }

    /**
     * What the "pay enough to be done with it" payment is aiming at. A promo
     * has a deadline the offer sets; a loan's term already *is* that payment,
     * so the phrase has to change with the product.
     */
    public function clearingLabel(): string
    {
        return match ($this) {
            self::BalanceTransfer => 'Clears the promotion',
            self::ConsolidationLoan => "The loan's own payment",
        };
    }
}
