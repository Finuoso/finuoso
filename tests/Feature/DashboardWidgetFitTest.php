<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Budget;
use App\Models\Category;
use App\Models\DashboardWidget;
use App\Models\DebtAccount;
use App\Models\InsuranceLineItem;
use App\Models\InsurancePolicy;
use App\Models\InsurancePolicyPlan;
use App\Models\InsuranceScenario;
use App\Models\InsuredPerson;
use App\Models\RetirementAccount;
use App\Models\RetirementPlan;
use App\Models\SavingsGoal;
use App\Models\TrackingEntry;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The widget fit rule (docs/frontend-rules.md): every dashboard figure is in
 * whole dollars, every piece of copy rendered in two lengths renders both, and
 * the life-insurance list is ranked and capped so it cannot set the height of
 * its row.
 */
class DashboardWidgetFitTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->signIn();
    }

    public function test_every_widget_prints_whole_dollars_and_pairs_its_copy(): void
    {
        $year = (int) now()->year;
        $category = Category::factory()->for($this->user)->create(['name' => 'Groceries']);
        Budget::factory()->for($this->user)->create([
            'category_id' => $category->id, 'year' => $year, 'amount' => 1234.56,
        ]);
        TrackingEntry::factory()->for($this->user)->create([
            'category_id' => $category->id, 'year' => $year, 'month' => (int) now()->month, 'amount' => 987.65,
        ]);
        $account = Account::factory()->for($this->user)->create(['starting_balance' => 1000.37]);
        Transaction::factory()->for($this->user)->for($account)->create([
            'payee' => 'Corner Coffee', 'amount' => -4.51, 'date' => now()->toDateString(),
        ]);
        DebtAccount::factory()->for($this->user)->create([
            'balance' => 5432.10, 'apr_pct' => 18, 'minimum_payment' => 150.25,
        ]);
        RetirementPlan::factory()->for($this->user)->create([
            'birth_date' => '1990-01-01', 'target_retirement_age' => 65, 'target_amount' => 1000000,
        ]);
        RetirementAccount::factory()->for($this->user)->create(['balance' => 20000.55, 'monthly_contribution' => 500]);
        // A funding line short of the goal's $100.03 a month, so the spotlight
        // draws its funding sentence and this test holds it to whole dollars too.
        $funding = Category::factory()->for($this->user)->transfer()->create(['name' => 'Boat Fund']);
        Budget::factory()->for($this->user)->create([
            'category_id' => $funding->id, 'year' => $year, 'amount' => 600.60,
        ]);
        $goal = SavingsGoal::factory()->for($this->user)->create([
            'name' => 'Boat', 'target_amount' => 1200.50, 'current_amount' => 200.25,
            'started_on' => now()->subMonths(2)->toDateString(),
            'target_date' => now()->addMonths(10)->toDateString(),
            'category_id' => $funding->id,
        ]);
        $this->scenario('If Bryan dies', need: 500000.75, cover: 100000);

        foreach ([
            'budget-tracking' => null,
            'savings-goals' => null,
            'retirement-health' => null,
            'life-insurance' => null,
            'net-worth' => null,
            'monthly-cash-flow' => null,
            'debt-payoff' => null,
            'account-spotlight' => ['account_id' => $account->id],
            'savings-goal-spotlight' => ['savings_goal_id' => $goal->id],
            'category-spotlight' => ['category_id' => $category->id],
        ] as $type => $settings) {
            DashboardWidget::factory()->for($this->user)->create(['type' => $type, 'settings' => $settings]);
        }

        $html = $this->get('/dashboard')->assertOk()->getContent();
        $grid = $this->grid($html);
        $this->assertStringContainsString('data-goal-funding', $grid, 'The fixture no longer draws the funding line.');

        // Ten widgets, none of them empty: the fixture is doing its job.
        $this->assertSame(10, substr_count($grid, 'class="col dashboard-widget"'));
        $this->assertStringNotContainsString('btn btn-outline-primary', $grid);

        $this->assertDoesNotMatchRegularExpression('/\$[\d,]+\.\d{2}/', $grid, 'A dashboard figure still prints cents.');

        // Every full-length copy has its compact sibling, and nothing else is in between.
        $full = substr_count($grid, '<span class="fit-full">');
        $this->assertGreaterThan(5, $full);
        $this->assertSame($full, substr_count($grid, '</span><span class="fit-compact">'));
    }

    public function test_insurance_lists_the_most_urgent_three_scenarios(): void
    {
        $this->scenario('Small gap', need: 200000, cover: 100000);
        $this->scenario('Covered', need: 50000, cover: 100000);
        $this->scenario('Big gap', need: 900000, cover: 100000);
        $this->scenario('Middle gap', need: 500000, cover: 100000);
        DashboardWidget::factory()->for($this->user)->create(['type' => 'life-insurance']);

        $html = $this->get('/dashboard')->assertOk()->getContent();

        $this->assertSeeInOrderIn($html, ['Big gap', 'Middle gap', 'Small gap', '+ 1 more scenario']);
        $this->assertStringNotContainsString('title="Covered"', $html);
        // The badge abbreviates in a narrow widget.
        $this->assertStringContainsString('Gap $800K', $html);
    }

    public function test_category_spotlight_paints_a_net_credit_as_an_empty_bar(): void
    {
        $year = (int) now()->year;
        $category = Category::factory()->for($this->user)->create();
        Budget::factory()->for($this->user)->create([
            'category_id' => $category->id, 'year' => $year, 'amount' => 1200,
        ]);
        TrackingEntry::factory()->for($this->user)->create([
            'category_id' => $category->id, 'year' => $year, 'month' => 1, 'amount' => -300,
        ]);
        DashboardWidget::factory()->for($this->user)->create([
            'type' => 'category-spotlight', 'settings' => ['category_id' => $category->id],
        ]);

        $html = $this->get('/dashboard')->assertOk()->getContent();

        $this->assertStringContainsString('style="width: 0%"', $html);
        $this->assertStringContainsString('aria-valuenow="0"', $html);
        $this->assertDoesNotMatchRegularExpression('/width: -\d/', $html);
    }

    private function scenario(string $name, float $need, float $cover): void
    {
        $insured = InsuredPerson::factory()->for($this->user)->create();
        $plan = InsurancePolicyPlan::factory()->for($this->user)->create();
        $scenario = InsuranceScenario::factory()->for($this->user)
            ->create(['name' => $name, 'insured_id' => $insured->id, 'policy_plan_id' => $plan->id]);
        InsuranceLineItem::factory()->for($this->user)->for($scenario, 'scenario')
            ->costAtDeath()->create(['base_amount' => $need, 'growth_pct' => 0]);
        InsurancePolicy::factory()->for($this->user)->for($plan, 'plan')->create([
            'insured_id' => $insured->id,
            'coverage_amount' => $cover,
            'start_year' => $scenario->start_year, 'end_year' => $scenario->end_year,
        ]);
    }

    private function grid(string $html): string
    {
        $start = strpos($html, 'id="dashboardGrid"');
        $end = strpos($html, 'id="dashboardEmpty"');
        $this->assertNotFalse($start);
        $this->assertNotFalse($end);

        return substr($html, $start, $end - $start);
    }

    /** @param list<string> $needles */
    private function assertSeeInOrderIn(string $html, array $needles): void
    {
        $offset = 0;
        foreach ($needles as $needle) {
            $at = strpos($html, $needle, $offset);
            $this->assertNotFalse($at, "'{$needle}' missing or out of order.");
            $offset = $at + strlen($needle);
        }
    }
}
