<?php

namespace Tests\Feature;

use App\Dashboard\WidgetRegistry;
use App\Dashboard\Widgets\CategorySpotlightWidget;
use App\Models\Budget;
use App\Models\Category;
use App\Models\DashboardWidget;
use App\Models\InsuranceLineItem;
use App\Models\InsurancePolicy;
use App\Models\InsurancePolicyPlan;
use App\Models\InsuranceScenario;
use App\Models\InsuredPerson;
use App\Models\RetirementAccount;
use App\Models\RetirementPlan;
use App\Models\SavingsGoal;
use App\Models\TrackingEntry;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DashboardTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->signIn();
    }

    /** The quiet-until-set-up rule: Next Steps carries the one call to action. */
    public function test_an_account_with_no_categories_gets_quiet_widgets_and_no_tip(): void
    {
        $html = $this->get('/dashboard')
            ->assertOk()
            ->assertSee('Dashboard')
            ->assertDontSee('Finuoso Dashboard')
            ->assertDontSee('Set up your budget')
            ->assertDontSee('Create a goal')
            ->assertDontSee('Set up retirement planner')
            ->assertDontSee('Set up a needs analysis')
            ->assertDontSee('id="dashboardHint"', false)
            ->assertSee('href="'.route('budget.setup.start').'"', false)
            ->getContent();

        // Every empty widget keeps its message and says why it has no button.
        $this->assertSame(
            substr_count($html, 'card-body d-flex flex-column align-items-center justify-content-center'),
            substr_count($html, 'Starts once your budget is set up'),
        );
        $this->assertStringNotContainsString('class="btn btn-outline-primary"', $html);
    }

    public function test_once_categories_exist_every_widget_offers_its_own_start_again(): void
    {
        Category::factory()->for($this->user)->create();

        $this->get('/dashboard')
            ->assertOk()
            ->assertSee('Create a goal')
            ->assertSee('Set up retirement planner')
            ->assertSee('Set up a needs analysis')
            ->assertSee('id="dashboardHint"', false)
            ->assertDontSee('Starts once your budget is set up');
    }

    /**
     * Every empty state goes through _empty, which owns the card-body so it can
     * center in it. Pinned to the top — which each widget used to do on its own,
     * inconsistently — a placeholder reads as a truncated first row of data.
     */
    public function test_empty_states_are_centered_by_the_shared_partial(): void
    {
        $html = $this->get('/dashboard')->assertOk()->getContent();

        // One centering card-body per seeded widget — all of them empty except
        // Next Steps, which on an account with no data is the one card that has
        // something to say ("Set up your categories").
        $this->assertSame(
            count(WidgetRegistry::DEFAULTS) - 1,
            substr_count($html, 'card-body d-flex flex-column align-items-center justify-content-center'),
        );

        // A widget with no data has no footer either, so nothing anchors the
        // placeholder to the top of the card — except Next Steps, the one card
        // with something to say here, whose footer always links to /guidance.
        $this->assertSame(1, substr_count($html, 'card-footer'));
    }

    public function test_budget_widget_shows_ytd_and_top_over_budget(): void
    {
        $year = (int) now()->year;
        $month = (int) now()->month;

        $groceries = Category::factory()->for($this->user)->create(['name' => 'Groceries']);
        Budget::factory()->for($this->user)->create([
            'category_id' => $groceries->id, 'year' => $year, 'amount' => 1200, // 100/mo prorated
        ]);
        // Overspend relative to the prorated budget in the current month
        TrackingEntry::factory()->for($this->user)->create([
            'category_id' => $groceries->id, 'year' => $year, 'month' => $month,
            'amount' => 100 * $month * 3,
        ]);

        $this->get('/dashboard')
            ->assertOk()
            ->assertSee('Tracking to Budget')
            ->assertSee('Most over budget')
            ->assertSee('Groceries')
            ->assertSee('Full report');
    }

    public function test_budget_widget_says_nothing_is_tracked_rather_than_praising_an_empty_year(): void
    {
        $year = (int) now()->year;
        $groceries = Category::factory()->for($this->user)->create(['name' => 'Groceries']);
        Budget::factory()->for($this->user)->create(['category_id' => $groceries->id, 'year' => $year, 'amount' => 1200]);

        $this->get('/dashboard')->assertOk()
            ->assertSee("Nothing tracked for {$year} yet.")
            // Through the shared empty state (the widget empty-state rule), whose
            // action is a button-styled link to the worksheet.
            ->assertSee('<a class="btn btn-outline-primary" href="'.route('tracking.index', ['year' => $year]).'"', false)
            ->assertDontSee('Nice work')
            ->assertDontSee('Most over budget');
    }

    /**
     * The persona: five months tracked by December. The widget used to weigh
     * them against twelve months of budget ("$15,345 of $37,332 … 41%"), so a
     * line spending at twice its pace read as under budget. It now measures
     * over the tracked months, as Forecast and Plan Accuracy do, and names the
     * earlier months the calendar passed with nothing in them.
     */
    public function test_budget_widget_measures_over_tracked_months_and_names_the_gap(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 14));
        $groceries = Category::factory()->for($this->user)->create(['name' => 'Groceries']);
        Budget::factory()->for($this->user)->create(['category_id' => $groceries->id, 'year' => 2026, 'amount' => 12000]);
        foreach ([6, 7, 8, 9, 10] as $month) {
            // $2,000 a month against a $1,000-a-month budget: twice its pace.
            TrackingEntry::factory()->for($this->user)->create([
                'category_id' => $groceries->id, 'year' => 2026, 'month' => $month, 'amount' => 2000,
            ]);
        }

        $this->get('/dashboard')->assertOk()
            // $10,000 against five twelfths of $12,000, not against all of it.
            ->assertSee('$10,000')
            ->assertSee('$5,000')
            ->assertSee('budgeted for 5&nbsp;tracked months', false)
            ->assertDontSee('through 12')
            ->assertSee('Most over budget')
            ->assertSee('200%')
            // January to May and November; December is the month in progress.
            ->assertSee('6 earlier months of 2026 are not tracked yet')
            ->assertSee(route('tracking.index', ['year' => 2026, 'month' => 1]), false);
    }

    /**
     * Item C's persona: joined December 14 and finished the starter wizard, so
     * the year carries a full budget and nothing is tracked. It used to read
     * "$0 of $33,216 budgeted through 12 months".
     */
    public function test_a_december_newcomers_widget_has_nothing_to_compare_yet(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 14));
        $rent = Category::factory()->for($this->user)->create(['name' => 'Rent']);
        Budget::factory()->for($this->user)->create(['category_id' => $rent->id, 'year' => 2026, 'amount' => 33216]);

        $this->get('/dashboard')->assertOk()
            ->assertSee('Nothing tracked for 2026 yet.')
            ->assertDontSee('$33,216')
            ->assertDontSee('tracked months')
            ->assertDontSee('not tracked yet');
    }

    /** The spotlight shares the component, so it shares the measure. */
    public function test_category_spotlight_measures_over_tracked_months_too(): void
    {
        $this->travelTo(now()->setDate(2026, 12, 14));
        $groceries = Category::factory()->for($this->user)->create(['name' => 'Groceries']);
        Budget::factory()->for($this->user)->create(['category_id' => $groceries->id, 'year' => 2026, 'amount' => 12000]);
        TrackingEntry::factory()->for($this->user)->create([
            'category_id' => $groceries->id, 'year' => 2026, 'month' => 3, 'amount' => 900,
        ]);
        $widget = DashboardWidget::factory()->for($this->user)->create([
            'type' => 'category-spotlight', 'settings' => ['category_id' => $groceries->id],
        ]);

        $data = app(CategorySpotlightWidget::class)->data($widget);

        $this->assertSame(1, $data['tracked_months']);
        $this->assertSame(1000.0, $data['row']->expected_ytd, 'one twelfth, not twelve');
        $this->assertSame(900.0, $data['row']->actual_ytd);
    }

    public function test_budget_widget_praises_a_tracked_year_with_nothing_over_budget(): void
    {
        $year = (int) now()->year;
        $groceries = Category::factory()->for($this->user)->create(['name' => 'Groceries']);
        Budget::factory()->for($this->user)->create(['category_id' => $groceries->id, 'year' => $year, 'amount' => 1200]);
        TrackingEntry::factory()->for($this->user)->create([
            'category_id' => $groceries->id, 'year' => $year, 'month' => (int) now()->month, 'amount' => 1,
        ]);

        $this->get('/dashboard')->assertOk()
            ->assertSee('No categories over budget. Nice work!')
            ->assertDontSee('Nothing tracked for')
            ->assertDontSee('Most over budget');
    }

    public function test_savings_widget_summarizes_goal_status(): void
    {
        SavingsGoal::factory()->for($this->user)->create([
            'name' => 'Emergency Fund', 'target_amount' => 1000, 'current_amount' => 900,
            'started_on' => now()->subMonths(6)->toDateString(),
            'target_date' => now()->addMonths(6)->toDateString(),
        ]);

        $this->get('/dashboard')
            ->assertOk()
            ->assertSee('1 on track')
            ->assertSee('Emergency Fund');
    }

    public function test_retirement_widget_shows_health_score(): void
    {
        RetirementPlan::factory()->for($this->user)->create([
            'birth_date' => '1990-01-01', 'target_retirement_age' => 65, 'target_amount' => 1000000,
        ]);
        RetirementAccount::factory()->for($this->user)->create([
            'balance' => 200000, 'monthly_contribution' => 1000,
            'employer_match_monthly' => 500, 'expected_return_pct' => 7,
        ]);

        $this->get('/dashboard')
            ->assertOk()
            ->assertSee('Retirement Health')
            ->assertSee('until retirement')
            ->assertSee('Full planner');
    }

    public function test_insurance_widget_shows_gap_per_scenario(): void
    {
        $bryan = InsuredPerson::factory()->for($this->user)->create(['name' => 'Bryan']);
        $plan = InsurancePolicyPlan::factory()->for($this->user)->create();
        $scenario = InsuranceScenario::factory()->for($this->user)
            ->create(['name' => 'If Bryan dies', 'insured_id' => $bryan->id, 'policy_plan_id' => $plan->id]);
        InsuranceLineItem::factory()->for($this->user)->for($scenario, 'scenario')
            ->costAtDeath()->create(['base_amount' => 500000, 'growth_pct' => 0]);
        InsurancePolicy::factory()->for($this->user)->for($plan, 'plan')->create([
            'insured_id' => $bryan->id,
            'coverage_amount' => 100000,
            'start_year' => $scenario->start_year, 'end_year' => $scenario->end_year,
        ]);

        $this->get('/dashboard')
            ->assertOk()
            ->assertSee('Life Insurance')
            ->assertSee('If Bryan dies')
            ->assertSee('Largest coverage gap')
            ->assertSee('Open planner');
    }

    public function test_insurance_widget_reports_full_coverage(): void
    {
        $insured = InsuredPerson::factory()->for($this->user)->create();
        $plan = InsurancePolicyPlan::factory()->for($this->user)->create();
        $scenario = InsuranceScenario::factory()->for($this->user)
            ->create(['insured_id' => $insured->id, 'policy_plan_id' => $plan->id]);
        InsuranceLineItem::factory()->for($this->user)->for($scenario, 'scenario')
            ->costAtDeath()->create(['base_amount' => 50000, 'growth_pct' => 0]);
        InsurancePolicy::factory()->for($this->user)->for($plan, 'plan')->create([
            'insured_id' => $insured->id,
            'coverage_amount' => 1000000,
            'start_year' => $scenario->start_year, 'end_year' => $scenario->end_year,
        ]);

        $this->get('/dashboard')
            ->assertOk()
            ->assertSee('Fully covered');
    }

    /**
     * The widget's third state. A scenario whose cover meets the need today and
     * stops later used to wear the same green "Covered" badge as one that holds
     * enough for the whole horizon — the same blind spot the Outlook tile had.
     */
    public function test_insurance_widget_flags_a_scenario_whose_cover_runs_out(): void
    {
        $insured = InsuredPerson::factory()->for($this->user)->create();
        $plan = InsurancePolicyPlan::factory()->for($this->user)->create();
        $scenario = InsuranceScenario::factory()->for($this->user)->create([
            'insured_id' => $insured->id, 'policy_plan_id' => $plan->id,
            'start_year' => (int) now()->year, 'end_year' => (int) now()->year + 20,
        ]);
        InsuranceLineItem::factory()->for($this->user)->for($scenario, 'scenario')
            ->costAtDeath()->create(['base_amount' => 100000, 'growth_pct' => 0]);
        InsurancePolicy::factory()->for($this->user)->for($plan, 'plan')->create([
            'insured_id' => $insured->id,
            'coverage_amount' => 100000,
            'start_year' => $scenario->start_year, 'end_year' => $scenario->start_year + 4,
        ]);

        $this->get('/dashboard')
            ->assertOk()
            // Covered today, so the headline is still the happy one ...
            ->assertSee('Fully covered')
            // ... and the per-scenario badge is the one that has to say otherwise.
            ->assertSee('Short from '.($scenario->start_year + 5));
    }

    /**
     * A scenario with no line items has a $0 gap only because nothing is
     * entered, so the widget must not call it covered: it used to headline
     * "Fully covered" over a scenario nobody had described yet.
     */
    public function test_insurance_widget_does_not_call_an_empty_scenario_covered(): void
    {
        $insured = InsuredPerson::factory()->for($this->user)->create();
        InsuranceScenario::factory()->for($this->user)
            ->create(['name' => 'If Bryan dies', 'insured_id' => $insured->id, 'policy_plan_id' => null]);

        $this->get('/dashboard')
            ->assertOk()
            ->assertSee('If Bryan dies')
            ->assertSee('Not set up')
            ->assertSee('No needs yet')
            ->assertDontSee('Fully covered')
            ->assertDontSee('self-insured');
    }
}
