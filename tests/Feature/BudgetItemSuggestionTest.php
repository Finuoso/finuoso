<?php

namespace Tests\Feature;

use App\Enums\CashFlow;
use App\Models\Account;
use App\Models\Budget;
use App\Models\Category;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * The itemize popup's "Suggest from ledger": the seeds endpoint, and the batch
 * write that lets accepting them keep the line's total. The reading itself is
 * RecurringChargeObserverTest's.
 */
class BudgetItemSuggestionTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Category $line;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::create(2026, 11, 16));
        $this->user = $this->signIn();
        $this->line = Category::factory()->for($this->user)->create([
            'name' => 'Memberships', 'cash_flow' => CashFlow::Expense,
        ]);
    }

    private function budget(float $amount, int $year = 2026): Budget
    {
        return Budget::factory()->for($this->user)->create([
            'category_id' => $this->line->id, 'year' => $year, 'amount' => $amount,
        ]);
    }

    /** @param  list<string>  $dates */
    private function charges(array $dates, float $amount, string $payee): void
    {
        $account = Account::query()->first() ?? Account::factory()->for($this->user)->create();

        foreach ($dates as $date) {
            Transaction::factory()->for($this->user)->for($account)->create([
                'date' => $date, 'amount' => $amount, 'payee' => $payee, 'category_id' => $this->line->id,
            ]);
        }
    }

    private function suggestionsUrl(int $year = 2026): string
    {
        return "/budget/{$year}/categories/{$this->line->id}/items/suggestions";
    }

    private function batchUrl(int $year = 2026): string
    {
        return "/budget/{$year}/categories/{$this->line->id}/items/batch";
    }

    public function test_it_offers_each_repeating_charge_and_the_remainder_of_the_line(): void
    {
        $this->budget(1500);
        // Still running: $15 a month.
        $this->charges(['2026-08-10', '2026-09-10', '2026-10-10', '2026-11-10'], -15, 'Netflix');
        // Stopped in August: $50 a month.
        $this->charges(['2026-05-03', '2026-06-03', '2026-07-03', '2026-08-03'], -50, 'Planet Fitness');

        $response = $this->getJson($this->suggestionsUrl())->assertOk();

        $response->assertJsonPath('available', true)->assertJsonPath('reason', null);
        $charges = collect($response->json('charges'))->keyBy('name');

        $this->assertSame('600.00', $charges['Planet Fitness']['amount']);
        $this->assertTrue($charges['Planet Fitness']['lapsed']);
        $this->assertStringContainsString('none since', $charges['Planet Fitness']['sentence']);
        $this->assertSame('180.00', $charges['Netflix']['amount']);
        $this->assertFalse($charges['Netflix']['lapsed']);
        $this->assertStringStartsWith('From the ledger: ', $charges['Netflix']['note']);

        // Measured against what arrives ticked — the charge still running —
        // so the stopped one is the reader's to add or leave out.
        $response->assertJsonPath('remainder', '1320.00');
    }

    public function test_a_charge_the_line_already_lists_is_marked_and_not_counted_twice(): void
    {
        $budget = $this->budget(0);
        $budget->items()->create(['name' => 'netflix', 'amount' => 180, 'sort_order' => 1]);
        $budget->syncAmountFromItems();
        $this->charges(['2026-08-10', '2026-09-10', '2026-10-10'], -15, 'Netflix');

        $this->getJson($this->suggestionsUrl())->assertOk()
            ->assertJsonPath('charges.0.already_itemized', true)
            ->assertJsonPath('remainder', '0.00');
    }

    public function test_a_line_with_nothing_repeating_says_so_with_a_reason(): void
    {
        $this->budget(1500);
        $this->charges(['2026-10-10'], -900, 'Appliance Depot');

        $this->getJson($this->suggestionsUrl())->assertOk()
            ->assertJsonPath('available', false)
            ->assertJsonPath('charges', [])
            ->assertJsonPath('reason', "No repeating charges found in this line's ledger since Aug 2025.");
    }

    public function test_suggestions_do_not_exist_with_accounts_off_or_for_another_users_line(): void
    {
        $stranger = Category::factory()->for(User::factory()->create())->create();
        $this->getJson("/budget/2026/categories/{$stranger->id}/items/suggestions")->assertNotFound();

        $this->user->settings->fill(['accounts_enabled' => false])->save();
        $this->getJson($this->suggestionsUrl())->assertNotFound();
    }

    public function test_the_popup_offers_suggestions_only_while_accounts_is_on(): void
    {
        $this->budget(1500);

        $this->get('/budget/2026')->assertOk()->assertSee('id="suggestItemsBtn"', false);

        $this->user->settings->fill(['accounts_enabled' => false])->save();
        $this->get('/budget/2026')->assertOk()->assertDontSee('id="suggestItemsBtn"', false);
    }

    public function test_a_batch_of_items_keeps_the_lines_total_through_its_remainder(): void
    {
        $budget = $this->budget(1500);

        $response = $this->postJson($this->batchUrl(), ['items' => [
            ['name' => 'Netflix', 'amount' => '180.00', 'note' => 'From the ledger: $15.00 monthly'],
            ['name' => 'Everything else', 'amount' => '1320.00', 'note' => null],
        ]])->assertCreated();

        $response->assertJsonPath('itemized', true);
        $this->assertSame(1500.0, (float) $budget->refresh()->amount);
        $this->assertSame(['Netflix', 'Everything else'], $budget->items()->pluck('name')->all());
        $this->assertSame('From the ledger: $15.00 monthly', $budget->items()->first()->note);
    }

    public function test_a_batch_adds_after_the_items_already_there(): void
    {
        $budget = $this->budget(0);
        $budget->items()->create(['name' => 'Costco', 'amount' => 120, 'sort_order' => 4]);
        $budget->syncAmountFromItems();

        $this->postJson($this->batchUrl(), ['items' => [['name' => 'Netflix', 'amount' => 180]]])->assertCreated();

        $this->assertSame(300.0, (float) $budget->refresh()->amount);
        $this->assertSame([4, 5], $budget->items()->pluck('sort_order')->all());
    }

    public function test_a_batch_creates_the_budget_row_for_a_line_that_has_none(): void
    {
        $this->postJson($this->batchUrl(2027), ['items' => [['name' => 'Netflix', 'amount' => 180]]])->assertCreated();

        $this->assertSame(180.0, (float) Budget::query()->where('year', 2027)->sole()->amount);
    }

    public function test_a_bad_batch_writes_nothing(): void
    {
        $budget = $this->budget(1500);

        $this->postJson($this->batchUrl(), ['items' => []])->assertJsonValidationErrors('items');
        $this->postJson($this->batchUrl(), ['items' => array_fill(0, 26, ['name' => 'x', 'amount' => 1])])
            ->assertJsonValidationErrors('items');
        $this->postJson($this->batchUrl(), ['items' => [
            ['name' => 'Netflix', 'amount' => 180],
            ['name' => '', 'amount' => -5],
        ]])->assertJsonValidationErrors(['items.1.name', 'items.1.amount']);

        $this->assertSame(0, $budget->items()->count());
        $this->assertSame(1500.0, (float) $budget->refresh()->amount);
    }

    public function test_a_batch_cannot_write_to_another_users_line(): void
    {
        $stranger = Category::factory()->for(User::factory()->create())->create();

        $this->postJson("/budget/2026/categories/{$stranger->id}/items/batch", [
            'items' => [['name' => 'Netflix', 'amount' => 180]],
        ])->assertNotFound();
    }
}
