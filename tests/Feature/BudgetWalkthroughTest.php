<?php

namespace Tests\Feature;

use App\Models\Budget;
use App\Models\Category;
use App\Models\TrackingEntry;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * The budget review walk-through: a tracked month through Month in Review,
 * Where to Focus and the Next-Year Planner, then what to do. Every figure is
 * the reports' own, so this pins the flow — its steps, its month, its doors —
 * rather than the arithmetic, which each report's own tests own.
 */
class BudgetWalkthroughTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::create(2026, 8, 9));
        $this->user = $this->signIn();
    }

    private function line(string $name, float $budget, array $months, ?User $owner = null): Category
    {
        $owner ??= $this->user;
        $category = Category::factory()->for($owner)->create(['name' => $name, 'group_name' => 'Food']);

        if ($budget > 0) {
            Budget::factory()->for($owner)->create(['category_id' => $category->id, 'year' => 2026, 'amount' => $budget]);
        }

        foreach ($months as $month => $amount) {
            TrackingEntry::factory()->for($owner)->create([
                'category_id' => $category->id, 'year' => 2026, 'month' => $month, 'amount' => $amount,
            ]);
        }

        return $category;
    }

    private function walk(array $query = [])
    {
        return $this->get(route('reports.budget.walkthrough', ['year' => 2026] + $query));
    }

    public function test_the_intro_names_the_latest_tracked_month_and_every_stop(): void
    {
        $this->line('Groceries', 7200, [1 => 750, 2 => 600, 3 => 640]);

        $this->walk()
            ->assertOk()
            ->assertSee('A walk through March 2026')
            ->assertSee('Step 1 of 5')
            ->assertSeeInOrder(['How March went', 'Where 2026 is running over its budget', 'What 2026 suggests for 2027'])
            ->assertSee('Next: the month')
            // Reviewing an earlier month is one link away.
            ->assertSee(route('reports.budget.walkthrough', ['year' => 2026, 'month' => 1]), false);
    }

    public function test_each_stop_condenses_its_report_and_links_to_it_in_full(): void
    {
        $this->line('Groceries', 7200, [1 => 750, 2 => 750, 3 => 750]);
        $this->line('Coffee', 240, [1 => 20, 2 => 20, 3 => 20]);

        $this->walk(['step' => 1])
            ->assertOk()
            ->assertSee('How March went')
            ->assertSee('Left over in March')
            ->assertSeeInOrder(['Furthest over a twelfth of budget', 'Groceries', '+$150.00'])
            ->assertSee(route('reports.budget.month', ['year' => 2026, 'month' => 3]), false)
            ->assertSee('Next: where to focus');

        $this->walk(['step' => 2])
            ->assertOk()
            ->assertSee('Where 2026 is running over')
            ->assertSeeInOrder(['The largest overages', 'Groceries', '$450.00'])
            ->assertSee('Each remaining month can carry')
            ->assertSee(route('reports.budget.focus', 2026), false);

        $this->walk(['step' => 3])
            ->assertOk()
            ->assertSee('What 2026 says about 2027')
            ->assertSee(route('reports.budget.planner', 2026), false)
            ->assertSee('Next: what to do');
    }

    public function test_the_wrap_up_names_one_thing_per_stop_and_offers_to_plan_next_year(): void
    {
        $groceries = $this->line('Groceries', 7200, [1 => 750, 2 => 750, 3 => 750]);

        $this->walk(['step' => 4])
            ->assertOk()
            ->assertSee('What to do about March')
            ->assertSee(route('reports.budget.category', ['year' => 2026, 'category' => $groceries->id]), false)
            ->assertSee('Keeping it to')
            ->assertSee('Plan 2027 step by step')
            ->assertSee(route('budget.plan.start', 2027), false)
            ->assertSee('Finish');

        Budget::factory()->for($this->user)->create(['category_id' => $groceries->id, 'year' => 2027, 'amount' => 8000]);

        $this->walk(['step' => 4])->assertOk()
            ->assertSee('2027 already has a budget')
            ->assertDontSee('Plan 2027 step by step');
    }

    public function test_a_year_with_no_budget_skips_where_to_focus(): void
    {
        $this->line('Groceries', 0, [1 => 750]);

        $this->walk()->assertOk()->assertSee('Step 1 of 4')->assertDontSee('Where 2026 is running over its budget');
        $this->walk(['step' => 2])->assertOk()->assertSee('What 2026 says about 2027');
    }

    public function test_the_month_asked_for_is_used_and_an_untracked_one_falls_back_to_the_latest(): void
    {
        $this->line('Groceries', 7200, [1 => 750, 2 => 600]);

        $this->walk(['month' => 1])->assertOk()->assertSee('A walk through January 2026');
        $this->walk(['month' => 7])->assertOk()->assertSee('A walk through February 2026');
        // Every screen's form carries the month on.
        $this->walk(['month' => 1, 'step' => 1])->assertOk()->assertSee('name="month" value="1"', false);
    }

    public function test_back_and_next_are_one_get_form_with_the_forward_default_first(): void
    {
        $this->line('Groceries', 7200, [1 => 750]);

        $html = $this->walk(['step' => 2])->assertOk()->getContent();

        $this->assertStringContainsString('method="GET" action="'.route('reports.budget.walkthrough', 2026).'"', $html);
        $this->assertLessThan(
            strpos($html, 'value="1">Back</button>'),
            strpos($html, 'class="visually-hidden" tabindex="-1"'),
        );
        // Out of range clamps to the wrap-up rather than failing.
        $this->walk(['step' => 99])->assertOk()->assertSee('What to do about January');
    }

    public function test_a_year_with_nothing_tracked_goes_to_month_in_review(): void
    {
        $this->line('Groceries', 7200, []);

        $this->walk()->assertRedirect(route('reports.budget.month', 2026));
    }

    public function test_month_in_review_offers_the_walk_through_for_the_month_on_screen(): void
    {
        $this->line('Groceries', 7200, [1 => 750, 2 => 600]);

        $this->get(route('reports.budget.month', ['year' => 2026, 'month' => 1]))
            ->assertOk()
            ->assertSee('Walk through January')
            ->assertSee(route('reports.budget.walkthrough', ['year' => 2026, 'month' => 1]), false);
    }

    public function test_another_users_tracking_is_never_read(): void
    {
        $this->line('Groceries', 7200, [1 => 750]);
        $this->line('Their Yacht', 100, [1 => 90000, 5 => 90000], User::factory()->create());

        $this->walk()->assertOk()->assertSee('A walk through January 2026');
        $this->walk(['step' => 1])->assertOk()->assertDontSee('Their Yacht');
        $this->walk(['step' => 2])->assertOk()->assertDontSee('Their Yacht');
    }
}
