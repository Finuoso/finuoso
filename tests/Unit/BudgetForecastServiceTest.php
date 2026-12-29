<?php

namespace Tests\Unit;

use App\Enums\CashFlow;
use App\Models\Budget;
use App\Models\Category;
use App\Models\DebtAccount;
use App\Models\SavingsGoal;
use App\Models\TrackingEntry;
use App\Models\User;
use App\Services\BudgetForecastService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class BudgetForecastServiceTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private BudgetForecastService $service;

    private Carbon $today;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->signIn();
        $this->service = app(BudgetForecastService::class);
        $this->today = Carbon::create(2026, 10, 15);
    }

    /** @param  array<int, array<int, float>>  $tracked  year => [month => amount] */
    private function line(string $name, CashFlow $flow, float $budget, array $tracked): Category
    {
        $category = Category::factory()->for($this->user)->create(['name' => $name, 'cash_flow' => $flow]);

        if ($budget > 0) {
            Budget::factory()->for($this->user)->create(['category_id' => $category->id, 'year' => 2026, 'amount' => $budget]);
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

    /** Ten tracked months of a simple household: pay, rent, and a transfer to savings. */
    private function household(): void
    {
        $this->line('Pay', CashFlow::Income, 60000, [2026 => array_fill(1, 10, 5000.0)]);
        $this->line('Rent', CashFlow::Expense, 24000, [2026 => array_fill(1, 10, 2100.0)]);
        $this->line('To savings', CashFlow::Transfer, 6000, [2026 => array_fill(1, 10, 500.0)]);
    }

    public function test_left_over_is_in_less_out_less_transfers_at_each_stage(): void
    {
        $this->household();

        $report = $this->service->report(2026, $this->today);

        $this->assertSame('ready', $report['state']);
        $this->assertSame(30000.0, $report['left']['planned']);
        $this->assertSame(24000.0, $report['left']['soFar']);
        // 60,000 − 25,200 − 6,000 at this year's pace.
        $this->assertSame(28800.0, $report['left']['expected']);
        $this->assertSame(-1200.0, $report['left']['versusPlan']);
    }

    public function test_the_range_is_the_spread_between_whole_year_methods(): void
    {
        $this->household();

        $report = $this->service->report(2026, $this->today);
        $methods = collect($report['methods'])->keyBy('key');

        // No last year, so no seasonal method.
        $this->assertSame(['budget', 'pace'], $methods->keys()->all());
        // Rent to budget for two more months: 21,000 + 4,000 = 25,000.
        $this->assertSame(29000.0, $methods['budget']['left']);
        $this->assertSame(28800.0, $methods['pace']['left']);
        $this->assertSame(28800.0, $report['left']['low']);
        $this->assertSame(29000.0, $report['left']['high']);
    }

    public function test_last_year_adds_the_seasonal_method_and_leads_the_headline(): void
    {
        // December is the expensive month.
        $this->line('Gifts', CashFlow::Expense, 0, [
            2025 => array_fill(1, 11, 100.0) + [12 => 1100.0],
            2026 => array_fill(1, 10, 100.0),
        ]);

        $report = $this->service->report(2026, $this->today);
        $methods = collect($report['methods'])->keyBy('key');

        $this->assertSame(-2200.0, $methods['seasonal']['left']);
        $this->assertSame(-1200.0, $methods['pace']['left']);
        $this->assertSame(-2200.0, $report['left']['expected']);
        // An unbudgeted line has no budget method of its own, so none is offered.
        $this->assertFalse($methods->has('budget'));
    }

    public function test_drivers_rank_by_effect_on_left_over_and_sign_by_direction(): void
    {
        $this->line('Pay', CashFlow::Income, 60000, [2026 => array_fill(1, 10, 5200.0)]);
        $this->line('Rent', CashFlow::Expense, 24000, [2026 => array_fill(1, 10, 2100.0)]);
        $this->line('Gas', CashFlow::Expense, 2400, [2026 => array_fill(1, 10, 200.0)]);

        $drivers = $this->service->report(2026, $this->today)['drivers'];

        // More pay helps, more rent hurts, and a line on plan is not listed.
        $this->assertSame(['Pay', 'Rent'], $drivers->pluck('name')->all());
        $this->assertSame(2400.0, $drivers[0]->effect);
        $this->assertSame(-1200.0, $drivers[1]->effect);
    }

    public function test_earlier_years_are_compared_through_the_same_tracked_months(): void
    {
        $this->line('Pay', CashFlow::Income, 0, [
            2025 => array_fill(1, 12, 4000.0),
            2026 => array_fill(1, 10, 5000.0),
        ]);

        $same = $this->service->report(2026, $this->today)['samePoint'];

        $this->assertSame(10, $same['months']);
        $this->assertSame([2026, 2025], array_column($same['years'], 'year'));
        // Ten months of 2025, not its twelve.
        $this->assertSame(40000.0, $same['years'][1]['left']);
    }

    /** Tracking begun in December 2024: one month, which sat beside twelve-month years. */
    public function test_an_earlier_year_that_missed_some_of_those_months_is_left_out(): void
    {
        $this->line('Pay', CashFlow::Income, 0, [
            2021 => array_fill(1, 12, 1000.0),
            2022 => array_fill(1, 12, 2000.0),
            2023 => array_fill(1, 12, 3000.0),
            2024 => [12 => 3500.0],
            2025 => array_fill(1, 12, 4000.0),
            2026 => array_fill(1, 12, 5000.0),
        ]);

        $same = $this->service->report(2026, Carbon::create(2026, 12, 27))['samePoint'];

        // The one left out does not use up a place.
        $this->assertSame([2026, 2025, 2023, 2022], array_column($same['years'], 'year'));
        $this->assertSame([2024], $same['leftOut']);
    }

    /** What counts is the months this year has tracked, not how many the earlier year has. */
    public function test_a_part_year_covering_the_same_months_is_still_compared(): void
    {
        $this->line('Pay', CashFlow::Income, 0, [
            2024 => array_fill(3, 10, 3000.0),
            2025 => array_fill(1, 10, 4000.0),
            2026 => array_fill(1, 10, 5000.0),
        ]);

        $same = $this->service->report(2026, $this->today)['samePoint'];

        $this->assertSame([2026, 2025], array_column($same['years'], 'year'));
        $this->assertSame([2024], $same['leftOut']);
    }

    public function test_only_short_earlier_years_mean_no_comparison(): void
    {
        $this->line('Pay', CashFlow::Income, 0, [2025 => [12 => 4000.0], 2026 => array_fill(1, 10, 5000.0)]);

        $this->assertSame([], $this->service->report(2026, $this->today)['samePoint']);
    }

    /**
     * December 27 with every month tracked: December is still under way, so
     * the methods are offered. Here every one agrees, since December's pay is
     * entered in full, so the range is a single figure.
     */
    public function test_an_open_year_with_december_under_way_still_offers_methods(): void
    {
        $this->line('Pay', CashFlow::Income, 60000, [2026 => array_fill(1, 12, 5000.0)]);

        $report = $this->service->report(2026, Carbon::create(2026, 12, 27));

        $this->assertFalse($report['complete']);
        $this->assertNotSame([], $report['methods']);
        $this->assertSame(60000.0, $report['left']['expected']);
        $this->assertSame(60000.0, $report['left']['low']);
        $this->assertSame(60000.0, $report['left']['high']);
    }

    public function test_no_earlier_year_means_no_comparison(): void
    {
        $this->household();

        $this->assertSame([], $this->service->report(2026, $this->today)['samePoint']);
    }

    public function test_a_finished_year_reports_how_it_ended_with_no_methods(): void
    {
        $this->household();

        $report = $this->service->report(2026, Carbon::create(2027, 2, 1));

        $this->assertTrue($report['complete']);
        $this->assertSame([], $report['methods']);
        $this->assertSame(24000.0, $report['left']['expected']);
        $this->assertSame($report['left']['low'], $report['left']['high']);
    }

    public function test_destinations_are_separate_facts_in_alphabetical_order(): void
    {
        $this->household();
        DebtAccount::factory()->for($this->user)->create(['balance' => 4000]);
        DebtAccount::factory()->for($this->user)->create(['balance' => 1500]);
        SavingsGoal::factory()->for($this->user)->create(['target_amount' => 10000, 'current_amount' => 2500]);
        SavingsGoal::factory()->for($this->user)->create(['target_amount' => 500, 'current_amount' => 500]);

        $destinations = $this->service->report(2026, $this->today)['destinations'];

        $this->assertSame(['Debts', 'Retirement', 'Savings goals'], array_column($destinations, 'label'));
        $this->assertSame(5500.0, $destinations[0]['amount']);
        $this->assertSame(2, $destinations[0]['count']);
        // The funded goal is not somewhere money still needs to go.
        $this->assertSame(1, $destinations[2]['count']);
        $this->assertSame(7500.0, $destinations[2]['amount']);
    }

    public function test_a_year_ending_short_offers_no_destinations(): void
    {
        $this->line('Rent', CashFlow::Expense, 24000, [2026 => array_fill(1, 10, 2100.0)]);
        DebtAccount::factory()->for($this->user)->create();

        $report = $this->service->report(2026, $this->today);

        $this->assertLessThan(0, $report['left']['expected']);
        $this->assertSame([], $report['destinations']);
    }

    public function test_states_without_a_forecast(): void
    {
        $this->assertSame('empty', $this->service->report(2026, $this->today)['state']);

        $this->line('Rent', CashFlow::Expense, 24000, []);

        $this->assertSame('untracked', $this->service->report(2026, $this->today)['state']);
        $this->assertSame('not-started', $this->service->report(2027, $this->today)['state']);
    }
}
