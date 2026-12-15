<?php

namespace App\Enums;

/**
 * How a retirement account's withdrawals are taxed, as far as the planner
 * needs to know: whether income tax is still owed on the way out.
 *
 * Pre-tax (a traditional 401(k) or IRA) owes it, so the planner applies the
 * plan's effective tax rate in retirement to that account's share of the pot
 * (the retirement-tax rule in docs/retirement-rules.md). Roth money has paid
 * it already, and a taxable brokerage account owes tax only on its gains,
 * which a flat rate on the whole withdrawal would overstate, so neither is
 * taxed here. Brackets are not modelled.
 */
enum RetirementTaxTreatment: string
{
    case PreTax = 'pre_tax';
    case Roth = 'roth';
    case Taxable = 'taxable';

    public function label(): string
    {
        return match ($this) {
            self::PreTax => 'Pre-tax (traditional 401(k), 403(b), IRA)',
            self::Roth => 'Roth (tax already paid)',
            self::Taxable => 'Taxable brokerage',
        };
    }

    /** Whether income tax is owed on withdrawals, at the plan's effective rate. */
    public function taxedOnWithdrawal(): bool
    {
        return $this === self::PreTax;
    }
}
