<?php

namespace Tests\Feature;

use App\Models\Budget;
use App\Models\Category;
use App\Models\DashboardWidget;
use App\Models\SavingsGoal;
use App\Models\User;
use App\Services\GoalBudgetReconciler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * A savings goal names the budget line that pays into it, and says when that
 * line falls short of what the goal needs a month. The persona test's case:
 * an emergency fund needing $346.15 a month, funded by a $300 transfer, and
 * nothing anywhere saying so.
 */
class GoalBudgetFundingTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Category $line;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::create(2026, 3, 2));
        $this->user = $this->signIn();
        $this->line = Category::factory()->for($this->user)->transfer()->create(['name' => 'Transfer to Savings']);
        $this->budget($this->line, 3600);
    }

    private function budget(Category $category, float $annual): void
    {
        Budget::factory()->for($this->user)->create([
            'category_id' => $category->id, 'year' => 2026, 'amount' => $annual,
        ]);
    }

    /** $4,500 to go over 13 months: $346.15 a month. */
    private function emergencyFund(array $attributes = []): SavingsGoal
    {
        return SavingsGoal::factory()->for($this->user)->create($attributes + [
            'name' => 'Emergency Fund', 'target_amount' => 4500, 'current_amount' => 0,
            'started_on' => '2026-01-01', 'target_date' => '2027-04-02',
            'category_id' => $this->line->id,
        ]);
    }

    public function test_the_goal_card_names_the_gap_between_its_line_and_its_pace(): void
    {
        $this->emergencyFund();

        $html = $this->get('/savings-goals')->assertOk()
            ->assertSee('Your 2026 budget puts $300.00 a month into Transfer to Savings, $46.15 a month short of the $346.15 this goal needs.')
            ->getContent();
        $this->assertMatchesRegularExpression('/class="small mt-1 text-warning-emphasis"\s+data-goal-funding/', $html);
    }

    public function test_a_line_that_covers_the_goal_says_so_quietly(): void
    {
        Budget::where('category_id', $this->line->id)->update(['amount' => 4200]);
        $this->emergencyFund();

        $html = $this->get('/savings-goals')->assertOk()
            ->assertSee('Your 2026 budget puts $350.00 a month into Transfer to Savings, which covers the $346.15 this goal needs.')
            ->getContent();
        $this->assertMatchesRegularExpression('/class="small mt-1 text-muted"\s+data-goal-funding/', $html);
    }

    public function test_less_than_a_dollar_short_is_rounding_not_a_gap(): void
    {
        Budget::where('category_id', $this->line->id)->update(['amount' => 4152]); // $346.00
        $this->emergencyFund();

        $funding = app(GoalBudgetReconciler::class)->forGoal(SavingsGoal::firstOrFail());
        $this->assertSame(0.15, $funding->shortfall());
        $this->assertFalse($funding->isShort());
    }

    public function test_a_line_funding_two_goals_is_weighed_against_both(): void
    {
        Budget::where('category_id', $this->line->id)->update(['amount' => 6000]); // $500
        $this->emergencyFund();
        // $1,200 over 12 months: $100.
        SavingsGoal::factory()->for($this->user)->create([
            'name' => 'Vacation', 'target_amount' => 1200, 'current_amount' => 0,
            'started_on' => '2026-01-01', 'target_date' => '2027-03-02', 'category_id' => $this->line->id,
        ]);

        // $446.15 between them against $500: each card says the line covers both.
        $this->get('/savings-goals')->assertOk()
            ->assertSee('which covers the $446.15 this goal and Vacation need between them.')
            ->assertSee('which covers the $446.15 this goal and Emergency Fund need between them.');

        Budget::where('category_id', $this->line->id)->update(['amount' => 3600]);
        $this->get('/savings-goals')->assertOk()
            ->assertSee('$146.15 a month short of the $446.15 this goal and Vacation need between them.');
    }

    public function test_a_goal_with_no_monthly_figure_on_the_line_makes_the_gap_a_floor(): void
    {
        $this->emergencyFund();
        SavingsGoal::factory()->for($this->user)->ongoing()->create([
            'name' => 'Rainy Day', 'target_amount' => 1000, 'current_amount' => 0,
            'category_id' => $this->line->id,
        ]);

        $this->get('/savings-goals')->assertOk()
            ->assertSee('at least $46.15 a month short of the $346.15 this goal needs. It also pays into Rainy Day, which has no monthly figure to count.')
            // The ongoing goal itself has no pace to be short of: just the line.
            ->assertSee('Your 2026 budget puts $300.00 a month into Transfer to Savings.');
    }

    public function test_a_line_with_no_budget_this_year_says_so(): void
    {
        $empty = Category::factory()->for($this->user)->transfer()->create(['name' => 'House Fund']);
        $this->emergencyFund(['category_id' => $empty->id]);

        $this->get('/savings-goals')->assertOk()
            ->assertSee('House Fund has nothing budgeted in 2026, $346.15 a month short of the $346.15 this goal needs.');
    }

    public function test_an_unlinked_goal_says_nothing_about_the_budget(): void
    {
        $this->emergencyFund(['category_id' => null]);

        $this->get('/savings-goals')->assertOk()->assertDontSee('data-goal-funding', false);
    }

    public function test_the_funding_line_is_saved_cleared_and_offered_in_the_modal(): void
    {
        $this->get('/savings-goals')->assertOk()
            ->assertSee('name="category_id"', false)
            ->assertSee('Transfer to Savings');

        $this->post('/savings-goals', [
            'name' => 'Emergency Fund', 'target_amount' => 4500, 'current_amount' => 0,
            'target_date' => '2027-04-02', 'category_id' => $this->line->id,
        ])->assertSessionHasNoErrors()->assertRedirect('/savings-goals');

        $goal = SavingsGoal::firstOrFail();
        $this->assertSame($this->line->id, $goal->category_id);

        // An edit posting the picker blank, or not posting it at all, unlinks.
        $this->put("/savings-goals/{$goal->id}", [
            'name' => 'Emergency Fund', 'target_amount' => 4500, 'current_amount' => 0,
            'target_date' => '2027-04-02',
        ])->assertSessionHasNoErrors();
        $this->assertNull($goal->refresh()->category_id);
    }

    public function test_only_the_readers_own_money_out_lines_can_fund_a_goal(): void
    {
        $paycheck = Category::factory()->for($this->user)->income()->create(['name' => 'Paycheck']);
        $foreign = Category::factory()->transfer()->create();
        $goal = fn (int $id) => [
            'name' => 'Emergency Fund', 'target_amount' => 4500, 'current_amount' => 0,
            'target_date' => '2027-04-02', 'category_id' => $id,
        ];

        $this->post('/savings-goals', $goal($paycheck->id))->assertSessionHasErrors('category_id');
        $this->post('/savings-goals', $goal($foreign->id))->assertSessionHasErrors('category_id');
        $this->assertSame(0, SavingsGoal::count());
    }

    public function test_deleting_the_line_unlinks_the_goal_and_keeps_it(): void
    {
        $goal = $this->emergencyFund();

        $this->line->delete();

        $this->assertNull($goal->refresh()->category_id);
    }

    public function test_the_dashboard_spotlight_carries_the_gap_in_whole_dollars(): void
    {
        $goal = $this->emergencyFund();
        DashboardWidget::factory()->for($this->user)->create([
            'type' => 'savings-goal-spotlight', 'settings' => ['savings_goal_id' => $goal->id],
        ]);

        $this->get('/dashboard')->assertOk()
            ->assertSee('Your 2026 budget puts $300 a month into Transfer to Savings, $46 a month short of the $346 this goal needs.')
            ->assertSee('Transfer to Savings budgets $300/mo, $46 short');
    }

    public function test_the_dashboard_spotlight_stays_quiet_when_the_line_covers_the_goal(): void
    {
        Budget::where('category_id', $this->line->id)->update(['amount' => 4200]);
        $goal = $this->emergencyFund();
        DashboardWidget::factory()->for($this->user)->create([
            'type' => 'savings-goal-spotlight', 'settings' => ['savings_goal_id' => $goal->id],
        ]);

        $this->get('/dashboard')->assertOk()->assertDontSee('data-goal-funding', false);
    }
}
