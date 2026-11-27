<?php

namespace App\Enums;

/**
 * Which vocabulary the app uses for the three cash-flow sections (Settings →
 * General). The app used to speak both dialects at once — "Cash In / Cash Out"
 * as section headings, "Income / Expense" in the category selects — so this is
 * as much about picking one as it is about preference.
 *
 * Two forms per term, because the same section reads differently as a heading
 * over a list than as one option in a picker: "Expenses" vs "Expense".
 */
enum CashFlowTerms: string
{
    case CashInOut = 'cash_in_out';

    case IncomeExpense = 'income_expense';

    public function label(): string
    {
        return match ($this) {
            self::CashInOut => 'Cash In / Cash Out',
            self::IncomeExpense => 'Income / Expense',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::CashInOut => 'Money movement, the way a cash-flow statement reads.',
            self::IncomeExpense => 'The accounting terms, the way a budget usually reads.',
        };
    }

    /**
     * Heading form: names a whole section, so it is plural where English allows.
     */
    public function heading(CashFlow $flow): string
    {
        return match ($flow) {
            CashFlow::Income => $this === self::CashInOut ? 'Cash In' : 'Income',
            CashFlow::Expense => $this === self::CashInOut ? 'Cash Out' : 'Expenses',
            CashFlow::Transfer => 'Transfers',
        };
    }

    /**
     * The label on a section's totals row. Its own form because the cash-flow
     * dialect totals "Inflow / Outflow" rather than repeating the heading.
     */
    public function total(CashFlow $flow): string
    {
        return match ($flow) {
            CashFlow::Income => $this === self::CashInOut ? 'Total Inflow' : 'Total Income',
            CashFlow::Expense => $this === self::CashInOut ? 'Total Outflow' : 'Total Expenses',
            CashFlow::Transfer => 'Total Transfers',
        };
    }

    /**
     * Singular form: one option in a picker, one cell in a table.
     */
    public function noun(CashFlow $flow): string
    {
        return match ($flow) {
            CashFlow::Income => $this === self::CashInOut ? 'Cash In' : 'Income',
            CashFlow::Expense => $this === self::CashInOut ? 'Cash Out' : 'Expense',
            CashFlow::Transfer => 'Transfer',
        };
    }
}
