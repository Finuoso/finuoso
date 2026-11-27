<?php

namespace Tests\Unit;

use App\Models\Budget;
use App\Models\Category;
use App\Models\RetirementAccount;
use App\Models\User;
use App\Services\BudgetSummaryService;
use App\Services\RetirementBudgetReconciler;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class RetirementBudgetReconcilerTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private RetirementBudgetReconciler $reconciler;

    private Carbon $today;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->signIn();
        $this->reconciler = new RetirementBudgetReconciler(new BudgetSummaryService);
        $this->today = Carbon::create(2026, 7, 1);
    }

    private function category(string $name, float $annual): Category
    {
        $category = Category::factory()->for($this->user)->transfer()->create(['name' => $name]);

        Budget::factory()->for($this->user)->create([
            'category_id' => $category->id, 'year' => 2026, 'amount' => $annual,
        ]);

        return $category;
    }

    private function account(array $attributes): RetirementAccount
    {
        return RetirementAccount::factory()->for($this->user)->create($attributes + [
            'balance' => 40000, 'expected_return_pct' => 6,
        ]);
    }

    private function reconcile(): ?array
    {
        return $this->reconciler->forUser(RetirementAccount::forUser()->get(), 2026, $this->today);
    }

    /**
     * Nothing linked is nothing to reconcile — a row of zeroes would read as
     * "your budget is empty" rather than "you have not linked anything", the
     * same distinction the debt twin draws.
     */
    public function test_nothing_linked_answers_null(): void
    {
        $this->category('To Retirement', 6000);
        $this->account(['monthly_contribution' => 400]);

        $this->assertNull($this->reconcile());
    }

    public function test_the_budget_is_spread_flat_over_the_year(): void
    {
        $line = $this->category('To Retirement', 6000);
        $this->account(['monthly_contribution' => 400, 'category_id' => $line->id]);

        $reconciliation = $this->reconcile();

        $this->assertSame(500.0, $reconciliation['budgeted']);
        $this->assertSame(400.0, $reconciliation['contributions']);
        $this->assertSame(100.0, $reconciliation['surplus']);
        $this->assertSame(0.0, $reconciliation['shortfall']);
    }

    /**
     * The rule the debt twin's docblock states, transplanted: one "To
     * Retirement" line routinely funds two accounts, and counting it once per
     * account would double a budget that pays for both.
     */
    public function test_one_line_funding_two_accounts_counts_its_budget_once(): void
    {
        $line = $this->category('To Retirement', 6000);
        $this->account(['name' => 'IRA', 'monthly_contribution' => 200, 'category_id' => $line->id]);
        $this->account(['name' => 'Roth', 'monthly_contribution' => 150, 'category_id' => $line->id]);

        $reconciliation = $this->reconcile();

        $this->assertSame(500.0, $reconciliation['budgeted']);
        $this->assertSame(350.0, $reconciliation['contributions']);
        $this->assertCount(1, $reconciliation['categories']);
        $this->assertSame(['IRA', 'Roth'], $reconciliation['categories'][0]['accounts']);
        $this->assertSame(150.0, $reconciliation['categories'][0]['headroom']);
    }

    /**
     * The other side of the surplus's max(0, ...), reported rather than clamped
     * away: a line that does not cover what is going out of it is a different
     * state from one with no room left, and the axis says a different sentence
     * for each.
     */
    public function test_a_line_short_of_its_contributions_reports_a_shortfall(): void
    {
        $line = $this->category('To Retirement', 2400);
        $this->account(['monthly_contribution' => 600, 'category_id' => $line->id]);

        $reconciliation = $this->reconcile();

        $this->assertSame(200.0, $reconciliation['budgeted']);
        $this->assertSame(0.0, $reconciliation['surplus']);
        $this->assertSame(400.0, $reconciliation['shortfall']);
    }

    /**
     * An unlinked account is not this service's subject at all — it is the
     * pre-tax payroll case, invisible to the budget by construction — so it
     * contributes to neither total even when a sibling is linked.
     */
    public function test_an_unlinked_account_is_left_out_of_every_figure(): void
    {
        $line = $this->category('To Retirement', 6000);
        $this->account(['name' => 'Roth', 'monthly_contribution' => 300, 'category_id' => $line->id]);
        $this->account(['name' => '401(k)', 'monthly_contribution' => 900]);

        $reconciliation = $this->reconcile();

        $this->assertSame(300.0, $reconciliation['contributions']);
        $this->assertSame(200.0, $reconciliation['surplus']);
    }

    /**
     * A linked category carrying no budget row still answers — with zero — so
     * the capacity can tell "linked but unbudgeted" from "nothing linked".
     */
    public function test_a_linked_category_with_no_budget_still_answers(): void
    {
        $bare = Category::factory()->for($this->user)->transfer()->create(['name' => 'To Retirement']);
        $this->account(['monthly_contribution' => 300, 'category_id' => $bare->id]);

        $reconciliation = $this->reconcile();

        $this->assertNotNull($reconciliation);
        $this->assertSame(0.0, $reconciliation['budgeted']);
        $this->assertSame('To Retirement', $reconciliation['categories'][0]['name']);
    }
}
