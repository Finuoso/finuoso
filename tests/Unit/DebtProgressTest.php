<?php

namespace Tests\Unit;

use App\Enums\BalanceReadingKind;
use App\Models\DebtAccount;
use App\Models\DebtBalanceReading;
use App\Models\User;
use App\Services\DebtPayoffCalculator;
use App\Support\DebtProgress;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * Progress between the reader's last two reported balances, against what the
 * minimums alone would have done. See App\Support\DebtProgress and the
 * progress rule in docs/debt-rules.md.
 */
class DebtProgressTest extends TestCase
{
    use RefreshDatabase;

    private DebtAccount $debt;

    protected function setUp(): void
    {
        parent::setUp();
        $user = User::factory()->create();

        // 0% and a $100 minimum, so the minimum walk is plain subtraction:
        // three months from $1,000 leaves $700.
        $this->debt = DebtAccount::factory()->for($user)->create([
            'balance' => 1000, 'apr_pct' => 0, 'minimum_payment' => 100,
        ]);
    }

    private function read(float $balance, string $on, BalanceReadingKind $kind = BalanceReadingKind::Reported): void
    {
        $this->debt->balance = $balance;
        DebtBalanceReading::record($this->debt, $kind, Carbon::parse($on));
    }

    private function progress(): ?DebtProgress
    {
        return DebtProgress::of(
            $this->debt,
            $this->debt->balanceReadings()->get(),
            app(DebtPayoffCalculator::class),
        );
    }

    public function test_one_reading_says_nothing(): void
    {
        $this->read(1000, '2026-01-10');

        $this->assertNull($this->progress());
    }

    public function test_paying_beyond_the_minimums_is_named(): void
    {
        $this->read(1000, '2026-01-10');
        $this->read(500, '2026-04-10');

        $progress = $this->progress();

        $this->assertSame(500.0, $progress->paidDown);
        $this->assertSame(200.0, $progress->beyondMinimums);
        $this->assertSame(
            'Since Jan 10, 2026: down $500.00, $200.00 more than the minimums alone would have.',
            $progress->text(),
        );
    }

    public function test_falling_behind_the_minimums_is_named(): void
    {
        $this->read(1000, '2026-01-10');
        $this->read(800, '2026-04-10');

        $this->assertSame(-100.0, $this->progress()->beyondMinimums);
        $this->assertStringContainsString('$100.00 less than the minimums', $this->progress()->text());
    }

    /** A plan or a close-out moved the balance, not a payment. */
    public function test_a_baseline_latest_reading_says_nothing(): void
    {
        $this->read(1000, '2026-01-10');
        $this->read(0, '2026-04-10', BalanceReadingKind::Baseline);

        $this->assertNull($this->progress());
    }

    public function test_a_baseline_is_a_fair_starting_point(): void
    {
        $this->read(1000, '2026-01-10', BalanceReadingKind::Baseline);
        $this->read(700, '2026-04-10');

        $this->assertSame(0.0, $this->progress()->beyondMinimums);
        $this->assertStringContainsString('about what the minimums alone would have done', $this->progress()->text());
    }

    public function test_under_a_month_apart_says_nothing(): void
    {
        $this->read(1000, '2026-01-10');
        $this->read(900, '2026-02-05');

        $this->assertNull($this->progress());
    }

    public function test_a_second_save_the_same_day_replaces_the_reading(): void
    {
        $this->read(1000, '2026-01-10');
        $this->read(950, '2026-01-10');

        $this->assertSame(1, $this->debt->balanceReadings()->count());
        $this->assertSame('950.00', $this->debt->balanceReadings()->first()->balance);
    }
}
