<?php

namespace Tests\Feature;

use App\BudgetPlanning\NextYearPlan;
use App\BudgetPlanning\PlanChoice;
use App\Enums\BillDirection;
use App\Enums\BillFrequency;
use App\Models\Account;
use App\Models\Bill;
use App\Models\Budget;
use App\Models\BudgetItem;
use App\Models\Category;
use App\Models\Transaction;
use App\Models\User;
use App\Services\BudgetPlannerReportService;
use App\Services\YearNavigationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The bill-item rule in docs/bills-rules.md. */
class BillBudgetItemTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Category $line;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-11-16 12:00:00');
        $this->user = $this->signIn();
        $this->line = Category::factory()->for($this->user)->create(['name' => 'Subscriptions']);
    }

    private function bill(array $overrides = []): Bill
    {
        return Bill::factory()->for($this->user)->create($overrides + [
            'name' => 'Netflix', 'amount' => 15.99, 'amount_varies' => false, 'frequency' => BillFrequency::Monthly,
            'anchor_on' => '2026-11-20', 'category_id' => $this->line->id,
        ]);
    }

    private function budget(float $amount, int $year = 2026, ?Category $line = null): Budget
    {
        return Budget::factory()->for($this->user)->create(['category_id' => ($line ?? $this->line)->id, 'year' => $year, 'amount' => $amount]);
    }

    private function url(string $end = '/suggestions', int $year = 2026, ?Category $line = null): string
    {
        return "/budget/{$year}/categories/".($line ?? $this->line)->id."/items{$end}";
    }

    public function test_a_lines_bills_are_offered_and_the_remainder_keeps_its_total(): void
    {
        $bill = $this->bill();
        $this->bill(['name' => 'Elsewhere', 'category_id' => Category::factory()->for($this->user)->create()->id]);
        $this->bill(['name' => 'Over', 'ends_on' => '2026-11-01', 'anchor_on' => '2026-10-20']);
        $budget = $this->budget(500);

        $offer = $this->getJson($this->url())->assertOk()
            ->assertJsonCount(1, 'charges')
            ->assertJsonPath('charges.0.bill_id', $bill->id)
            ->assertJsonPath('charges.0.amount', '191.88')
            ->assertJsonPath('charges.0.sentence', 'From your bills: $15.99 monthly.')
            ->assertJsonPath('remainder', '308.12');

        $this->postJson($this->url('/batch'), ['items' => [
            ['name' => 'Netflix', 'amount' => $offer->json('charges.0.amount'), 'bill_id' => $bill->id],
            ['name' => 'Everything else', 'amount' => $offer->json('remainder')],
        ]])->assertCreated();

        $this->assertSame('500.00', $budget->fresh()->amount);
        $this->assertSame([$bill->id, null], $budget->items()->pluck('bill_id')->all());
        $this->getJson($this->url())->assertJsonPath('available', false);
    }

    public function test_a_paycheck_offers_each_of_its_lines_where_it_is_budgeted(): void
    {
        $salary = Category::factory()->income()->for($this->user)->create();
        $tax = Category::factory()->for($this->user)->create();
        $paycheck = $this->bill(['name' => 'Acme', 'amount' => 3500, 'direction' => BillDirection::In, 'frequency' => BillFrequency::Biweekly, 'category_id' => null]);
        $paycheck->lines()->create(['category_id' => $salary->id, 'amount' => 4500]);
        $paycheck->lines()->create(['category_id' => $tax->id, 'amount' => -1000]);

        $this->getJson($this->url(line: $salary))->assertJsonPath('charges.0.amount', '117000.00');
        $this->getJson($this->url(line: $tax))->assertJsonPath('charges.0.amount', '26000.00');
    }

    public function test_a_changed_price_is_offered_and_moves_no_budget(): void
    {
        $bill = $this->bill();
        $budget = $this->budget(191.88);
        $item = $budget->items()->create(['name' => 'Netflix', 'amount' => 191.88, 'bill_id' => $bill->id, 'sort_order' => 1]);

        $this->getJson($this->url(''))->assertJsonPath('items.0.bill.new_amount', null);
        $this->get('/bills')->assertDontSee('still budgets');

        $bill->update(['amount' => 17.99]);
        $this->assertSame('191.88', $budget->fresh()->amount);
        $this->getJson($this->url(''))->assertJsonPath('items.0.bill', ['name' => 'Netflix', 'new_amount' => '215.88']);
        $this->get('/bills')->assertSeeInOrder(['Netflix', 'Subscriptions still budgets', '$191.88', 'a year']);

        $this->putJson("/budget-items/{$item->id}", ['name' => 'Netflix', 'amount' => '215.88'])
            ->assertJsonPath('amount_raw', '215.88')->assertJsonPath('items.0.bill.new_amount', null);
        $this->assertSame($bill->id, $item->fresh()->bill_id);

        $bill->update(['amount' => 20]);
        $bill->pause();
        $this->getJson($this->url(''))->assertJsonPath('items.0.bill.new_amount', null);
    }

    public function test_an_item_of_the_same_name_is_linked_and_not_doubled(): void
    {
        $bill = $this->bill();
        $budget = $this->budget(180);
        $budget->items()->create(['name' => 'netflix', 'amount' => 180, 'sort_order' => 1]);

        $this->getJson($this->url())->assertJsonPath('charges.0.already_itemized', true)
            ->assertJsonPath('charges.0.replaces', '180.00')->assertJsonPath('remainder', '0.00');
        $this->postJson($this->url('/batch'), ['items' => [['name' => 'Netflix', 'amount' => '191.88', 'bill_id' => $bill->id]]])->assertCreated();

        $this->assertSame([$bill->id, '191.88'], [$budget->items()->sole()->bill_id, $budget->items()->sole()->amount]);
        $this->assertSame('191.88', $budget->fresh()->amount);
    }

    public function test_a_ledger_charge_a_bill_stands_for_is_offered_once(): void
    {
        $account = Account::factory()->for($this->user)->create();
        foreach (['2026-08-20', '2026-09-20', '2026-10-20', '2025-08-20', '2025-09-20', '2025-10-20'] as $date) {
            Transaction::factory()->for($this->user)->for($account)->create(['date' => $date, 'amount' => -15.99, 'payee' => 'NETFLIX.COM', 'category_id' => $this->line->id]);
        }
        $this->bill();

        $this->getJson($this->url())->assertJsonCount(1, 'charges');
        // A year already over is read from its ledger alone.
        $this->getJson($this->url(year: 2025))->assertJsonCount(1, 'charges')->assertJsonMissingPath('charges.0.bill_id');
    }

    public function test_copying_a_year_carries_the_link_either_way(): void
    {
        $bill = $this->bill();
        $this->budget(191.88)->items()->create(['name' => 'Netflix', 'amount' => 191.88, 'bill_id' => $bill->id, 'sort_order' => 1]);

        app(YearNavigationService::class)->copyBudgetFromYear(2026, 2027);
        $copied = BudgetItem::query()->whereHas('budget', fn ($q) => $q->where('year', 2027));
        $this->assertSame($bill->id, $copied->sole()->bill_id);

        Budget::query()->where('year', 2027)->delete();
        (new NextYearPlan(app(BudgetPlannerReportService::class), 2027))->write([$this->line->id => ['choice' => PlanChoice::Items, 'amount' => null]]);
        $this->assertSame($bill->id, $copied->sole()->bill_id);

        // An item outlives its bill.
        $bill->delete();
        $this->assertNull($copied->sole()->bill_id);
    }

    public function test_another_users_bill_is_refused(): void
    {
        $this->budget(100);
        $this->postJson($this->url('/batch'), ['items' => [['name' => 'X', 'amount' => '1', 'bill_id' => Bill::factory()->create()->id]]])
            ->assertJsonValidationErrors('items.0.bill_id');
    }

    public function test_bills_are_offered_with_accounts_off(): void
    {
        $this->user->settings->fill(['accounts_enabled' => false])->save();
        $this->get('/budget/2026')->assertDontSee('id="suggestItemsBtn"', false);

        $this->bill();
        $this->get('/budget/2026')->assertSee('Suggest items');
        $this->getJson($this->url())->assertJsonPath('charges.0.name', 'Netflix');
    }
}
