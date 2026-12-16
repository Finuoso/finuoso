<?php

namespace App\Enums;

enum InsuranceLineItemLink: string
{
    /** Per-year payoff balance of one DebtAccount (requires linked_id). */
    case DebtAccount = 'debt_account';

    /** Live balance of one ledger Account — owed or on hand, per the kind (requires linked_id). */
    case Account = 'account';

    /** Combined projected value of every retirement account (no linked_id). */
    case RetirementTotal = 'retirement_total';

    /** Annual drawdown from retirement savings, $0 until the retirement year (no linked_id). */
    case RetirementIncome = 'retirement_income';

    public function label(): string
    {
        return match ($this) {
            self::DebtAccount => 'Debt payoff balance',
            self::Account => 'Account balance',
            self::RetirementTotal => 'All retirement accounts',
            self::RetirementIncome => 'Retirement drawdown income',
        };
    }

    public function requiresId(): bool
    {
        return $this === self::DebtAccount || $this === self::Account;
    }

    /**
     * Which line-item kinds this source may back.
     *
     * A link is a *value source with a shape*; a kind is *how a value is
     * counted*. The invariant behind this table is that a **balance** can only
     * feed a kind charged in the year of death, and a **flow** is what a
     * cumulative kind sums — suffix-summing a balance counts the same dollars
     * once per remaining year, which is how an alternate income linked to a
     * retirement balance used to subtract several times the money that existed.
     *
     * Deliberately an explicit table rather than a derivation over
     * isCumulative()/isSubtracted(): that derivation admits
     * CostAtDeath => DebtAccount, which is nonsense. InsuranceLineItemLinkTest
     * pins the invariant instead, so the table cannot drift from it.
     *
     * @return list<InsuranceLineItemKind>
     */
    public function kinds(): array
    {
        return match ($this) {
            self::DebtAccount => [InsuranceLineItemKind::Liability],
            // The one two-sided source: the kind picks the direction, and the
            // picker only offers accounts whose type can sit on that side.
            self::Account => [InsuranceLineItemKind::Liability, InsuranceLineItemKind::Asset],
            self::RetirementTotal => [InsuranceLineItemKind::Asset],
            self::RetirementIncome => [InsuranceLineItemKind::AlternateIncome],
        };
    }

    public function servesKind(InsuranceLineItemKind $kind): bool
    {
        return in_array($kind, $this->kinds(), true);
    }

    /**
     * The sources a kind may draw from — the same table read the other way.
     *
     * Feeds both the modal's picker and the controller's Rule::enum()->only(),
     * so the two cannot disagree about what is offered and what is accepted.
     *
     * @return list<self>
     */
    public static function forKind(InsuranceLineItemKind $kind): array
    {
        return array_values(array_filter(
            self::cases(),
            fn (self $link) => $link->servesKind($kind),
        ));
    }

    /**
     * A stock figure for one year, rather than a per-year flow.
     *
     * Exists to state the invariant kinds() is built on; nothing branches on it
     * outside the test that pins it.
     */
    public function isBalance(): bool
    {
        return $this !== self::RetirementIncome;
    }

    /**
     * Whether the source supplies its own start year.
     *
     * A drawdown already begins at the retirement year, so a line item's
     * start_year/end_year window would be a second, quieter answer to the same
     * question. The modal hides the window for such a link and the projector
     * ignores it.
     */
    public function ownsTiming(): bool
    {
        return $this === self::RetirementIncome;
    }

    /**
     * What this source *is*, in the user's terms.
     *
     * Drawn under the needs modal's link picker, swapping as the selection
     * changes — the shape InsuranceLineItemKind::description() already has,
     * carried to the browser as a data attribute so no Blade or JS holds a copy.
     */
    public function description(): string
    {
        return match ($this) {
            self::DebtAccount => 'Follows a debt-advisor account\'s payoff schedule: what is still owed on it at the start of each year, reaching zero when it is paid off.',
            self::Account => 'Follows a ledger account\'s balance, carried flat across the horizon — what is owed on it for a liability, what is in it for an asset.',
            self::RetirementTotal => 'The combined projected value of every retirement account in the year of death, with contributions stopping at your retirement age. Pre-tax accounts count after your retirement tax rate, as on the retirement page.',
            self::RetirementIncome => 'A yearly drawdown from your retirement savings: nothing until the year you retire, then a share of the projected balance, after your retirement tax rate on pre-tax accounts, every year after.',
        };
    }
}
