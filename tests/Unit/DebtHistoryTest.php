<?php

namespace Tests\Unit;

use App\Enums\BalanceReadingKind;
use App\Models\DebtAccount;
use App\Models\DebtBalanceReading;
use App\Support\DebtHistory;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class DebtHistoryTest extends TestCase
{
    private int $id = 0;

    private function reading(int $debt, string $on, float $balance, BalanceReadingKind $kind = BalanceReadingKind::Reported): DebtBalanceReading
    {
        return (new DebtBalanceReading)->forceFill([
            'id' => ++$this->id,
            'debt_account_id' => $debt,
            'read_on' => $on,
            'balance' => $balance,
            'kind' => $kind,
        ]);
    }

    private function history(array $readings, array $closed = [], string $today = '2026-04-15'): ?DebtHistory
    {
        return DebtHistory::of(collect($readings), collect($closed), collect(), null, Carbon::parse($today));
    }

    public function test_each_month_carries_every_debts_latest_reading_forward(): void
    {
        $history = $this->history([
            $this->reading(1, '2026-01-10', 5000),
            $this->reading(1, '2026-03-05', 4000),
            // Joins in February, and is counted from then on.
            $this->reading(2, '2026-02-20', 1000),
        ]);

        $this->assertSame(['2026-01', '2026-02', '2026-03', '2026-04'], array_column($history->points, 'month'));
        $this->assertSame([5000.0, 6000.0, 5000.0, 5000.0], $history->series());
        $this->assertSame(1000.0, $history->reportedChange);
        $this->assertStringContainsString('gone from $5,000.00 to $5,000.00', $history->sentences()[0]);
        // A debt joining is not a payment, and not counted against one either.
        $this->assertStringContainsString('came down $1,000.00', $history->sentences()[1]);
    }

    /** A Baseline is the app moving the balance: stated apart, never paid. */
    public function test_a_baseline_splits_the_chain_and_its_movement_is_not_credited(): void
    {
        $history = $this->history([
            $this->reading(1, '2026-01-10', 5000),
            $this->reading(1, '2026-02-10', 4800),
            // A transfer moved 3000 off this card.
            $this->reading(1, '2026-02-15', 1800, BalanceReadingKind::Baseline),
            $this->reading(1, '2026-03-10', 1500),
        ]);

        $this->assertSame(500.0, $history->reportedChange);
        $this->assertSame(3000.0, $history->appMoved);
        $this->assertStringContainsString('Another $3,000.00 of movement', implode(' ', $history->sentences()));
    }

    public function test_a_close_out_leaves_the_line_and_the_debt_is_named(): void
    {
        $closed = (new DebtAccount)->forceFill(['id' => 2, 'name' => 'Store Card', 'closed_at' => '2026-03-01 12:00:00']);
        $old = (new DebtAccount)->forceFill(['id' => 3, 'name' => 'Old Loan', 'closed_at' => '2025-06-01 12:00:00']);

        $history = $this->history([
            $this->reading(1, '2026-01-10', 5000),
            $this->reading(2, '2026-01-10', 300),
            $this->reading(2, '2026-03-01', 0, BalanceReadingKind::Baseline),
        ], [$closed, $old]);

        $this->assertSame([5300.0, 5300.0, 5000.0, 5000.0], $history->series());
        $this->assertContains('You have finished 1 debt: Store Card.', $history->sentences());
    }

    public function test_balances_that_rose_say_so_plainly(): void
    {
        $history = $this->history([
            $this->reading(1, '2026-01-10', 1000),
            $this->reading(1, '2026-03-10', 1400),
        ]);

        $this->assertStringContainsString('went up $400.00', $history->sentences()[1]);
        $this->assertCount(2, $history->sentences());
    }

    public function test_one_reading_day_or_under_a_month_is_no_history(): void
    {
        $this->assertNull($this->history([$this->reading(1, '2026-01-10', 1000)]));
        $this->assertNull($this->history([
            $this->reading(1, '2026-01-10', 1000),
            $this->reading(2, '2026-01-10', 500),
        ]));
        $this->assertNull($this->history([
            $this->reading(1, '2026-01-10', 1000),
            $this->reading(1, '2026-01-28', 900),
        ]));
    }
}
