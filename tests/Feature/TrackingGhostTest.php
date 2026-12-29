<?php

namespace Tests\Feature;

use App\Enums\CashFlow;
use App\Models\Account;
use App\Models\Budget;
use App\Models\Category;
use App\Models\TrackingEntry;
use App\Models\Transaction;
use App\Models\TransactionSplit;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TrackingGhostTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Account $account;

    private Category $category;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->signIn();
        $this->account = Account::factory()->for($this->user)->create();
        $this->category = Category::factory()->for($this->user)->create(['cash_flow' => CashFlow::Expense]);
    }

    public function test_empty_cell_gets_ghost_placeholder_and_accept_button(): void
    {
        Transaction::factory()->for($this->user)->for($this->account)->create([
            'category_id' => $this->category->id, 'date' => '2026-03-10', 'amount' => -123.45,
        ]);

        $response = $this->get('/tracking/2026')->assertOk();

        $response->assertViewHas('actuals', [$this->category->id.'_3' => '123.45']);
        $response->assertSee('data-actual="123.45"', false);
        $response->assertSee('placeholder="123.45"', false);
        $response->assertSee('class="ghost-accept"', false);
        $response->assertSee('currency-input has-ghost', false);
        // A suggestion is not an entry, so the reports still leave March out.
        $response->assertSee('data-uncounted="1 2 3 4 ', false);
    }

    /**
     * The worksheet's ghost and the needs grid's projected years draw the same
     * shape — a figure as a placeholder over an empty box — and mean opposite
     * things: this one is *not* counted until the ✓ accepts it, that one is the
     * value in force. They shared one class and one stylesheet rule until they
     * were split apart. Both halves are pinned so a later tidy-up cannot
     * re-merge them; the other half is in LifeInsurancePageTest.
     */
    public function test_the_worksheet_ghost_does_not_borrow_the_needs_grid_class(): void
    {
        Transaction::factory()->for($this->user)->for($this->account)->create([
            'category_id' => $this->category->id, 'date' => '2026-03-10', 'amount' => -123.45,
        ]);

        $this->get('/tracking/2026')
            ->assertOk()
            ->assertSee('has-ghost', false)
            ->assertDontSee('currency-input projected', false);
    }

    public function test_committed_cell_matching_transactions_has_no_variance(): void
    {
        Transaction::factory()->for($this->user)->for($this->account)->create([
            'category_id' => $this->category->id, 'date' => '2026-03-10', 'amount' => -100,
        ]);
        TrackingEntry::factory()->for($this->user)->for($this->category)->create([
            'year' => 2026, 'month' => 3, 'amount' => 100,
        ]);

        $this->get('/tracking/2026')
            ->assertOk()
            ->assertDontSee('currency-input variance', false)
            ->assertDontSee('placeholder="100.00"', false);
    }

    /**
     * The disagreement is the variance outline plus the ledger button; the
     * "Tracked: X · Transactions: Y" title it used to carry is the popover's
     * header now (resources/js/ledger-cell-popover.js).
     */
    public function test_committed_cell_differing_from_transactions_gets_variance_hint(): void
    {
        Transaction::factory()->for($this->user)->for($this->account)->create([
            'category_id' => $this->category->id, 'date' => '2026-03-10', 'amount' => -80,
        ]);
        TrackingEntry::factory()->for($this->user)->for($this->category)->create([
            'year' => 2026, 'month' => 3, 'amount' => 100,
        ]);

        $this->get('/tracking/2026')
            ->assertOk()
            ->assertSee('currency-input variance', false)
            ->assertSee('data-url="'.route('tracking.cell.transactions', [2026, $this->category->id, 3]).'"', false)
            ->assertDontSee('Tracked: 100.00', false)
            ->assertDontSee('placeholder="80.00"', false); // stored value stays authoritative
    }

    /**
     * A budgeted cell with a ledger button carries its budget hint for the
     * popover's header and no title; one without a button keeps the title.
     */
    public function test_the_budget_hint_moves_into_the_ledger_popover_where_there_is_one(): void
    {
        Budget::factory()->for($this->user)->create([
            'category_id' => $this->category->id, 'year' => 2026, 'amount' => 1200,
        ]);
        Transaction::factory()->for($this->user)->for($this->account)->create([
            'category_id' => $this->category->id, 'date' => '2026-03-10', 'amount' => -80,
        ]);
        foreach ([2 => 150, 3 => 150] as $month => $amount) {
            TrackingEntry::factory()->for($this->user)->for($this->category)->create([
                'year' => 2026, 'month' => $month, 'amount' => $amount,
            ]);
        }

        $html = $this->get('/tracking/2026')->assertOk()->getContent();

        // March has the ledger button: the hint rides on data-budget-hint only.
        $this->assertMatchesRegularExpression('/data-month="3"\s+data-actual="80.00"\s+data-budget-hint="Budget\/mo: 100.00[^"]*"\s+value=/', $html);
        // February has none, so it keeps the hover title.
        $this->assertMatchesRegularExpression('/data-month="2"\s+data-budget-hint="([^"]*)"\s+title="\1"/', $html);
    }

    public function test_page_is_unchanged_when_no_transactions_exist(): void
    {
        $this->get('/tracking/2026')
            ->assertOk()
            ->assertViewHas('actuals', [])
            ->assertDontSee('data-actual', false)
            ->assertDontSee('class="ghost-accept"', false)
            ->assertDontSee('data-ledger-popover', false);
    }

    public function test_with_accounts_off_there_is_no_ledger_button_and_no_list(): void
    {
        Transaction::factory()->for($this->user)->for($this->account)->create([
            'category_id' => $this->category->id, 'date' => '2026-03-10', 'amount' => -80,
        ]);
        $this->user->settings()->updateOrCreate([], ['accounts_enabled' => false]);

        $this->get('/tracking/2026')->assertOk()->assertDontSee('data-ledger-popover', false);
        $this->getJson(route('tracking.cell.transactions', [2026, $this->category->id, 3]))->assertNotFound();
    }

    /**
     * The popover's list is built from the queries the ghost sums, so the two
     * agree on every row: an unsplit outflow, a refund, a split slice, and
     * nothing from another category, another month or another user.
     */
    public function test_the_cell_list_sums_to_the_cells_ghost(): void
    {
        $other = Category::factory()->for($this->user)->create(['cash_flow' => CashFlow::Expense]);
        $tx = fn (array $a) => Transaction::factory()->for($this->user)->for($this->account)->create($a);

        $tx(['category_id' => $this->category->id, 'date' => '2026-03-02', 'amount' => -50, 'payee' => 'Grocer']);
        $tx(['category_id' => $this->category->id, 'date' => '2026-03-09', 'amount' => 10, 'payee' => 'Refund']);
        $split = $tx(['category_id' => null, 'date' => '2026-03-20', 'amount' => -100, 'payee' => 'Big Box']);
        TransactionSplit::factory()->create(['transaction_id' => $split->id, 'category_id' => $this->category->id, 'amount' => 30]);
        TransactionSplit::factory()->create(['transaction_id' => $split->id, 'category_id' => $other->id, 'amount' => 70]);
        $tx(['category_id' => $this->category->id, 'date' => '2026-04-01', 'amount' => -999]);
        $tx(['category_id' => $other->id, 'date' => '2026-03-05', 'amount' => -999]);

        $ghost = $this->get('/tracking/2026')->viewData('actuals')[$this->category->id.'_3'];

        $json = $this->getJson(route('tracking.cell.transactions', [2026, $this->category->id, 3]))
            ->assertOk()
            ->assertJsonPath('total', $ghost)
            ->assertJsonPath('more', 0)
            ->json();

        $this->assertSame('70.00', $ghost);
        // Newest first, signed the worksheet's way.
        $this->assertSame(['Big Box', 'Refund', 'Grocer'], array_column($json['rows'], 'payee'));
        $this->assertSame(['30.00', '-10.00', '50.00'], array_column($json['rows'], 'amount'));
        $this->assertSame([true, false, false], array_column($json['rows'], 'split'));
        $this->assertStringContainsString('highlight='.$split->id, $json['rows'][0]['url']);
        $this->assertStringEndsWith('#txn-'.$split->id, $json['rows'][0]['url']);
    }

    public function test_a_long_month_lists_the_newest_and_counts_the_rest(): void
    {
        foreach (range(1, 27) as $day) {
            Transaction::factory()->for($this->user)->for($this->account)->create([
                'category_id' => $this->category->id, 'date' => sprintf('2026-03-%02d', $day), 'amount' => -1,
            ]);
        }

        $this->getJson(route('tracking.cell.transactions', [2026, $this->category->id, 3]))
            ->assertOk()
            ->assertJsonPath('total', '27.00')
            ->assertJsonCount(25, 'rows')
            ->assertJsonPath('rows.0.date', '2026-03-27')
            ->assertJsonPath('more', 2);
    }

    public function test_income_keeps_its_inflows_positive(): void
    {
        $salary = Category::factory()->for($this->user)->create(['cash_flow' => CashFlow::Income]);
        Transaction::factory()->for($this->user)->for($this->account)->create([
            'category_id' => $salary->id, 'date' => '2026-03-15', 'amount' => 4000,
        ]);

        $this->getJson(route('tracking.cell.transactions', [2026, $salary->id, 3]))
            ->assertOk()
            ->assertJsonPath('total', '4000.00')
            ->assertJsonPath('rows.0.amount', '4000.00');
    }

    public function test_another_users_category_and_a_bad_month_are_not_found(): void
    {
        $foreign = Category::factory()->create();

        $this->getJson(route('tracking.cell.transactions', [2026, $foreign->id, 3]))->assertNotFound();
        $this->getJson('/tracking/2026/'.$this->category->id.'/13/transactions')->assertNotFound();
    }

    public function test_a_net_refund_month_offers_a_negative_ghost(): void
    {
        // The month's refunds exceed its charges. This used to clamp to zero and
        // then be dropped from the rollup, so the cell rendered exactly as if the
        // ledger held nothing for it at all.
        Transaction::factory()->for($this->user)->for($this->account)->create([
            'category_id' => $this->category->id, 'date' => '2026-04-02', 'amount' => -40,
        ]);
        Transaction::factory()->for($this->user)->for($this->account)->create([
            'category_id' => $this->category->id, 'date' => '2026-04-11', 'amount' => 140,
        ]);

        $response = $this->get('/tracking/2026')->assertOk();

        $response->assertViewHas('actuals', [$this->category->id.'_4' => '-100.00']);
        $response->assertSee('data-actual="-100.00"', false);
        $response->assertSee('placeholder="-100.00"', false);
        $response->assertSee('class="ghost-accept"', false);
    }
}
