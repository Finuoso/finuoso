<?php

namespace Tests\Unit;

use App\Enums\CashFlow;
use App\Models\Category;
use App\Models\TrackingEntry;
use App\Models\User;
use App\Services\BudgetVarianceService;
use App\Support\BudgetMonths;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BudgetVarianceServiceTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private BudgetVarianceService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create();
        $this->service = new BudgetVarianceService;
    }

    /**
     * @param  array<int, float>  $amounts  tracked amount keyed by month
     * @return array<string, array{level: string, hint: string}>
     */
    private function states(CashFlow $flow, float $annualBudget, array $amounts): array
    {
        $category = Category::factory()->for($this->user)->create(['cash_flow' => $flow]);

        $entries = collect($amounts)->mapWithKeys(fn (float $amount, int $month) => [
            $category->id.'_'.$month => new TrackingEntry([
                'category_id' => $category->id, 'month' => $month, 'amount' => $amount,
            ]),
        ]);

        return $this->service->cellStates(
            collect([$category]),
            $entries,
            BudgetMonths::even([$category->id => $annualBudget]),
        );
    }

    private function level(CashFlow $flow, float $annual, float $amount): ?string
    {
        $states = $this->states($flow, $annual, [1 => $amount]);

        return $states === [] ? null : reset($states)['level'];
    }

    public function test_shipped_thresholds(): void
    {
        // Pinned deliberately: the boundary tests below fix their own thresholds so
        // they document the math, which leaves the shipped policy untested otherwise.
        $this->assertSame(['warn_pct' => 15, 'alert_pct' => 25], config('finuoso.budget_variance'));
    }

    public function test_expense_colors_only_when_over_budget(): void
    {
        config(['finuoso.budget_variance' => ['warn_pct' => 5, 'alert_pct' => 25]]);

        // 6000/yr = 500/mo. Warn at 5% (525), alert at 25% (625).
        $this->assertNull($this->level(CashFlow::Expense, 6000, 500));
        $this->assertNull($this->level(CashFlow::Expense, 6000, 524));
        $this->assertSame('warn', $this->level(CashFlow::Expense, 6000, 525));
        $this->assertSame('warn', $this->level(CashFlow::Expense, 6000, 624));
        $this->assertSame('alert', $this->level(CashFlow::Expense, 6000, 625));

        // Under budget on an expense is good news, not a warning.
        $this->assertNull($this->level(CashFlow::Expense, 6000, 300));
        $this->assertNull($this->level(CashFlow::Expense, 6000, 0));
    }

    public function test_income_and_transfers_color_only_when_under_budget(): void
    {
        config(['finuoso.budget_variance' => ['warn_pct' => 5, 'alert_pct' => 25]]);

        foreach ([CashFlow::Income, CashFlow::Transfer] as $flow) {
            $this->assertSame('alert', $this->level($flow, 6000, 300));
            $this->assertSame('warn', $this->level($flow, 6000, 470));
            $this->assertNull($this->level($flow, 6000, 500));
            $this->assertNull($this->level($flow, 6000, 900), 'beating the plan is not a warning');
        }
    }

    public function test_no_state_without_a_budget_or_without_a_tracked_amount(): void
    {
        $this->assertSame([], $this->states(CashFlow::Expense, 0, [1 => 900]));

        $category = Category::factory()->for($this->user)->create(['cash_flow' => CashFlow::Expense]);
        $this->assertSame(
            [],
            $this->service->cellStates(collect([$category]), collect(), BudgetMonths::even([$category->id => 6000])),
            'an untracked month is "no data yet", not "spent nothing"',
        );
    }

    public function test_hint_reports_the_monthly_target_and_the_running_year_to_date(): void
    {
        // 500/mo. March runs 700 after two on-plan months, so YTD is 1,700 of 1,500.
        $states = $this->states(CashFlow::Expense, 6000, [1 => 500, 2 => 500, 3 => 700]);
        $hint = $states[array_key_first($states)]['hint'];

        $this->assertStringContainsString('Budget/mo: 500.00 · +40%', $hint);
        $this->assertStringContainsString("\nYTD: 1,700.00 of 1,500.00", $hint);
    }

    public function test_hint_marks_an_income_shortfall_as_negative(): void
    {
        $states = $this->states(CashFlow::Income, 6000, [1 => 300]);

        $this->assertStringContainsString('· −40%', $states[array_key_first($states)]['hint']);
    }

    public function test_thresholds_come_from_config(): void
    {
        config(['finuoso.budget_variance' => ['warn_pct' => 50, 'alert_pct' => 90]]);

        $this->assertNull($this->level(CashFlow::Expense, 6000, 700));
        $this->assertSame('warn', $this->level(CashFlow::Expense, 6000, 800));
        $this->assertSame('alert', $this->level(CashFlow::Expense, 6000, 950));
    }

    // -------------------------------------------------------------- annualLevel()

    /**
     * The budget planner's Previous Year column: a whole prior year's actual
     * against its budget, same thresholds and direction as cellStates() but with
     * no monthly proration to undo — both figures already are annual totals.
     */
    public function test_annual_level_colors_a_whole_year_the_same_way_as_a_cell(): void
    {
        config(['finuoso.budget_variance' => ['warn_pct' => 5, 'alert_pct' => 25]]);

        // 6000 budget: warn at 5% (6300), alert at 25% (7500).
        $this->assertNull($this->service->annualLevel(6000, 6000, CashFlow::Expense));
        $this->assertNull($this->service->annualLevel(6000, 6299, CashFlow::Expense));
        $this->assertSame('warn', $this->service->annualLevel(6000, 6300, CashFlow::Expense));
        $this->assertSame('alert', $this->service->annualLevel(6000, 7500, CashFlow::Expense));

        // Under budget on an expense is good news, not a warning.
        $this->assertNull($this->service->annualLevel(6000, 3000, CashFlow::Expense));
    }

    public function test_annual_level_flips_direction_for_income_and_transfers(): void
    {
        config(['finuoso.budget_variance' => ['warn_pct' => 5, 'alert_pct' => 25]]);

        foreach ([CashFlow::Income, CashFlow::Transfer] as $flow) {
            $this->assertSame('alert', $this->service->annualLevel(6000, 3000, $flow));
            $this->assertNull($this->service->annualLevel(6000, 6000, $flow));
            $this->assertNull($this->service->annualLevel(6000, 9000, $flow), 'beating the plan is not a warning');
        }
    }

    public function test_annual_level_is_null_without_a_budget_to_compare_against(): void
    {
        $this->assertNull($this->service->annualLevel(0, 900, CashFlow::Expense));
    }

    // ------------------------------------------------------------------ credits

    public function test_a_credit_month_is_not_a_budget_deviation(): void
    {
        // Looped over all three flows because the bug was that this *inverted* by
        // cash flow: Income and Transfer painted alert-red at a meaningless
        // percentage while Expense silently never tinted at all.
        foreach (CashFlow::cases() as $flow) {
            $this->assertSame(
                [],
                $this->states($flow, 6000, [1 => -50]),
                $flow->name.': a refund is a credit, not a deviation',
            );
        }
    }

    public function test_a_credit_month_still_moves_the_running_ytd(): void
    {
        config(['finuoso.budget_variance' => ['warn_pct' => 5, 'alert_pct' => 25]]);

        $states = $this->states(CashFlow::Expense, 6000, [1 => -100, 2 => 700]);

        // February is judged on its own month, but its hint quotes a year-to-date
        // that includes January's credit: 600 of 1000, not 700.
        $key = array_key_first($states);
        $this->assertStringContainsString('YTD: 600.00 of 1,000.00', $states[$key]['hint']);
    }

    public function test_annual_level_declines_to_judge_a_credit_year(): void
    {
        foreach (CashFlow::cases() as $flow) {
            $this->assertNull($this->service->annualLevel(6000, -200, $flow), $flow->name);
        }
    }
}
