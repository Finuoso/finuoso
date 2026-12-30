<?php

namespace Tests\Feature;

use App\Enums\CashFlow;
use App\Models\Budget;
use App\Models\Category;
use App\Models\TrackingEntry;
use App\Models\User;
use App\Services\BudgetPlannerReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The partial-year rule: an ended year with months never entered is named and
 * set aside, never read as that year's actual total and never scaled up, and
 * the reader is asked for the missing months. The case it is for: a January
 * newcomer whose bank connection brought in October to December only.
 */
class PartialYearPlanTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Category $rent;

    private Category $groceries;

    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2027-01-10');
        $this->user = $this->signIn();

        $this->rent = Category::factory()->for($this->user)->create(['name' => 'Rent', 'group_name' => 'Home', 'cash_flow' => CashFlow::Expense]);
        $this->groceries = Category::factory()->for($this->user)->create(['name' => 'Groceries', 'group_name' => 'Food', 'cash_flow' => CashFlow::Expense]);

        // Three months of 2026 from a bank feed.
        foreach ([10, 11, 12] as $month) {
            foreach ([[$this->rent, 2000], [$this->groceries, 600]] as [$category, $amount]) {
                TrackingEntry::factory()->for($this->user)->create([
                    'category_id' => $category->id, 'year' => 2026, 'month' => $month, 'amount' => $amount,
                ]);
            }
        }
    }

    /** @return array<string, mixed> */
    private function report(): array
    {
        return app(BudgetPlannerReportService::class)->report(2026);
    }

    private function row(Category $category): object
    {
        return collect($this->report()['sections'])->flatten(2)->firstWhere('category_id', $category->id);
    }

    public function test_an_ended_year_with_missing_months_is_not_read_as_its_actual_total(): void
    {
        $report = $this->report();

        $this->assertSame(range(1, 9), $report['missingMonths']);
        $this->assertFalse($report['currentUsable']);
        // No budget either, so there is nothing honest to suggest: not $6,000
        // of rent called "2026 actual", and not $24,000 scaled up from it.
        $this->assertNull($this->row($this->rent)->suggested);
    }

    public function test_a_budgeted_line_is_carried_and_says_how_much_of_the_year_is_tracked(): void
    {
        Budget::factory()->for($this->user)->for($this->rent)->create(['year' => 2026, 'amount' => 24000]);

        $row = $this->row($this->rent);
        $this->assertEquals(24000, $row->suggested);
        $this->assertSame("Only 3 of 2026's 12 months are tracked, so carried from the 2026 budget", $row->reason);
    }

    public function test_a_whole_year_still_plans_from_its_actual_total(): void
    {
        foreach (range(1, 9) as $month) {
            TrackingEntry::factory()->for($this->user)->create([
                'category_id' => $this->rent->id, 'year' => 2026, 'month' => $month, 'amount' => 2000,
            ]);
        }

        $report = $this->report();
        $this->assertSame([], $report['missingMonths']);
        $this->assertEquals(24000, $this->row($this->rent)->suggested);
        $this->assertSame('2026 actual', $this->row($this->rent)->reason);
    }

    public function test_an_open_year_is_still_projected_as_before(): void
    {
        $this->travelTo('2026-12-20');

        $report = $this->report();
        $this->assertSame([], $report['missingMonths']);
        $this->assertTrue($report['currentUsable']);
        $this->assertSame('2026 projected year end', $this->row($this->rent)->reason);
    }

    public function test_the_planner_and_the_wizard_ask_for_the_missing_months(): void
    {
        $this->get(route('reports.budget.planner', 2026))
            ->assertOk()
            ->assertSee('2026 is over, but only 3 of its 12 months are tracked')
            ->assertSee('Jan, Feb, Mar, Apr, May, Jun, Jul, Aug and Sep')
            ->assertSee('href="'.route('tracking.index', ['year' => 2026]).'"', false)
            ->assertSee('href="'.route('backfill.index').'"', false);

        $this->get(route('budget.plan.start', 2027))
            ->assertOk()
            ->assertSee('2026 is over, but only 3 of its 12 months are tracked')
            ->assertDontSee('is finished, so its figures are what was actually spent');

        // Expenses are this user's only section, so it is the first screen.
        $this->post(route('budget.plan.step', 2027), ['step' => 1])
            ->assertOk()
            ->assertSee('2026 tracked in 3 months')
            ->assertDontSee('2026 actual');
    }

    /** The walk-through's next-year screen, reached from December 2026. */
    private function walkthroughNextYear()
    {
        return $this->get(route('reports.budget.walkthrough', ['year' => 2026, 'month' => 12, 'step' => 2]))
            ->assertOk()
            ->assertSee('What 2026 says about 2027');
    }

    public function test_the_walk_through_asks_for_the_missing_months(): void
    {
        // Three months are tracked, so "starts suggesting once 3 months are
        // tracked" would ask for what the reader already has.
        $this->walkthroughNextYear()
            ->assertSee('2026 is over, but only 3 of its 12 months are tracked')
            ->assertDontSee('too few tracked months')
            ->assertDontSee('starts suggesting once');
    }

    public function test_the_walk_through_does_not_say_a_set_aside_year_was_read(): void
    {
        foreach (range(1, 12) as $month) {
            TrackingEntry::factory()->for($this->user)->create([
                'category_id' => $this->rent->id, 'year' => 2025, 'month' => $month, 'amount' => 1900,
            ]);
        }

        $this->walkthroughNextYear()
            ->assertSee('2026 is over, but only 3 of its 12 months are tracked')
            ->assertSee('They read earlier full years, or the 2026 budget where a line has none.')
            ->assertDontSee('They read 2026 as it ended.');
    }
}
