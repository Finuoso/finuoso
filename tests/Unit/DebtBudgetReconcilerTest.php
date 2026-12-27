<?php

namespace Tests\Unit;

use App\Models\Budget;
use App\Models\Category;
use App\Models\DebtAccount;
use App\Models\TrackingEntry;
use App\Models\User;
use App\Services\BudgetSummaryService;
use App\Services\DebtBudgetReconciler;
use App\Services\DebtPayoffCalculator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class DebtBudgetReconcilerTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private DebtBudgetReconciler $reconciler;

    private Carbon $today;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->signIn();
        $this->reconciler = new DebtBudgetReconciler(new BudgetSummaryService, new DebtPayoffCalculator);
        $this->today = Carbon::create(2026, 7, 1);
    }

    private function category(string $name, float $annual): Category
    {
        $category = Category::factory()->for($this->user)->create(['name' => $name]);
        Budget::factory()->for($this->user)->create([
            'category_id' => $category->id, 'year' => 2026, 'amount' => $annual,
        ]);

        return $category;
    }

    private function debt(array $attributes): DebtAccount
    {
        return DebtAccount::factory()->for($this->user)->create($attributes + [
            'balance' => 2000, 'apr_pct' => 20, 'minimum_payment' => 70,
        ]);
    }

    public function test_it_is_null_when_no_debt_names_a_category(): void
    {
        $this->debt(['name' => 'Visa']);

        // Nothing to reconcile is a different statement from "your budget is
        // zero", so the caller gets nothing to render rather than a row of 0s.
        $this->assertNull($this->reconciler->forUser(
            DebtAccount::forUser()->get(), 2026, $this->today,
        ));
    }

    public function test_the_surplus_is_the_budget_beyond_the_minimums(): void
    {
        $cards = $this->category('Credit Cards', 7200); // $600/mo
        $this->debt(['name' => 'Visa', 'category_id' => $cards->id, 'minimum_payment' => 150]);
        $this->debt(['name' => 'Amex', 'category_id' => $cards->id, 'minimum_payment' => 60]);

        $result = $this->reconciler->forUser(DebtAccount::forUser()->get(), 2026, $this->today);

        $this->assertSame(600.0, $result['budgeted']);
        $this->assertSame(210.0, $result['minimums']);
        $this->assertSame(390.0, $result['surplus']);
    }

    public function test_one_category_paying_several_debts_is_counted_once(): void
    {
        // The whole reason the sum is over distinct categories: a single
        // "Credit Cards" line routinely covers three cards, and counting it
        // per debt would treble the budget.
        $cards = $this->category('Credit Cards', 1200); // $100/mo
        $this->debt(['name' => 'Visa', 'category_id' => $cards->id, 'minimum_payment' => 20]);
        $this->debt(['name' => 'Amex', 'category_id' => $cards->id, 'minimum_payment' => 20]);
        $this->debt(['name' => 'Store', 'category_id' => $cards->id, 'minimum_payment' => 20]);

        $result = $this->reconciler->forUser(DebtAccount::forUser()->get(), 2026, $this->today);

        $this->assertSame(100.0, $result['budgeted']);
        $this->assertCount(1, $result['categories']);
        $this->assertSame(['Visa', 'Amex', 'Store'], $result['categories'][0]['debts']);
        // The per-line figures the card renders beside those names. Totals
        // alone cannot say which line is short when several debts share one.
        $this->assertSame(60.0, $result['categories'][0]['minimums']);
        $this->assertSame(40.0, $result['categories'][0]['headroom']);
    }

    public function test_two_categories_are_summed(): void
    {
        $cards = $this->category('Credit Cards', 1200);
        $loans = $this->category('Student Loans', 3600);
        $this->debt(['name' => 'Visa', 'category_id' => $cards->id, 'minimum_payment' => 50]);
        $this->debt(['name' => 'Loan', 'category_id' => $loans->id, 'minimum_payment' => 250]);

        $result = $this->reconciler->forUser(DebtAccount::forUser()->get(), 2026, $this->today);

        $this->assertSame(400.0, $result['budgeted']);
        $this->assertSame(300.0, $result['minimums']);
        $this->assertSame(100.0, $result['surplus']);
    }

    public function test_the_surplus_never_goes_negative(): void
    {
        $cards = $this->category('Credit Cards', 600); // $50/mo against a $150 minimum
        $this->debt(['name' => 'Visa', 'category_id' => $cards->id, 'minimum_payment' => 150]);

        $result = $this->reconciler->forUser(DebtAccount::forUser()->get(), 2026, $this->today);

        $this->assertSame(0.0, $result['surplus']);
        // ...and the half max(0, ...) throws away is reported instead of lost.
        // "No room left" and "does not cover the minimums" are different states
        // and the surplus alone renders them identically.
        $this->assertSame(100.0, $result['shortfall']);
        $this->assertSame(-100.0, $result['categories'][0]['headroom']);
    }

    public function test_a_linked_category_with_no_budget_row_reads_as_zero(): void
    {
        // Not null and not absent: the category exists, it simply carries no
        // 2026 budget. PaymentCapacityService is what turns a zero total into a
        // missing tier rather than a $0 one — see its blind() handling.
        $cards = Category::factory()->for($this->user)->create(['name' => 'Credit Cards']);
        $this->debt(['name' => 'Visa', 'category_id' => $cards->id, 'minimum_payment' => 150]);

        $result = $this->reconciler->forUser(DebtAccount::forUser()->get(), 2026, $this->today);

        $this->assertSame(0.0, $result['budgeted']);
        $this->assertSame(150.0, $result['shortfall']);
        $this->assertSame('Credit Cards', $result['categories'][0]['name']);
    }

    public function test_an_unlinked_debt_contributes_nothing(): void
    {
        $cards = $this->category('Credit Cards', 1200);
        $this->debt(['name' => 'Visa', 'category_id' => $cards->id, 'minimum_payment' => 50]);
        $this->debt(['name' => 'Unlinked', 'minimum_payment' => 400]);

        $result = $this->reconciler->forUser(DebtAccount::forUser()->get(), 2026, $this->today);

        $this->assertSame(50.0, $result['minimums'], 'only linked debts count toward the reconciliation');
    }

    public function test_it_reports_what_is_actually_being_paid(): void
    {
        $cards = $this->category('Credit Cards', 7200);
        $this->debt(['name' => 'Visa', 'category_id' => $cards->id, 'minimum_payment' => 150]);

        // Six months tracked at $500. July is under way and holds nothing, so
        // it is not a month of paying $0.
        foreach (range(1, 6) as $month) {
            TrackingEntry::factory()->for($this->user)->create([
                'category_id' => $cards->id, 'year' => 2026, 'month' => $month, 'amount' => 500,
            ]);
        }

        $result = $this->reconciler->forUser(DebtAccount::forUser()->get(), 2026, $this->today);

        $this->assertSame(500.0, $result['actual']);
    }

    public function test_untracked_months_are_not_months_of_paying_nothing(): void
    {
        $cards = $this->category('Credit Cards', 7200);
        $this->debt(['name' => 'Visa', 'category_id' => $cards->id, 'minimum_payment' => 150]);
        foreach ([1, 2, 3] as $month) {
            TrackingEntry::factory()->for($this->user)->create([
                'category_id' => $cards->id, 'year' => 2026, 'month' => $month, 'amount' => 406,
            ]);
        }

        $result = $this->reconciler->forUser(DebtAccount::forUser()->get(), 2026, $this->today);

        $this->assertSame(406.0, $result['actual']);
    }

    public function test_a_line_never_tracked_says_nothing_rather_than_zero(): void
    {
        $cards = $this->category('Credit Cards', 7200);
        $food = $this->category('Groceries', 6000);
        $this->debt(['name' => 'Visa', 'category_id' => $cards->id, 'minimum_payment' => 150]);
        TrackingEntry::factory()->for($this->user)->create([
            'category_id' => $food->id, 'year' => 2026, 'month' => 1, 'amount' => 400,
        ]);

        $result = $this->reconciler->forUser(DebtAccount::forUser()->get(), 2026, $this->today);

        $this->assertNull($result['actual']);
    }

    public function test_a_future_year_has_no_actuals_to_average(): void
    {
        $cards = $this->category('Credit Cards', 1200);
        $this->debt(['name' => 'Visa', 'category_id' => $cards->id, 'minimum_payment' => 50]);

        // No month of a year that has not started can be tracked, and dividing
        // by zero would be worse than saying nothing.
        $result = $this->reconciler->forUser(DebtAccount::forUser()->get(), 2027, $this->today);

        $this->assertNull($result['actual']);
    }

    public function test_interest_is_scoped_to_the_linked_debts_only(): void
    {
        $cards = $this->category('Credit Cards', 100); // budget well under interest
        $this->debt([
            'name' => 'Visa', 'category_id' => $cards->id, 'balance' => 10000,
            'apr_pct' => 24, 'minimum_payment' => 150,
        ]);
        // Unlinked, and at a rate that would swamp the figure if it leaked in
        $this->debt(['name' => 'Unlinked', 'balance' => 50000, 'apr_pct' => 30, 'minimum_payment' => 400]);

        $result = $this->reconciler->forUser(DebtAccount::forUser()->get(), 2026, $this->today);

        // 10000 * 24% / 12 = 200
        $this->assertSame(200.0, $result['interest']);
        $this->assertTrue($result['interest'] > $result['budgeted'], 'the $100 budget does not cover $200 of interest');
    }
}
