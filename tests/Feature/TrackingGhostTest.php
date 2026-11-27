<?php

namespace Tests\Feature;

use App\Enums\CashFlow;
use App\Models\Account;
use App\Models\Category;
use App\Models\TrackingEntry;
use App\Models\Transaction;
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
            ->assertSee('title="Tracked: 100.00 · Transactions: 80.00"', false)
            ->assertDontSee('placeholder="80.00"', false); // stored value stays authoritative
    }

    public function test_page_is_unchanged_when_no_transactions_exist(): void
    {
        $this->get('/tracking/2026')
            ->assertOk()
            ->assertViewHas('actuals', [])
            ->assertDontSee('data-actual', false)
            ->assertDontSee('class="ghost-accept"', false);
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
