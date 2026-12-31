<?php

namespace Tests\Unit;

use App\Models\Budget;
use App\Models\Category;
use App\Models\TrackingEntry;
use App\Models\User;
use App\Services\BudgetProjectionService;
use App\Services\BudgetSummaryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class BudgetProjectionServiceTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private BudgetProjectionService $service;

    private Carbon $today;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->signIn();
        $this->service = new BudgetProjectionService(new BudgetSummaryService);
        $this->today = Carbon::create(2026, 8, 9);
    }

    /** @param  array<int, array<int, float>>  $byYear  year => [month => amount] */
    private function line(float $budget, array $byYear): Category
    {
        $category = Category::factory()->for($this->user)->create();

        if ($budget > 0) {
            Budget::factory()->for($this->user)->create(['category_id' => $category->id, 'year' => 2026, 'amount' => $budget]);
        }

        foreach ($byYear as $year => $months) {
            foreach ($months as $month => $amount) {
                TrackingEntry::factory()->for($this->user)->create([
                    'category_id' => $category->id, 'year' => $year, 'month' => $month, 'amount' => $amount,
                ]);
            }
        }

        return $category;
    }

    public function test_without_last_year_the_expected_figure_is_the_run_rate(): void
    {
        $category = $this->line(1200, [2026 => [1 => 300, 2 => 300]]);

        $result = $this->service->yearEnd(2026, $this->today);
        $figure = $result['categories'][$category->id];

        $this->assertSame(2, $result['trackedMonths']);
        $this->assertFalse($result['complete']);
        $this->assertSame(600.0, $figure->actual);
        $this->assertSame(3600.0, $figure->pace);
        $this->assertNull($figure->seasonal);
        // $600 tracked plus ten months at $100.
        $this->assertSame(1600.0, $figure->budget);
        $this->assertSame(3600.0, $figure->expected);
        $this->assertSame('pace', $figure->basis);
        $this->assertSame(1600.0, $figure->low);
        $this->assertSame(3600.0, $figure->high);
    }

    public function test_last_years_remaining_months_carry_the_seasonal_figure(): void
    {
        // A line whose December is the expensive month.
        $last = array_fill(1, 11, 100.0) + [12 => 900.0];
        $category = $this->line(0, [2025 => $last, 2026 => array_fill(1, 6, 100.0)]);

        $figure = $this->service->yearEnd(2026, $this->today)['categories'][$category->id];

        $this->assertSame(1200.0, $figure->pace);
        // 600 tracked + Jul–Nov at 100 + December's 900.
        $this->assertSame(2000.0, $figure->seasonal);
        $this->assertSame(2000.0, $figure->expected);
        $this->assertSame('seasonal', $figure->basis);
    }

    /**
     * A $3,000 premium paid in March, tracked through July, ran at pace as
     * $3,000 ÷ 7 × 12, a year of $5,142.86 for one bill, and the budget's way
     * added five more monthly shares to a bill already paid. Marked irregular,
     * the line runs no pace and its budget is a year of payments: the year
     * comes to the budget, or to what is paid where it has none.
     */
    public function test_an_irregular_line_runs_no_pace(): void
    {
        $premium = $this->line(3000, [2026 => [3 => 3000.0]]);
        $this->line(0, [2026 => array_fill(1, 7, 100.0)]);
        $taxes = $this->line(0, [2026 => [4 => 1800.0]]);
        $premium->update(['irregular' => true]);
        $taxes->update(['irregular' => true]);

        $figures = $this->service->yearEnd(2026, $this->today)['categories'];

        $this->assertNull($figures[$premium->id]->pace);
        $this->assertSame(3000.0, $figures[$premium->id]->expected);
        $this->assertSame(3000.0, $figures[$premium->id]->high);
        $this->assertSame('budget', $figures[$premium->id]->basis);
        $this->assertSame(1800.0, $figures[$taxes->id]->expected);
        $this->assertSame('actual', $figures[$taxes->id]->basis);
    }

    /**
     * An irregular line over a finished 2025 and seven tracked months of 2026.
     *
     * @param  array<int, float>  $last
     * @param  array<int, float>  $now
     */
    private function irregularFigure(float $budget, array $last, array $now): object
    {
        $this->line(0, [2025 => array_fill(1, 12, 100.0), 2026 => array_fill(1, 7, 100.0)]);
        $line = $this->line($budget, [2025 => $last, 2026 => $now]);
        $line->update(['irregular' => true]);

        return $this->service->yearEnd(2026, $this->today)['categories'][$line->id];
    }

    /**
     * A premium paid last October and this March read as both: what is paid, plus
     * last year's October. Once last year's total is as good as paid, what those
     * months held is not still to come.
     */
    #[DataProvider('movedPremiums')]
    public function test_a_premium_that_moved_earlier_is_not_counted_twice(float $budget, float $paid, float $expected, string $basis): void
    {
        $figure = $this->irregularFigure($budget, [10 => 1200.0], [3 => $paid]);

        $this->assertSame($expected, $figure->expected);
        $this->assertSame($basis, $figure->basis);
        $this->assertNull($figure->seasonal);
        $this->assertSame($expected, $figure->high);
    }

    public static function movedPremiums(): array
    {
        return [
            'same price, on budget' => [1200, 1200, 1200, 'budget'],
            'same price, budget above' => [1500, 1200, 1500, 'budget'],
            'price up, budget below' => [1200, 1300, 1300, 'budget'],
            'no budget' => [0, 1200, 1200, 'actual'],
            'price up, no budget' => [0, 1300, 1300, 'actual'],
            'down a tenth' => [1200, 1080, 1200, 'budget'],
        ];
    }

    /** What the rule above must leave alone. */
    #[DataProvider('unmovedPremiums')]
    public function test_an_irregular_line_still_follows_last_year(float $budget, array $last, array $now, float $expected): void
    {
        $figure = $this->irregularFigure($budget, $last, $now);

        $this->assertSame($expected, $figure->expected);
        $this->assertSame('seasonal', $figure->basis);
    }

    public static function unmovedPremiums(): array
    {
        return [
            'two a year, one to come' => [1500, [4 => 600.0, 10 => 600.0], [4 => 600.0], 1200],
            'two a year, price up' => [1200, [4 => 600.0, 10 => 600.0], [4 => 650.0], 1250],
            // Paid on time with nothing left to come, so the budget is not asked.
            'one a year, already paid' => [1500, [3 => 1200.0], [3 => 1200.0], 1200],
            // Known and left as it is: nothing says October is when it now comes.
            'moved later' => [1200, [3 => 1200.0], [], 0],
        ];
    }

    public function test_a_moved_premium_is_judged_only_against_a_whole_last_year(): void
    {
        $this->line(0, [2025 => array_fill(8, 5, 100.0), 2026 => array_fill(1, 7, 100.0)]);
        $line = $this->line(1200, [2025 => [10 => 1200.0], 2026 => [3 => 1200.0]]);
        $line->update(['irregular' => true]);

        // Last year began in August, so its total is not a year of payments.
        $this->assertSame(2400.0, $this->service->yearEnd(2026, $this->today)['categories'][$line->id]->expected);
    }

    public function test_seasonal_needs_last_year_to_cover_every_remaining_month(): void
    {
        $category = $this->line(0, [2025 => [1 => 100, 2 => 100], 2026 => [1 => 100]]);

        $figure = $this->service->yearEnd(2026, $this->today)['categories'][$category->id];

        $this->assertNull($figure->seasonal);
        $this->assertSame('pace', $figure->basis);
    }

    public function test_a_category_with_no_entry_in_a_tracked_month_spent_nothing_in_it(): void
    {
        $busy = $this->line(0, [2026 => [1 => 100, 2 => 100, 3 => 100, 4 => 100]]);
        $once = $this->line(0, [2026 => [1 => 400]]);

        $result = $this->service->yearEnd(2026, $this->today);

        $this->assertSame(4, $result['trackedMonths']);
        $this->assertSame(1200.0, $result['categories'][$once->id]->pace);
    }

    public function test_a_finished_year_is_simply_what_was_tracked(): void
    {
        $category = $this->line(1200, [2026 => [1 => 300, 2 => 300]]);

        $result = $this->service->yearEnd(2026, Carbon::create(2027, 2, 1));
        $figure = $result['categories'][$category->id];

        $this->assertTrue($result['complete']);
        $this->assertSame(600.0, $figure->expected);
        $this->assertSame('actual', $figure->basis);
        $this->assertNull($figure->pace);
    }

    /**
     * December 27 with an entry in every month: the year is still open, and
     * December is the month under way, so it is not read as finished.
     */
    public function test_twelve_tracked_months_do_not_finish_a_year(): void
    {
        $rent = $this->line(24000, [2025 => array_fill(1, 12, 1900.0), 2026 => array_fill(1, 12, 2000.0)]);
        $power = $this->line(1200, [2026 => array_fill(1, 11, 100.0)]);
        $power->update(['name' => 'Power']);
        $insurance = $this->line(900, []);
        $insurance->update(['name' => 'Insurance', 'cash_flow' => $power->cash_flow, 'group_name' => $power->group_name]);
        $zero = $this->line(600, [2026 => [12 => 0]]);
        $dormant = $this->line(0, [2025 => [3 => 40]]);

        $result = $this->service->yearEnd(2026, Carbon::create(2026, 12, 27));

        $this->assertSame(12, $result['trackedMonths']);
        $this->assertFalse($result['complete']);
        $this->assertSame('2026-12-27', $result['open']['through']->toDateString());
        $this->assertSame('December', $result['open']['month']);
        // Budgeted or tracked this year, with nothing in December. An entry of
        // $0 is an entry, and a line not in use this year is not waiting for one.
        $this->assertEqualsCanonicalizing(['Power', 'Insurance'], $result['open']['missing']);

        $this->assertTrue($result['open']['partial']);

        // December is still filling. Last December held no Power, so the
        // seasonal figure leaves it at what is entered; pace and budget expect
        // a usual month, which is the spread the reader sees.
        $figure = $result['categories'][$power->id];
        $this->assertSame(1100.0, $figure->expected);
        $this->assertSame('seasonal', $figure->basis);
        $this->assertSame(1100.0, $figure->low);
        $this->assertSame(1200.0, $figure->high);
        $this->assertSame(1200.0, $figure->pace);
        // Rent is entered in full for December already, so no method adds to it.
        $this->assertSame(24000.0, $result['categories'][$rent->id]->expected);
        $this->assertSame(24000.0, $result['categories'][$rent->id]->pace);
    }

    /**
     * Groceries entered for August up to the 9th are not a month of
     * groceries. Divided as a whole month they pulled the pace down to
     * $6,525; the month under way now comes to at least the line's rate.
     * Rent entered in full on the 1st is left as entered, where a proration
     * by the day would have read it as a third of a month and pushed it up.
     */
    public function test_the_month_under_way_comes_to_at_least_the_lines_usual_month(): void
    {
        $groceries = $this->line(0, [2026 => array_fill(1, 7, 600.0) + [8 => 150.0]]);
        $rent = $this->line(0, [2026 => array_fill(1, 8, 2000.0)]);
        $notYet = $this->line(1200, [2026 => array_fill(1, 7, 100.0)]);

        $result = $this->service->yearEnd(2026, $this->today);
        $figures = $result['categories'];

        $this->assertSame(8, $result['trackedMonths']);
        $this->assertTrue($result['open']['partial']);
        $this->assertSame(4350.0, $figures[$groceries->id]->actual);
        $this->assertSame(7200.0, $figures[$groceries->id]->pace);
        $this->assertSame(24000.0, $figures[$rent->id]->pace);
        // Nothing entered for August yet: it is expected to reach its usual
        // $100, not counted as a month of $0.
        $this->assertSame(1200.0, $figures[$notYet->id]->pace);
        // $700 so far, August at least a twelfth, then four more twelfths.
        $this->assertSame(1200.0, $figures[$notYet->id]->budget);
    }

    public function test_a_month_under_way_with_nothing_finished_before_it_is_read_as_before(): void
    {
        $category = $this->line(0, [2026 => [1 => 50.0]]);

        $figure = $this->service->yearEnd(2026, Carbon::create(2026, 1, 5))['categories'][$category->id];

        $this->assertSame(600.0, $figure->pace);
    }

    public function test_a_finished_latest_month_is_not_under_way(): void
    {
        $this->line(1200, [2026 => array_fill(1, 6, 100.0)]);

        $this->assertFalse($this->service->yearEnd(2026, $this->today)['open']['partial']);
    }

    public function test_the_year_ends_on_the_readers_clock(): void
    {
        $this->line(24000, [2026 => array_fill(1, 12, 2000.0)]);
        $this->user->settings->fill(['timezone' => 'America/New_York'])->save();
        $this->user->refresh();

        // 10pm on December 31 in New York, already January 1 on the server.
        $this->travelTo(Carbon::parse('2027-01-01 03:00:00', 'UTC'));
        $result = $this->service->yearEnd(2026);
        $this->assertFalse($result['complete']);
        $this->assertSame('2026-12-31', $result['open']['through']->toDateString());

        $this->travelTo(Carbon::parse('2027-01-01 06:00:00', 'UTC'));
        $result = $this->service->yearEnd(2026);
        $this->assertTrue($result['complete']);
        $this->assertNull($result['open']);
    }

    public function test_figures_run_to_the_end_of_the_latest_tracked_month(): void
    {
        $this->line(1200, [2026 => array_fill(1, 6, 100.0)]);

        $open = $this->service->yearEnd(2026, $this->today)['open'];

        $this->assertSame('2026-06-30', $open['through']->toDateString());
        $this->assertSame([], $open['missing']);
        $this->assertNull($this->service->yearEnd(2027, $this->today)['open']);
    }

    public function test_before_anything_is_tracked_it_falls_back_to_last_year_then_the_budget(): void
    {
        $withHistory = $this->line(1200, [2025 => [1 => 700, 6 => 800]]);
        $budgetOnly = $this->line(2400, []);
        $nothing = $this->line(0, []);

        $figures = $this->service->yearEnd(2026, $this->today)['categories'];

        $this->assertSame(1500.0, $figures[$withHistory->id]->expected);
        $this->assertSame('seasonal', $figures[$withHistory->id]->basis);
        // Last year tracked something, so a line absent from it spent nothing.
        $this->assertSame(0.0, $figures[$budgetOnly->id]->expected);
        $this->assertSame(0.0, $figures[$nothing->id]->expected);
    }

    public function test_a_year_that_has_not_started_is_its_budget(): void
    {
        $category = $this->line(0, []);
        Budget::factory()->for($this->user)->create(['category_id' => $category->id, 'year' => 2027, 'amount' => 900]);

        $figure = $this->service->yearEnd(2027, $this->today)['categories'][$category->id];

        $this->assertSame(900.0, $figure->expected);
        $this->assertSame('budget', $figure->basis);
    }
}
