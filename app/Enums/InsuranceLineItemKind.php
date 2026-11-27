<?php

namespace App\Enums;

enum InsuranceLineItemKind: string
{
    case CostAtDeath = 'cost_at_death';
    case Liability = 'liability';
    case OngoingCost = 'ongoing_cost';
    case Asset = 'asset';
    case AlternateIncome = 'alternate_income';

    public function label(): string
    {
        return match ($this) {
            self::CostAtDeath => 'Cost at death',
            self::Liability => 'Liability',
            self::OngoingCost => 'Ongoing cost',
            self::Asset => 'Asset',
            self::AlternateIncome => 'Alternate income',
        };
    }

    /**
     * What this kind *is*, in the user's terms, with examples.
     *
     * Drawn by the needs-analysis line-item modal alone, under the Kind picker,
     * where it swaps as the selection changes. Kind is the most consequential
     * field in that form — it decides both the sign and whether a figure is
     * charged once or every year — and the picker used to explain all five cases
     * in one static paragraph the user had to find themselves in.
     *
     * Say what belongs in the kind; leave how it is counted to effect(), which
     * derives that from the predicates below rather than restating it here.
     */
    public function description(): string
    {
        return match ($this) {
            self::CostAtDeath => 'A one-off expense your family faces in the year of death — funeral and burial, final medical bills, estate settlement, taxes.',
            self::Liability => 'A debt still owed in the year of death that the payout has to clear — a mortgage, a car loan, a credit-card balance.',
            self::OngoingCost => 'A cost your family keeps paying every year after the death — living expenses, childcare, tuition, health premiums.',
            self::Asset => 'Money already on hand in the year of death that the family can use instead of insurance — savings, investments, retirement balances.',
            self::AlternateIncome => 'Income your family would still receive each year after the death — a surviving partner\'s salary, survivor benefits, a pension.',
        };
    }

    /**
     * How the projector counts this kind, in one line, under description().
     *
     * Derived from isCumulative() and isSubtracted() rather than written per
     * case, so the copy cannot drift from InsuranceNeedsProjector's arithmetic
     * when a kind is added or one of the predicates moves.
     *
     * It speaks only about *when* a figure is counted and which way it pushes.
     * Growing and accumulating are independent — a cost at death is charged once
     * and still compounds with growth_pct — so this must never be read as saying
     * a non-cumulative kind holds the same figure in every year.
     */
    public function effect(): string
    {
        return match (true) {
            $this->isCumulative() && $this->isSubtracted() => 'Reduces the need, counted for the year of death and every year after it.',
            $this->isCumulative() => 'Adds to the need, counted for the year of death and every year after it.',
            $this->isSubtracted() => 'Reduces the need in the year of death only.',
            default => 'Adds to the need in the year of death only.',
        };
    }

    public function sectionHeading(): string
    {
        return match ($this) {
            self::CostAtDeath => 'Costs at death',
            self::Liability => 'Liabilities (balance owed that year)',
            self::OngoingCost => 'Ongoing annual costs (running total from this year)',
            self::Asset => 'Assets available',
            self::AlternateIncome => 'Alternate income (running total from this year)',
        };
    }

    public function totalLabel(): string
    {
        return match ($this) {
            self::CostAtDeath => 'Total costs at death',
            self::Liability => 'Total liabilities',
            self::OngoingCost => 'Ongoing costs (cumulative)',
            self::Asset => 'Total assets',
            self::AlternateIncome => 'Alternate income (cumulative)',
        };
    }

    /** Summed from the death year through the horizon end (vs. that year only). */
    public function isCumulative(): bool
    {
        return $this === self::OngoingCost || $this === self::AlternateIncome;
    }

    /** Reduces the insurance need instead of adding to it. */
    public function isSubtracted(): bool
    {
        return $this === self::Asset || $this === self::AlternateIncome;
    }
}
