<?php

namespace Tests\Support;

use App\Enums\CashFlow;
use App\Models\Budget;
use App\Models\Category;
use App\Models\TrackingEntry;

/**
 * One line of a household's history in one call: its budgets by year and its
 * tracked months by year. Expects the test to hold the signed-in `$user`.
 */
trait BuildsBudgetHistory
{
    /**
     * @param  array<int, float>  $budgets  year => annual amount
     * @param  array<int, array<int, float>>  $tracked  year => [month => amount]
     */
    protected function historyLine(string $name, CashFlow $flow, array $budgets, array $tracked): Category
    {
        $category = Category::factory()->for($this->user)->create(['name' => $name, 'cash_flow' => $flow, 'group_name' => 'Home']);

        foreach ($budgets as $year => $amount) {
            Budget::factory()->for($this->user)->create(['category_id' => $category->id, 'year' => $year, 'amount' => $amount]);
        }

        foreach ($tracked as $year => $months) {
            foreach ($months as $month => $amount) {
                TrackingEntry::factory()->for($this->user)->create([
                    'category_id' => $category->id, 'year' => $year, 'month' => $month, 'amount' => $amount,
                ]);
            }
        }

        return $category;
    }

    /** Two budgeted years: rent on plan, groceries over both years, gas under both, and one unbudgeted line. */
    protected function accuracyHousehold(): void
    {
        $this->historyLine('Rent', CashFlow::Expense, [2025 => 12000, 2026 => 12000],
            [2025 => array_fill(1, 12, 1000.0), 2026 => array_fill(1, 10, 1000.0)]);
        $this->historyLine('Groceries', CashFlow::Expense, [2025 => 6000, 2026 => 6000],
            [2025 => array_fill(1, 12, 600.0), 2026 => array_fill(1, 10, 650.0)]);
        $this->historyLine('Gas', CashFlow::Expense, [2025 => 2400, 2026 => 2400],
            [2025 => array_fill(1, 12, 150.0), 2026 => array_fill(1, 10, 150.0)]);
        $this->historyLine('Fun', CashFlow::Expense, [], [2026 => [1 => 80.0]]);
    }

    /** Flat rent beside an insurance premium paid in March and September. */
    protected function seasonalHousehold(): void
    {
        $this->historyLine('Rent', CashFlow::Expense, [],
            [2025 => array_fill(1, 12, 1000.0), 2026 => array_fill(1, 10, 1000.0)]);
        $this->historyLine('Insurance', CashFlow::Expense, [2026 => 1200],
            [2025 => [3 => 600.0, 9 => 600.0], 2026 => [3 => 600.0, 9 => 800.0]]);
    }

    /** July to October of 2026, with October of 2025 behind it. */
    protected function monthHousehold(): void
    {
        $this->historyLine('Pay', CashFlow::Income, [2026 => 60000],
            [2025 => [10 => 4500.0], 2026 => [7 => 5000.0, 8 => 5000.0, 9 => 5000.0, 10 => 5000.0]]);
        $this->historyLine('Groceries', CashFlow::Expense, [2026 => 6000],
            [2025 => [10 => 450.0], 2026 => [7 => 400.0, 8 => 500.0, 9 => 600.0, 10 => 800.0]]);
        $this->historyLine('Gifts', CashFlow::Expense, [], [2026 => [10 => 30.0]]);
    }
}
