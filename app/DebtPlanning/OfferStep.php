<?php

namespace App\DebtPlanning;

use App\Enums\OfferKind;

/**
 * The middle screens of the offer analyzer's walk-through (OfferWizard), in the
 * order the questions are easiest to answer: which balances, what the offer
 * says, the rate it does not say, and last the optional cash.
 *
 * The rate has a screen of its own because it decides the answer more than the
 * fee does (the transfer analyzer rule in docs/debt-rules.md), and one box among
 * a dozen was the wrong weight for it.
 */
enum OfferStep: string
{
    case Balances = 'balances';
    case Terms = 'terms';
    case Rate = 'rate';
    case Cash = 'cash';

    /** How the Next button names the step ("Next: the loan's rate"). */
    public function label(OfferKind $kind): string
    {
        return match ($this) {
            self::Balances => 'the balances',
            self::Terms => $kind === OfferKind::ConsolidationLoan ? 'the loan' : 'the offer',
            self::Rate => $kind === OfferKind::ConsolidationLoan ? "the loan's rate" : 'the rate afterwards',
            self::Cash => 'cash up front',
        };
    }

    /** The screen's own heading. */
    public function heading(OfferKind $kind): string
    {
        return match ($this) {
            self::Balances => 'Which balances would it move?',
            self::Terms => $kind === OfferKind::ConsolidationLoan ? 'The loan' : 'The offer',
            self::Rate => $kind === OfferKind::ConsolidationLoan ? "The loan's rate" : 'The rate after the promotion',
            self::Cash => 'Cash up front',
        };
    }

    /**
     * The fields this screen renders as real inputs for this kind, which is
     * exactly what it must not also carry (wizards/_carry).
     *
     * @return list<string>
     */
    public function fields(OfferKind $kind): array
    {
        $loan = $kind === OfferKind::ConsolidationLoan;

        return match ($this) {
            self::Balances => ['sources'],
            self::Terms => $loan
                ? ['name', 'fee_pct', 'fee_min', 'fee_max', 'term_months']
                : ['name', 'fee_pct', 'fee_min', 'fee_max', 'promo_months', 'promo_apr_pct', 'credit_limit'],
            self::Rate => $loan ? ['goto_apr_pct'] : ['goto_apr_pct', 'deferred_interest'],
            self::Cash => ['lump_sum'],
        };
    }
}
