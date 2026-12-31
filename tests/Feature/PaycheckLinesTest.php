<?php

namespace Tests\Feature;

use App\Dashboard\Widgets\BudgetTrackingWidget;
use App\Enums\BudgetAmountDisplay;
use App\Enums\CashFlow;
use App\Enums\GivingIncomeBase;
use App\Enums\GivingPoolSource;
use App\Enums\InsuranceLineItemKind;
use App\Enums\PayrollPart;
use App\Giving\GivingPoolAdvisor;
use App\Guidance\Rules\OverBudgetRule;
use App\Models\Budget;
use App\Models\Category;
use App\Models\DashboardWidget;
use App\Models\GivingPlan;
use App\Models\RetirementAccount;
use App\Models\RetirementPlan;
use App\Models\TrackingEntry;
use App\Models\User;
use App\Services\BudgetFocusService;
use App\Services\BudgetReportCsvService;
use App\Services\BudgetReportService;
use App\Services\GoalTargetEstimator;
use App\Services\InsuranceNeedsStarter;
use App\Services\RetirementSpendEstimator;
use App\Support\TakeHomePay;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * The paycheck rule (docs/budget-planner-rules.md): a line marked as taken out
 * of a paycheck, everything that reads the mark, and that a budget with no mark
 * reads exactly as it did.
 */
class PaycheckLinesTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Carbon $today;

    protected function setUp(): void
    {
        parent::setUp();
        $this->today = Carbon::create(2026, 6, 15);
        $this->travelTo($this->today);
        $this->user = $this->signIn();
    }

    /** A budgeted line, tracked at a twelfth of it from January to May. */
    private function line(string $name, float $budget, CashFlow $flow = CashFlow::Expense, string $group = 'Living'): Category
    {
        $category = Category::factory()->for($this->user)->create(['name' => $name, 'group_name' => $group, 'cash_flow' => $flow]);
        Budget::factory()->for($this->user)->create(['category_id' => $category->id, 'year' => 2026, 'amount' => $budget]);
        foreach (range(1, 5) as $month) {
            TrackingEntry::factory()->for($this->user)->create([
                'category_id' => $category->id, 'year' => 2026, 'month' => $month, 'amount' => $budget / 12,
            ]);
        }

        return $category;
    }

    /**
     * $120,000 of pay, $24,000 of payroll tax, $12,000 to a 401(k) and $60,000
     * of living. The tax's name is one the by-name list does not know.
     *
     * @return array{salary: Category, tax: Category, saving: Category, living: Category}
     */
    private function household(): array
    {
        return [
            'salary' => $this->line('Salary', 120000, CashFlow::Income, 'Pay'),
            'tax' => $this->line('Social Security & Medicare Tax', 24000, group: 'Payroll'),
            'saving' => $this->line('401(k)', 12000, CashFlow::Transfer, 'Saving'),
            'living' => $this->line('Groceries', 60000),
        ];
    }

    private function mark(Category $category, PayrollPart $part): void
    {
        $category->update(['payroll_part' => $part]);
    }

    private function savingsRate(): array
    {
        return app(BudgetReportService::class)->savingsRate([2026]);
    }

    // ---------------------------------------------------------------- the mark

    public function test_the_edit_form_marks_a_line_and_takes_the_mark_off(): void
    {
        ['tax' => $tax] = $this->household();
        $fields = ['name' => $tax->name, 'group_name' => 'Payroll', 'show_as' => 0];

        $this->putJson("/categories/{$tax->id}", $fields + ['payroll_part' => 'tax'])->assertOk();
        $this->assertSame(PayrollPart::Tax, $tax->refresh()->payroll_part);

        // A caller that does not send the field leaves it alone.
        $this->putJson("/categories/{$tax->id}", $fields)->assertOk();
        $this->assertSame(PayrollPart::Tax, $tax->refresh()->payroll_part);

        $this->putJson("/categories/{$tax->id}", $fields + ['payroll_part' => ''])->assertOk();
        $this->assertNull($tax->refresh()->payroll_part);
    }

    public function test_a_line_can_only_be_what_its_section_allows(): void
    {
        ['salary' => $salary, 'saving' => $saving] = $this->household();
        $put = fn (Category $category, string $part) => $this->putJson("/categories/{$category->id}", [
            'name' => $category->name, 'group_name' => $category->group_name, 'show_as' => 0, 'payroll_part' => $part,
        ]);

        $put($salary, 'deduction')->assertJsonValidationErrors('payroll_part');
        $put($saving, 'tax')->assertJsonValidationErrors('payroll_part');
        $put($saving, 'deduction')->assertOk();
    }

    // ------------------------------------------------------------ take-home pay

    public function test_take_home_pay_is_income_less_the_marked_lines(): void
    {
        ['tax' => $tax, 'saving' => $saving] = $this->household();
        $this->assertNull(TakeHomePay::budgeted(2026));

        $this->mark($tax, PayrollPart::Tax);
        $this->mark($saving, PayrollPart::Deduction);

        $this->assertSame(84000.0, TakeHomePay::budgeted(2026));
        $this->assertNull(TakeHomePay::budgeted(2025));
        $this->get('/budget/2026')->assertOk()->assertSee('$84,000.00');
    }

    public function test_the_planner_hides_take_home_pay_until_a_line_is_marked(): void
    {
        ['tax' => $tax] = $this->household();
        $row = fn (): string => preg_match('/<tr id="takeHomeRow" class="([^"]*)"/', $this->get('/budget/2026')->getContent(), $m) ? $m[1] : 'missing';

        $this->assertStringContainsString('d-none', $row());
        $this->mark($tax, PayrollPart::Tax);
        $this->assertStringNotContainsString('d-none', $row());
    }

    // ------------------------------------------------------------- savings rate

    public function test_the_savings_rate_has_a_second_basis_once_tax_is_marked(): void
    {
        ['tax' => $tax, 'saving' => $saving] = $this->household();
        $before = $this->savingsRate();
        $this->assertSame([0.3], $before['rates']);
        $this->assertNull($before['afterTax']);

        // Another deduction is not tax, so it offers no second rate.
        $this->mark($saving, PayrollPart::Deduction);
        $this->assertNull($this->savingsRate()['afterTax']);

        $this->mark($tax, PayrollPart::Tax);
        $after = $this->savingsRate();
        $this->assertSame([0.3], $after['rates']);
        $this->assertSame([0.375], $after['afterTax']);
    }

    public function test_the_report_offers_the_choice_only_where_it_changes_something(): void
    {
        ['tax' => $tax] = $this->household();
        $this->get('/reports/budget/2026')->assertOk()->assertDontSee('id="savingsRateBasis"', false);

        $this->mark($tax, PayrollPart::Tax);
        $this->get('/reports/budget/2026')->assertOk()
            ->assertSee('id="savingsRateBasis"', false)
            ->assertSee('<option value="after_tax" selected>After tax</option>', false)
            ->assertSee('income after tax');

        $this->putJson('/settings/view-preference', ['key' => 'report.savings_rate_basis', 'value' => 'before_tax'])->assertOk();
        $this->get('/reports/budget/2026')
            ->assertSee('<option value="before_tax" selected>Before tax</option>', false)
            ->assertDontSee('income after tax');
    }

    public function test_the_export_carries_both_rates_whichever_is_on_screen(): void
    {
        ['tax' => $tax] = $this->household();
        $rows = fn (): array => iterator_to_array(app(BudgetReportCsvService::class)->export(2026, BudgetAmountDisplay::Annual), false);

        $this->assertContains(['Year', 'Savings rate (%)'], $rows());
        $this->assertContains(['2026', '30'], $rows());

        $this->mark($tax, PayrollPart::Tax);
        $this->assertContains(
            ['Year', 'Savings rate, share of income after tax (%)', 'Savings rate, share of income before tax (%)'],
            $rows(),
        );
        $this->assertContains(['2026', '37.5', '30'], $rows());
    }

    // ------------------------------------------------------------ planning tools

    public function test_where_to_focus_leaves_marked_tax_out_and_says_so(): void
    {
        ['tax' => $tax] = $this->household();
        TrackingEntry::query()->where('category_id', $tax->id)->update(['amount' => 2500]);
        $focus = fn (): array => app(BudgetFocusService::class)->report(2026, $this->today);

        $this->assertSame([$tax->name], $focus()['over']->pluck('name')->all());
        $this->assertSame([], $focus()['paycheckTax']);

        $this->mark($tax, PayrollPart::Tax);
        $this->assertTrue($focus()['over']->isEmpty());
        $this->assertSame([$tax->name], $focus()['paycheckTax']);
        $this->get('/reports/budget/2026/focus')->assertOk()->assertSee('tax taken from your pay');
    }

    public function test_nothing_sends_a_reader_to_where_to_focus_over_marked_tax_alone(): void
    {
        ['tax' => $tax] = $this->household();
        TrackingEntry::query()->where('category_id', $tax->id)->update(['amount' => 4000]);
        $nudge = fn () => app(OverBudgetRule::class)->evaluate($this->user);
        $listed = fn (): array => app(BudgetTrackingWidget::class)->data(new DashboardWidget)['budget']['top_over_budget']->pluck('name')->all();

        $this->assertNotNull($nudge());
        $this->assertSame([$tax->name], $listed());

        $this->mark($tax, PayrollPart::Tax);
        $this->assertNull($nudge());
        $this->assertSame([], $listed());
    }

    public function test_marked_tax_leaves_the_retirement_worksheet_whatever_the_plans_rate(): void
    {
        ['tax' => $tax] = $this->household();
        $plan = RetirementPlan::factory()->for($this->user)->create(['retirement_tax_rate_pct' => 0]);
        $row = fn (): array => collect(app(RetirementSpendEstimator::class)->seed($plan, $this->today)['rows'])->firstWhere('group', 'Payroll');

        $this->assertSame(2000.0, $row()['planned']);

        $this->mark($tax, PayrollPart::Tax);
        $this->assertSame(2000.0, $row()['today']);
        $this->assertSame(0.0, $row()['planned']);
        $this->assertStringContainsString('stops when your pay does', $row()['reason']);
    }

    public function test_a_marked_line_the_name_list_also_knows_is_taken_out_once(): void
    {
        $tax = $this->line('Income Tax', 12000, group: 'Taxes');
        $this->line('Property Tax', 6000, group: 'Taxes');
        $this->mark($tax, PayrollPart::Tax);
        $plan = RetirementPlan::factory()->for($this->user)->create(['retirement_tax_rate_pct' => 15]);

        $row = collect(app(RetirementSpendEstimator::class)->seed($plan, $this->today)['rows'])->firstWhere('group', 'Taxes');

        $this->assertSame(500.0, $row['planned']);
    }

    public function test_an_emergency_fund_finds_tax_by_its_mark_and_believes_it_over_the_name(): void
    {
        ['tax' => $tax] = $this->household();
        $named = $this->line('Taxes', 6000, group: 'Payroll');
        $found = fn (): array => app(GoalTargetEstimator::class)->incomeTax([], $this->today)['names'];

        $this->assertSame(['Taxes'], $found());
        $this->mark($tax, PayrollPart::Tax);
        $this->assertEqualsCanonicalizing(['Taxes', $tax->name], $found());
        $this->mark($named, PayrollPart::Deduction);
        $this->assertSame([$tax->name], $found());
    }

    public function test_the_insurance_starter_leaves_marked_tax_out_of_living_expenses(): void
    {
        ['tax' => $tax] = $this->household();
        $row = fn () => collect(app(InsuranceNeedsStarter::class)->forKind(InsuranceLineItemKind::OngoingCost, $this->today))
            ->firstWhere('name', 'Household living expenses');

        $this->assertEqualsWithDelta(84000.0, $row()->amount, 0.05);
        $this->assertStringNotContainsString('tax on your pay', $row()->prompt);

        $this->mark($tax, PayrollPart::Tax);
        $this->assertEqualsWithDelta(60000.0, $row()->amount, 0.05);
        $this->assertStringContainsString($tax->name.', since tax on your pay stops with it', $row()->prompt);
    }

    public function test_the_retirement_spend_marker_leaves_marked_tax_out(): void
    {
        ['tax' => $tax] = $this->household();
        RetirementPlan::factory()->for($this->user)->create(['retirement_spend_monthly' => null]);
        RetirementAccount::factory()->for($this->user)->create();
        $budget = fn (): float => (float) $this->get('/retirement')->assertOk()->viewData('curve')['spend']['today_budget'];

        $this->assertSame(7000.0, $budget());
        $this->mark($tax, PayrollPart::Tax);
        $this->assertSame(5000.0, $budget());
    }

    public function test_the_accounts_tab_suggests_linking_a_retirement_deduction(): void
    {
        ['saving' => $saving] = $this->household();
        RetirementPlan::factory()->for($this->user)->create();
        $account = RetirementAccount::factory()->for($this->user)->create(['monthly_contribution' => 1000, 'category_id' => null]);
        $asks = 'Your budget takes 401(k) out of your paycheck';

        $this->get('/retirement/accounts')->assertOk()->assertDontSee($asks);
        $this->mark($saving, PayrollPart::Deduction);
        $this->get('/retirement/accounts')->assertSee($asks);

        $account->update(['category_id' => $saving->id]);
        $this->get('/retirement/accounts')->assertDontSee($asks);
    }

    // ------------------------------------------------------------------ giving

    public function test_giving_can_be_a_share_of_take_home_pay(): void
    {
        ['tax' => $tax, 'living' => $living] = $this->household();
        $this->get('/giving/2026/amount')->assertOk()->assertDontSee('id="baseTakeHome"', false);

        $this->mark($tax, PayrollPart::Tax);
        $this->get('/giving/2026/amount')->assertSee('id="baseTakeHome"', false)->assertSee('$96,000');
        $this->put('/giving/2026/plan', [
            'pool_source' => 'income_share', 'pct' => 5, 'base' => 'take_home',
            'lines' => [['category_id' => $living->id, 'source' => 'rest']],
        ])->assertSessionHasNoErrors();

        $plan = GivingPlan::forUser()->firstOrFail();
        $this->assertSame(GivingIncomeBase::TakeHome, $plan->incomeBase());
        $this->assertSame(4800.0, (float) $plan->pool_amount);
    }

    public function test_marking_a_line_does_not_move_a_plan_based_on_budgeted_income(): void
    {
        ['tax' => $tax] = $this->household();
        $plan = GivingPlan::factory()->for($this->user)->create([
            'year' => 2026, 'pool_amount' => 6000, 'pool_source' => GivingPoolSource::IncomeShare,
            'pool_derivation' => ['pct' => 5, 'base' => 'budget'],
        ]);
        $this->mark($tax, PayrollPart::Tax);

        $this->assertNull(app(GivingPoolAdvisor::class)->drift($plan));
    }
}
