<?php

namespace Tests\Unit;

use App\Enums\CashFlow;
use App\Enums\GoalTargetSource;
use App\Enums\InsuranceLineItemKind;
use App\Models\Budget;
use App\Models\Category;
use App\Models\DebtAccount;
use App\Models\InsuranceLineItem;
use App\Models\InsuranceScenario;
use App\Models\SavingsGoal;
use App\Models\TrackingEntry;
use App\Models\User;
use App\Services\GoalTargetEstimator;
use App\Services\RetirementSpendEstimator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class GoalTargetEstimatorTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private GoalTargetEstimator $estimator;

    private Carbon $today;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->signIn();
        $this->estimator = app(GoalTargetEstimator::class);
        $this->today = Carbon::parse('2026-09-06');
    }

    private function category(string $name, string $group, CashFlow $flow = CashFlow::Expense): Category
    {
        return Category::factory()->for($this->user)->create([
            'name' => $name,
            'group_name' => $group,
            'cash_flow' => $flow,
        ]);
    }

    /** Tracked spend for a category across the first `$months` months of a year. */
    private function track(Category $category, int $year, float $perMonth, int $months = 12): void
    {
        for ($month = 1; $month <= $months; $month++) {
            TrackingEntry::factory()->for($this->user)->for($category)->create([
                'year' => $year,
                'month' => $month,
                'amount' => $perMonth,
            ]);
        }
    }

    // ---------------------------------------------------------------- months of expenses

    public function test_the_emergency_fund_is_months_of_tracked_spending(): void
    {
        $this->track($this->category('Rent', 'Housing'), 2026, 1200);
        $this->track($this->category('Groceries', 'Food'), 2026, 600);

        $result = $this->estimator->recommend(
            GoalTargetSource::MonthsOfExpenses,
            ['months' => 6],
            $this->today,
        );

        $this->assertTrue($result->available());
        $this->assertSame(1800.0, $result->basis);
        $this->assertSame(10800.0, $result->amount);
        $this->assertSame(2026, $result->sourceYear);
        $this->assertStringContainsString('tracked 2026', (string) $result->sourceNote);
    }

    public function test_a_part_tracked_year_reads_as_a_rate_not_as_a_short_year(): void
    {
        // Three months of tracking is a rate, not a year that cost a quarter of
        // what it did — the scaling groupSpend() already owns.
        $this->track($this->category('Rent', 'Housing'), 2026, 1200, months: 3);

        $result = $this->estimator->recommend(
            GoalTargetSource::MonthsOfExpenses,
            ['months' => 3],
            $this->today,
        );

        $this->assertSame(1200.0, $result->basis);
        $this->assertSame(3600.0, $result->amount);
    }

    public function test_it_falls_back_to_the_budget_when_nothing_is_tracked(): void
    {
        $category = $this->category('Rent', 'Housing');
        Budget::factory()->for($this->user)->for($category)->create([
            'year' => 2026,
            'amount' => 24000,
        ]);

        $result = $this->estimator->recommend(
            GoalTargetSource::MonthsOfExpenses,
            ['months' => 6],
            $this->today,
        );

        $this->assertSame(2000.0, $result->basis);
        $this->assertSame(12000.0, $result->amount);
        $this->assertStringContainsString('2026 budget', (string) $result->sourceNote);
    }

    public function test_no_spending_anywhere_is_unavailable_rather_than_zero(): void
    {
        // The distinction this whole object exists for: "you have not tracked or
        // budgeted anything" is not "you need a $0 emergency fund".
        $this->category('Rent', 'Housing');

        $result = $this->estimator->recommend(
            GoalTargetSource::MonthsOfExpenses,
            ['months' => 6],
            $this->today,
        );

        $this->assertFalse($result->available());
        $this->assertNull($result->amount);
        $this->assertStringContainsString('no spending here', (string) $result->reason);
    }

    public function test_the_basis_can_be_narrowed_to_chosen_groups(): void
    {
        $this->track($this->category('Rent', 'Housing'), 2026, 1200);
        $this->track($this->category('Groceries', 'Food'), 2026, 600);
        $this->track($this->category('Concerts', 'Fun'), 2026, 400);

        $result = $this->estimator->recommend(
            GoalTargetSource::MonthsOfExpenses,
            ['months' => 6, 'groups' => ['Housing', 'Food']],
            $this->today,
        );

        $this->assertSame(1800.0, $result->basis);
        $this->assertSame(10800.0, $result->amount);
        $this->assertStringContainsString('Housing and Food', $result->basisNoun);
    }

    public function test_a_group_that_no_longer_exists_degrades_rather_than_throwing(): void
    {
        // A renamed group should cost the goal its basis and earn a drift nudge,
        // not 500 the page.
        $this->track($this->category('Rent', 'Housing'), 2026, 1200);

        $result = $this->estimator->recommend(
            GoalTargetSource::MonthsOfExpenses,
            ['months' => 6, 'groups' => ['Gone']],
            $this->today,
        );

        $this->assertFalse($result->available());
        $this->assertStringContainsString('groups you picked', (string) $result->reason);
    }

    public function test_income_is_never_part_of_the_expense_basis(): void
    {
        $this->track($this->category('Rent', 'Housing'), 2026, 1200);
        $this->track($this->category('Salary', 'Income', CashFlow::Income), 2026, 5000);

        $result = $this->estimator->recommend(
            GoalTargetSource::MonthsOfExpenses,
            ['months' => 1],
            $this->today,
        );

        $this->assertSame(1200.0, $result->basis);
    }

    public function test_the_month_count_is_clamped(): void
    {
        $this->track($this->category('Rent', 'Housing'), 2026, 100);

        $this->assertSame(3600.0, $this->estimator->recommend(
            GoalTargetSource::MonthsOfExpenses,
            ['months' => 999],
            $this->today,
        )->amount);
    }

    public function test_it_quotes_the_same_monthly_figure_as_the_retirement_worksheet(): void
    {
        // The reason RetirementSpendEstimator::groupSpend() is public. Two
        // surfaces asking "what does this person spend in a month" out of the
        // same data must not answer differently.
        $this->track($this->category('Rent', 'Housing'), 2026, 1234.56);
        $this->track($this->category('Groceries', 'Food'), 2026, 789.01);

        $goalBasis = $this->estimator->recommend(
            GoalTargetSource::MonthsOfExpenses,
            ['months' => 1],
            $this->today,
        )->basis;

        $worksheet = app(RetirementSpendEstimator::class)->seed(null, $this->today);

        $this->assertSame(round($worksheet['today_total'], 2), $goalBasis);
    }

    // ---------------------------------------------------------------- annual budget

    public function test_a_sinking_fund_is_a_years_budget_for_one_category(): void
    {
        $category = $this->category('Car insurance', 'Insurance');
        Budget::factory()->for($this->user)->for($category)->create([
            'year' => 2026,
            'amount' => 1440,
        ]);

        $result = $this->estimator->recommend(
            GoalTargetSource::AnnualBudget,
            ['category_id' => $category->id],
            $this->today,
        );

        $this->assertTrue($result->available());
        $this->assertSame(1440.0, $result->basis);
        // The target is the annual figure itself, not a multiple of it.
        $this->assertSame(1440.0, $result->amount);
        $this->assertStringContainsString('Car insurance', $result->basisNoun);
    }

    public function test_a_sinking_fund_can_take_a_whole_group(): void
    {
        $insurance = $this->category('Car insurance', 'Insurance');
        $home = $this->category('Home insurance', 'Insurance');
        Budget::factory()->for($this->user)->for($insurance)->create(['year' => 2026, 'amount' => 1440]);
        Budget::factory()->for($this->user)->for($home)->create(['year' => 2026, 'amount' => 960]);

        $result = $this->estimator->recommend(
            GoalTargetSource::AnnualBudget,
            ['group_name' => 'Insurance'],
            $this->today,
        );

        $this->assertSame(2400.0, $result->amount);
    }

    public function test_an_income_line_cannot_back_a_sinking_fund(): void
    {
        // Saving up a year of your own salary is not what this control is for.
        $salary = $this->category('Salary', 'Income', CashFlow::Income);
        Budget::factory()->for($this->user)->for($salary)->create(['year' => 2026, 'amount' => 60000]);

        $result = $this->estimator->recommend(
            GoalTargetSource::AnnualBudget,
            ['category_id' => $salary->id],
            $this->today,
        );

        $this->assertFalse($result->available());
        $this->assertStringContainsString('not one of yours', (string) $result->reason);
    }

    public function test_a_transfer_line_can_back_a_sinking_fund(): void
    {
        $category = $this->category('Vacation fund', 'Transfers', CashFlow::Transfer);
        Budget::factory()->for($this->user)->for($category)->create(['year' => 2026, 'amount' => 3600]);

        $result = $this->estimator->recommend(
            GoalTargetSource::AnnualBudget,
            ['category_id' => $category->id],
            $this->today,
        );

        $this->assertSame(3600.0, $result->amount);
    }

    public function test_an_unbudgeted_line_is_unavailable_rather_than_zero(): void
    {
        $category = $this->category('Car insurance', 'Insurance');

        $result = $this->estimator->recommend(
            GoalTargetSource::AnnualBudget,
            ['category_id' => $category->id],
            $this->today,
        );

        $this->assertFalse($result->available());
        $this->assertStringContainsString('Nothing is budgeted', (string) $result->reason);
    }

    public function test_another_users_category_is_not_reachable(): void
    {
        $other = User::factory()->create();
        $theirs = Category::factory()->for($other)->create(['cash_flow' => CashFlow::Expense]);
        Budget::factory()->for($other)->for($theirs)->create(['year' => 2026, 'amount' => 5000]);

        $result = $this->estimator->recommend(
            GoalTargetSource::AnnualBudget,
            ['category_id' => $theirs->id],
            $this->today,
        );

        $this->assertFalse($result->available());
    }

    public function test_naming_no_line_at_all_is_unavailable(): void
    {
        $result = $this->estimator->recommend(GoalTargetSource::AnnualBudget, [], $this->today);

        $this->assertFalse($result->available());
        $this->assertStringContainsString('Pick the budget line', (string) $result->reason);
    }

    // ---------------------------------------------------------------- debt balances

    public function test_the_debt_freedom_fund_totals_what_is_owed(): void
    {
        DebtAccount::factory()->for($this->user)->create(['name' => 'Visa', 'balance' => 3200]);
        DebtAccount::factory()->for($this->user)->create(['name' => 'Car loan', 'balance' => 9800]);

        $result = $this->estimator->recommend(GoalTargetSource::DebtBalances, [], $this->today);

        $this->assertTrue($result->available());
        $this->assertSame(13000.0, $result->amount);
        $this->assertStringContainsString('all your debts', $result->basisNoun);
    }

    public function test_the_debt_freedom_fund_can_be_narrowed_to_chosen_debts(): void
    {
        $visa = DebtAccount::factory()->for($this->user)->create(['name' => 'Visa', 'balance' => 3200]);
        DebtAccount::factory()->for($this->user)->create(['name' => 'Car loan', 'balance' => 9800]);

        $result = $this->estimator->recommend(
            GoalTargetSource::DebtBalances,
            ['debt_ids' => [$visa->id]],
            $this->today,
        );

        $this->assertSame(3200.0, $result->amount);
        $this->assertStringContainsString('Visa', $result->basisNoun);
    }

    public function test_a_debt_deleted_since_the_goal_was_saved_degrades_rather_than_throwing(): void
    {
        $visa = DebtAccount::factory()->for($this->user)->create(['name' => 'Visa', 'balance' => 3200]);

        $result = $this->estimator->recommend(
            GoalTargetSource::DebtBalances,
            ['debt_ids' => [$visa->id, $visa->id + 999]],
            $this->today,
        );

        $this->assertSame(3200.0, $result->amount);
    }

    public function test_no_debts_is_unavailable_rather_than_zero(): void
    {
        $result = $this->estimator->recommend(GoalTargetSource::DebtBalances, [], $this->today);

        $this->assertFalse($result->available());
        $this->assertStringContainsString('no debts here', (string) $result->reason);
    }

    public function test_another_users_debts_are_not_counted(): void
    {
        DebtAccount::factory()->for(User::factory()->create())->create(['balance' => 5000]);

        $this->assertFalse(
            $this->estimator->recommend(GoalTargetSource::DebtBalances, [], $this->today)->available(),
        );
    }

    // ---------------------------------------------------------------- insurance gap

    public function test_the_self_insurance_fund_reads_the_scenarios_coverage_gap(): void
    {
        $scenario = InsuranceScenario::factory()->for($this->user)->create(['name' => 'Base case']);
        InsuranceLineItem::factory()->for($this->user)->for($scenario, 'scenario')->create([
            'kind' => InsuranceLineItemKind::CostAtDeath,
            'base_amount' => 250000,
            'growth_pct' => 0,
        ]);

        $result = $this->estimator->recommend(
            GoalTargetSource::InsuranceGap,
            ['scenario_id' => $scenario->id],
            $this->today,
        );

        $this->assertTrue($result->available());
        $this->assertSame(250000.0, $result->amount);
        $this->assertStringContainsString('Base case', $result->basisNoun);
    }

    public function test_a_scenario_with_no_shortfall_is_unavailable_rather_than_zero(): void
    {
        // "Your cover is enough" is a real and good answer, and it is not a
        // savings goal.
        $scenario = InsuranceScenario::factory()->for($this->user)->create(['name' => 'Base case']);

        $result = $this->estimator->recommend(
            GoalTargetSource::InsuranceGap,
            ['scenario_id' => $scenario->id],
            $this->today,
        );

        $this->assertFalse($result->available());
        $this->assertStringContainsString('no needs analysis', (string) $result->reason);
    }

    public function test_another_users_scenario_is_not_reachable(): void
    {
        $theirs = InsuranceScenario::factory()->for(User::factory()->create())->create();

        $result = $this->estimator->recommend(
            GoalTargetSource::InsuranceGap,
            ['scenario_id' => $theirs->id],
            $this->today,
        );

        $this->assertFalse($result->available());
        $this->assertStringContainsString('not one of yours', (string) $result->reason);
    }

    // ---------------------------------------------------------------- refresh and drift

    public function test_a_typed_goal_has_nothing_to_refresh(): void
    {
        $goal = SavingsGoal::factory()->for($this->user)->create(['target_amount' => 5000]);

        $this->assertNull($this->estimator->refresh($goal, $this->today));
        $this->assertNull($this->estimator->drift($goal, $this->today));
    }

    public function test_drift_compares_against_the_recipe_not_the_stored_target(): void
    {
        // The user rounded $10,800 up to $11,000. That is not drift, and the
        // baseline is the derivation's own amount so it does not read as any.
        $this->track($this->category('Rent', 'Housing'), 2026, 1800);

        $committed = $this->estimator->recommend(
            GoalTargetSource::MonthsOfExpenses,
            ['months' => 6],
            $this->today,
        );

        $goal = SavingsGoal::factory()->for($this->user)->create([
            'target_amount' => 11000,
            'target_source' => GoalTargetSource::MonthsOfExpenses,
            'target_derivation' => $committed->derivation($this->today)->toArray(),
        ]);

        $drift = $this->estimator->drift($goal, $this->today);

        $this->assertSame(10800.0, $drift['was']);
        $this->assertSame(10800.0, $drift['now']);
        $this->assertSame(0.0, $drift['delta']);
    }

    public function test_drift_reports_the_world_moving_in_both_directions(): void
    {
        $rent = $this->category('Rent', 'Housing');
        $this->track($rent, 2026, 1800);

        $goal = SavingsGoal::factory()->for($this->user)->create([
            'target_amount' => 10800,
            'target_source' => GoalTargetSource::MonthsOfExpenses,
            'target_derivation' => $this->estimator
                ->recommend(GoalTargetSource::MonthsOfExpenses, ['months' => 6], $this->today)
                ->derivation($this->today)
                ->toArray(),
        ]);

        // Rent went up.
        TrackingEntry::where('category_id', $rent->id)->update(['amount' => 2000]);

        $drift = $this->estimator->drift($goal->fresh(), $this->today);

        $this->assertSame(10800.0, $drift['was']);
        $this->assertSame(12000.0, $drift['now']);
        $this->assertSame(1200.0, $drift['delta']);

        // And back down again — a fall is news the user earned, not a warning.
        TrackingEntry::where('category_id', $rent->id)->update(['amount' => 1500]);

        $drift = $this->estimator->drift($goal->fresh(), $this->today);

        $this->assertSame(-1800.0, $drift['delta']);
    }

    public function test_drift_is_silent_when_the_recipe_can_no_longer_be_run(): void
    {
        $goal = SavingsGoal::factory()->for($this->user)->create([
            'target_amount' => 10800,
            'target_source' => GoalTargetSource::MonthsOfExpenses,
            'target_derivation' => ['source' => 'months_of_expenses', 'params' => ['months' => 6], 'basis' => 1800],
        ]);

        // No tracked or budgeted spending exists, so there is no fresh figure to
        // compare against — silence, not a nudge about a number nobody has.
        $this->assertNull($this->estimator->drift($goal, $this->today));
    }

    // ---------------------------------------------------------------- income tax

    /** Rafael: self-employed, about $1,000 of a $3,426 month set aside for tax. */
    private function rafael(): void
    {
        $this->track($this->category('Rent', 'Housing'), 2026, 1800);
        $this->track($this->category('Property Tax', 'Housing'), 2026, 126);
        $this->track($this->category('Groceries', 'Food'), 2026, 500);
        $this->track($this->category('Taxes', 'Taxes'), 2026, 1000);
    }

    public function test_income_tax_is_counted_until_the_reader_leaves_it_out(): void
    {
        $this->rafael();

        $with = $this->estimator->recommend(GoalTargetSource::MonthsOfExpenses, ['months' => 6], $this->today);
        $without = $this->estimator->recommend(GoalTargetSource::MonthsOfExpenses, ['months' => 6, 'skip_income_tax' => '1'], $this->today);

        $this->assertSame(3426.0, $with->basis);
        $this->assertSame('a month of expenses', $with->basisNoun);
        // Property tax is still owed with no income, so it stays.
        $this->assertSame(2426.0, $without->basis);
        $this->assertSame(14556.0, $without->amount);
        $this->assertSame('a month of expenses, without income tax', $without->basisNoun);
        $this->assertSame(['monthly' => 1000.0, 'names' => ['Taxes']], $this->estimator->incomeTax([], $this->today));
    }

    public function test_the_choice_rides_in_the_recipe_so_a_retarget_keeps_it(): void
    {
        $this->rafael();
        $recipe = $this->estimator
            ->recommend(GoalTargetSource::MonthsOfExpenses, ['months' => 6, 'skip_income_tax' => '1'], $this->today)
            ->derivation($this->today);

        $this->assertTrue($recipe->skipsIncomeTax());
        $again = $this->estimator->recommend(GoalTargetSource::MonthsOfExpenses, $recipe->params, $this->today);
        $this->assertSame($recipe->basis, $again->basis);
    }

    public function test_income_tax_outside_the_chosen_groups_is_not_taken_off_them(): void
    {
        $this->rafael();

        $result = $this->estimator->recommend(
            GoalTargetSource::MonthsOfExpenses,
            ['months' => 1, 'groups' => ['Food'], 'skip_income_tax' => '1'],
            $this->today,
        );

        $this->assertSame(500.0, $result->basis);
        $this->assertSame('a month across Food', $result->basisNoun);
        $this->assertSame(['monthly' => 0.0, 'names' => []], $this->estimator->incomeTax(['Food'], $this->today));
    }

    public function test_income_tax_uses_its_groups_months_and_the_budget_when_nothing_is_tracked(): void
    {
        // Paid in one month of the three the group carries: a third of it a month.
        $taxes = $this->category('Estimated Taxes', 'Taxes');
        $this->track($taxes, 2026, 1500, months: 1);
        $this->track($this->category('Property Tax', 'Taxes'), 2026, 200, months: 3);
        $this->assertSame(500.0, $this->estimator->incomeTax([], $this->today)['monthly']);

        TrackingEntry::query()->delete();
        Budget::factory()->for($this->user)->for($taxes)->create(['year' => 2026, 'amount' => 6000]);
        $this->assertSame(500.0, $this->estimator->incomeTax([], $this->today)['monthly']);
    }
}
