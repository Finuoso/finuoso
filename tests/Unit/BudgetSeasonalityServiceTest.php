<?php

namespace Tests\Unit;

use App\Enums\CashFlow;
use App\Models\User;
use App\Services\BudgetSeasonalityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Support\BuildsBudgetHistory;
use Tests\TestCase;

class BudgetSeasonalityServiceTest extends TestCase
{
    use BuildsBudgetHistory;
    use RefreshDatabase;

    private User $user;

    private BudgetSeasonalityService $service;

    private Carbon $today;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->signIn();
        $this->service = app(BudgetSeasonalityService::class);
        $this->today = Carbon::create(2026, 10, 15);
    }

    private function row(array $report, string $name): object
    {
        return $report['sections']->flatten(1)->firstWhere('name', $name);
    }

    public function test_a_month_is_averaged_over_the_years_that_tracked_it(): void
    {
        $this->seasonalHousehold();

        $report = $this->service->report(2026, $this->today);

        $this->assertSame('ready', $report['state']);
        $this->assertSame([2025, 2026], $report['years']);
        // November and December have only 2025 behind them.
        $this->assertSame(2, $report['coverage'][10]);
        $this->assertSame(1, $report['coverage'][11]);

        $insurance = $this->row($report, 'Insurance');
        $this->assertSame(600.0, $insurance->months[3]);
        $this->assertSame(700.0, $insurance->months[9]);
        $this->assertSame(0.0, $insurance->months[4]);
        $this->assertSame(1000.0, $this->row($report, 'Rent')->months[12]);
    }

    public function test_a_season_is_a_line_measured_against_itself(): void
    {
        $this->seasonalHousehold();

        $report = $this->service->report(2026, $this->today);
        $insurance = $this->row($report, 'Insurance');

        $this->assertTrue($insurance->seasonal);
        $this->assertSame([3, 9], $insurance->peak_months);
        $this->assertSame(108.33, $insurance->average);
        // Rent is ten times the size and has no shape.
        $this->assertFalse($this->row($report, 'Rent')->seasonal);
        $this->assertSame(['Insurance'], $report['seasonal']->pluck('name')->all());
        $this->assertSame(1, $report['seasonalCount']);
    }

    public function test_the_months_that_run_past_a_twelfth_of_budget_are_counted(): void
    {
        $this->seasonalHousehold();

        $report = $this->service->report(2026, $this->today);

        $this->assertSame(100.0, $this->row($report, 'Insurance')->monthly_budget);
        $this->assertSame(2, $this->row($report, 'Insurance')->months_over_budget);
        $this->assertNull($this->row($report, 'Rent')->months_over_budget);
    }

    public function test_the_heaviest_month_is_read_off_the_spending_total(): void
    {
        $this->seasonalHousehold();

        $report = $this->service->report(2026, $this->today);

        $this->assertSame(['month' => 9, 'amount' => 1700.0], $report['heaviest']);
        $this->assertSame(1108.33, $report['typicalMonth']);
        $this->assertSame(1700.0, $report['totals'][CashFlow::Expense->value]->months[9]);
    }

    public function test_an_untracked_month_is_left_out_rather_than_averaged_as_zero(): void
    {
        $this->historyLine('Rent', CashFlow::Expense, [], [2025 => array_fill(1, 6, 1000.0)]);

        $report = $this->service->report(2025, $this->today);

        $this->assertSame([1, 2, 3, 4, 5, 6], array_keys($report['coverage']));
        $this->assertSame(1000.0, $this->row($report, 'Rent')->average);
    }

    public function test_a_year_after_the_one_being_read_is_not_averaged_in(): void
    {
        $this->seasonalHousehold();

        $report = $this->service->report(2025, $this->today);

        $this->assertSame([2025], $report['years']);
        $this->assertSame(600.0, $this->row($report, 'Insurance')->months[9]);
    }

    public function test_states_without_a_shape(): void
    {
        $this->assertSame('empty', $this->service->report(2026, $this->today)['state']);

        $this->historyLine('Rent', CashFlow::Expense, [2026 => 12000], []);

        $this->assertSame('untracked', $this->service->report(2026, $this->today)['state']);
    }
}
