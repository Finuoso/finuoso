<?php

namespace Tests\Feature;

use App\Enums\CashFlowTerms;
use App\Guidance\GuidanceRule;
use App\Guidance\Nudge;
use App\Guidance\Rules\BudgetOverAllocatedRule;
use App\Guidance\Rules\IncomeNotBudgetedRule;
use App\Models\Budget;
use App\Models\Category;
use App\Models\TrackingEntry;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The two rules about the plan itself: no income in it (income-not-budgeted)
 * and more out than in (budget-over-allocated).
 */
class BudgetPlanGuidanceTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private int $year;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->signIn();
        $this->year = (int) now()->year;
    }

    public function test_both_wait_for_this_years_budget(): void
    {
        Category::factory()->for($this->user)->create();
        // Last year's budget is not this year's.
        $this->budget(Category::factory()->for($this->user)->create(), 5000, $this->year - 1);

        foreach ([app(IncomeNotBudgetedRule::class), app(BudgetOverAllocatedRule::class)] as $rule) {
            $this->assertSame("once {$this->year} has a budget", $rule->dormantReason($this->user));
        }
    }

    public function test_over_allocated_speaks_when_the_plan_spends_more_than_comes_in(): void
    {
        $this->budget(Category::factory()->for($this->user)->income()->create(), 60000);
        $this->budget(Category::factory()->for($this->user)->create(), 55000);
        $this->budget(Category::factory()->for($this->user)->transfer()->create(), 6200);

        $nudge = $this->nudgeFrom(app(BudgetOverAllocatedRule::class));

        $this->assertNotNull($nudge);
        $this->assertSame("Your {$this->year} budget plans \$1,200 more out than in", $nudge->title);
        $this->assertSame('warning', $nudge->severity->variant());
        $this->assertSame(route('budget.index', ['year' => $this->year]), $nudge->ctaUrl);
        $this->assertSame(-1200.0, $nudge->context['remaining']);
    }

    public function test_over_allocated_is_quiet_at_zero_and_in_the_amber_band(): void
    {
        // Every dollar given a job is what many readers aim for.
        $this->budget(Category::factory()->for($this->user)->income()->create(), 60000);
        $spending = $this->budget(Category::factory()->for($this->user)->create(), 60000);

        $this->assertNull($this->nudgeFrom(app(BudgetOverAllocatedRule::class)));

        $spending->update(['amount' => 59990]);
        $this->assertNull($this->nudgeFrom(app(BudgetOverAllocatedRule::class)));
    }

    public function test_over_allocated_reads_the_plan_never_what_was_tracked(): void
    {
        // Disjoint from over-budget: a plan that adds up stays quiet however the
        // months ran.
        $this->budget(Category::factory()->for($this->user)->income()->create(), 60000);
        $groceries = Category::factory()->for($this->user)->create();
        $this->budget($groceries, 1200);

        TrackingEntry::factory()->for($this->user)->for($groceries)->create([
            'year' => $this->year, 'month' => 1, 'amount' => 90000,
        ]);

        $this->assertNull($this->nudgeFrom(app(BudgetOverAllocatedRule::class)));
    }

    public function test_no_income_speaks_once_and_over_allocated_steps_aside(): void
    {
        // A budget with no income is short by every dollar it spends; only the
        // missing income is said.
        Category::factory()->for($this->user)->income()->create();
        $this->budget(Category::factory()->for($this->user)->create(), 38000);

        $this->assertNull($this->nudgeFrom(app(BudgetOverAllocatedRule::class)));

        $nudge = $this->nudgeFrom(app(IncomeNotBudgetedRule::class));
        $this->assertNotNull($nudge);
        $this->assertSame("Your {$this->year} budget has no income in it", $nudge->title);
        $this->assertSame('info', $nudge->severity->variant());
        $this->assertStringContainsString('under Cash In', $nudge->body);
    }

    public function test_no_income_follows_the_readers_wording(): void
    {
        $this->user->settings()->create(['cash_flow_terms' => CashFlowTerms::IncomeExpense]);
        $this->user->unsetRelation('settings');
        $this->budget(Category::factory()->for($this->user)->create(), 1000);

        $this->assertStringContainsString('under Income', $this->nudgeFrom(app(IncomeNotBudgetedRule::class))->body);
    }

    public function test_no_income_needs_spending_as_its_evidence(): void
    {
        // A savings transfer alone is someone trying the planner out.
        $this->budget(Category::factory()->for($this->user)->transfer()->create(), 2400);

        $this->assertNull($this->nudgeFrom(app(IncomeNotBudgetedRule::class)));

        $this->budget(Category::factory()->for($this->user)->income()->create(), 50000);
        $this->budget(Category::factory()->for($this->user)->create(), 1000);

        $this->assertNull($this->nudgeFrom(app(IncomeNotBudgetedRule::class)));
    }

    public function test_both_reach_the_widget(): void
    {
        $this->budget(Category::factory()->for($this->user)->create(), 1000);

        $this->get(route('guidance.index'))
            ->assertOk()
            ->assertSee("Your {$this->year} budget has no income in it");
    }

    private function budget(Category $category, float $amount, ?int $year = null): Budget
    {
        return Budget::factory()->for($this->user)->for($category)->create([
            'year' => $year ?? $this->year,
            'amount' => $amount,
        ]);
    }

    private function nudgeFrom(GuidanceRule $rule): ?Nudge
    {
        return $rule->dormantReason($this->user) === null
            ? $rule->evaluate($this->user)
            : null;
    }
}
