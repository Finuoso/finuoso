<?php

namespace Tests\Feature;

use App\Enums\AccountType;
use App\Enums\CashFlow;
use App\Enums\TransactionSource;
use App\Enums\TransactionStatus;
use App\Models\Account;
use App\Models\Category;
use App\Models\Transaction;
use App\Models\TransactionSplit;
use App\Models\User;
use App\Services\TransferService;
use App\Support\LedgerFilter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LedgerTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Account $account;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->signIn();
        $this->account = Account::factory()->for($this->user)->create(['starting_balance' => 100]);
    }

    public function test_ledger_shows_transactions_with_running_balance(): void
    {
        Transaction::factory()->for($this->user)->for($this->account)->create([
            'date' => '2026-03-01', 'payee' => 'Grocery Mart', 'amount' => -40.25,
        ]);
        Transaction::factory()->for($this->user)->for($this->account)->create([
            'date' => '2026-03-05', 'payee' => 'Paycheck', 'amount' => 500,
        ]);

        $this->get("/accounts/{$this->account->id}/ledger")
            ->assertOk()
            ->assertSee('Grocery Mart')
            ->assertSee('$59.75')   // 100 - 40.25
            ->assertSee('$559.75'); // + 500
    }

    /**
     * A credit card's negative running balance is its normal state (money owed) and
     * must not be painted text-danger; a positive one is the unusual credit-balance
     * case and gets flagged instead. See AccountType::balanceColorClass().
     */
    public function test_credit_card_balance_flags_a_credit_not_a_normal_owed_balance(): void
    {
        $card = Account::factory()->for($this->user)->create([
            'type' => AccountType::CreditCard, 'starting_balance' => 0,
        ]);
        Transaction::factory()->for($this->user)->for($card)->create([
            'date' => '2026-03-01', 'payee' => 'Groceries', 'amount' => -50,
        ]);
        Transaction::factory()->for($this->user)->for($card)->create([
            'date' => '2026-03-05', 'payee' => 'Overpayment', 'amount' => 75,
        ]);

        $html = $this->get("/accounts/{$card->id}/ledger")->assertOk()->getContent();

        // Row 1: -50, normal owed balance — no danger color.
        $this->assertStringContainsString('d-sm-table-cell "', $html);
        // Row 2: +25, an unusual credit balance — flagged instead of red.
        $this->assertStringContainsString('d-sm-table-cell text-warning-emphasis"', $html);
        $this->assertStringNotContainsString('d-sm-table-cell text-danger"', $html);
    }

    public function test_running_balance_anchors_correctly_across_pages(): void
    {
        foreach (range(1, 51) as $i) {
            Transaction::factory()->for($this->user)->for($this->account)->create([
                'date' => now()->subDays(60 - $i)->toDateString(),
                'amount' => -1,
            ]);
        }

        // Page 2 holds the single oldest row: 100 - 1.
        $this->get("/accounts/{$this->account->id}/ledger?page=2")
            ->assertOk()->assertSee('$99.00');

        // Page 1's newest row reflects all 51 outflows.
        $this->get("/accounts/{$this->account->id}/ledger")
            ->assertOk()->assertSee('$49.00');
    }

    public function test_filters_narrow_results_and_hide_balance_column(): void
    {
        Transaction::factory()->for($this->user)->for($this->account)->create([
            'date' => '2026-02-01', 'payee' => 'Coffee Shop', 'amount' => -5,
        ]);
        Transaction::factory()->for($this->user)->for($this->account)->create([
            'date' => '2026-02-02', 'payee' => 'Hardware Store', 'amount' => -20,
        ]);

        $this->get("/accounts/{$this->account->id}/ledger?search=Coffee")
            ->assertOk()
            ->assertSee('Coffee Shop')
            ->assertDontSee('Hardware Store')
            ->assertDontSee('<th class="text-end">Balance</th>', false);
    }

    public function test_uncleared_filter_excludes_cleared_transactions(): void
    {
        Transaction::factory()->for($this->user)->for($this->account)->cleared()->create(['payee' => 'Settled Diner']);
        Transaction::factory()->for($this->user)->for($this->account)->create(['payee' => 'Outstanding Cafe']);

        $this->get("/accounts/{$this->account->id}/ledger?uncleared=1")
            ->assertOk()
            ->assertSee('Outstanding Cafe')
            ->assertDontSee('Settled Diner');
    }

    public function test_store_creates_outflow_with_negative_amount(): void
    {
        $category = Category::factory()->for($this->user)->create();

        $this->post("/accounts/{$this->account->id}/transactions", [
            'date' => '2026-03-10',
            'payee' => 'Gas Station',
            'amount' => 35.75,
            'direction' => 'outflow',
            'category_id' => $category->id,
        ])->assertRedirect("/accounts/{$this->account->id}/ledger");

        $transaction = Transaction::query()->firstOrFail();
        $this->assertSame('-35.75', $transaction->amount);
        $this->assertSame($category->id, $transaction->category_id);
        $this->assertSame($this->user->id, $transaction->user_id);
        $this->assertNotNull($transaction->fingerprint);
    }

    public function test_store_creates_inflow_with_positive_amount(): void
    {
        $this->post("/accounts/{$this->account->id}/transactions", [
            'date' => '2026-03-10',
            'payee' => 'Employer',
            'amount' => 1200,
            'direction' => 'inflow',
        ])->assertRedirect();

        $this->assertSame('1200.00', Transaction::query()->firstOrFail()->amount);
    }

    public function test_update_edits_transaction_and_refreshes_fingerprint(): void
    {
        $transaction = Transaction::factory()->for($this->user)->for($this->account)->create([
            'date' => '2026-03-01', 'payee' => 'Before', 'amount' => -10,
        ]);
        $oldFingerprint = $transaction->fingerprint;

        $this->put("/transactions/{$transaction->id}", [
            'date' => '2026-03-02',
            'payee' => 'After',
            'amount' => 12.50,
            'direction' => 'outflow',
        ])->assertRedirect("/accounts/{$this->account->id}/ledger");

        $transaction->refresh();
        $this->assertSame('After', $transaction->payee);
        $this->assertSame('-12.50', $transaction->amount);
        $this->assertNotSame($oldFingerprint, $transaction->fingerprint);
    }

    /**
     * The dedupe rule's freeze: an imported row's fingerprint names what the
     * bank sent, so an edit must not move it or the next overlapping import
     * brings the row in again.
     */
    public function test_editing_an_imported_row_keeps_its_fingerprint(): void
    {
        $transaction = Transaction::factory()->for($this->user)->for($this->account)->create([
            'date' => '2026-03-01', 'payee' => 'POS 4421 GROCER', 'amount' => -10,
            'source' => TransactionSource::Import,
        ]);
        $oldFingerprint = $transaction->fingerprint;

        $this->put("/transactions/{$transaction->id}", [
            'date' => '2026-03-02',
            'payee' => 'Grocer',
            'amount' => 12.50,
            'direction' => 'outflow',
        ])->assertRedirect("/accounts/{$this->account->id}/ledger");

        $transaction->refresh();
        $this->assertSame('Grocer', $transaction->payee);
        $this->assertSame($oldFingerprint, $transaction->fingerprint);
    }

    public function test_destroy_deletes_transaction(): void
    {
        $transaction = Transaction::factory()->for($this->user)->for($this->account)->create();

        $this->delete("/transactions/{$transaction->id}")
            ->assertRedirect("/accounts/{$this->account->id}/ledger");

        $this->assertDatabaseMissing('transactions', ['id' => $transaction->id]);
    }

    public function test_cleared_toggle_updates_status(): void
    {
        $transaction = Transaction::factory()->for($this->user)->for($this->account)->create();

        $this->putJson("/transactions/{$transaction->id}/status", ['cleared' => true])
            ->assertOk()
            ->assertJson(['cleared' => true]);
        $this->assertSame(TransactionStatus::Cleared, $transaction->refresh()->status);

        $this->putJson("/transactions/{$transaction->id}/status", ['cleared' => false])
            ->assertOk()
            ->assertJson(['cleared' => false]);
        $this->assertSame(TransactionStatus::Uncleared, $transaction->refresh()->status);
    }

    /**
     * The toggle repaints the header's Cleared line from this answer, so it has to
     * carry exactly what a reload would draw: the figure and its color class.
     */
    public function test_cleared_toggle_answers_with_the_header_cleared_balance(): void
    {
        Transaction::factory()->for($this->user)->for($this->account)->create([
            'amount' => 1500, 'status' => TransactionStatus::Uncleared,
        ]);
        $rent = Transaction::factory()->for($this->user)->for($this->account)->create([
            'amount' => -1350.25, 'status' => TransactionStatus::Uncleared,
        ]);

        foreach ([[true, '-$1,250.25', 'text-danger'], [false, '$100.00', 'text-muted']] as [$cleared, $figure, $class]) {
            $this->putJson("/transactions/{$rent->id}/status", ['cleared' => $cleared])
                ->assertOk()
                ->assertExactJson([
                    'cleared' => $cleared,
                    'cleared_balance' => $figure,
                    'cleared_balance_class' => $class,
                    'bank_drift' => null,
                ]);

            $this->get("/accounts/{$this->account->id}/ledger")
                ->assertOk()
                ->assertSee('<div class="small '.$class.'" id="clearedBalanceLine">Cleared: <span id="clearedBalance">'.$figure.'</span></div>', false);
        }
    }

    /**
     * The badge used to repeat exactly what Payee already said (both are the same
     * `'Transfer to/from {account}'` TransferService writes); Payee is now the one
     * place that says it, as a link to the peer row.
     */
    public function test_transfer_row_links_payee_to_the_peer_and_drops_the_badge(): void
    {
        $savings = Account::factory()->for($this->user)->create(['name' => 'Savings']);
        $out = app(TransferService::class)->create($this->account, $savings, [
            'date' => '2026-04-01', 'amount' => 100,
        ]);

        $html = $this->get("/accounts/{$this->account->id}/ledger")->assertOk()->getContent();

        $this->assertStringNotContainsString('badge text-bg-info', $html);
        $this->assertStringContainsString(
            "/accounts/{$savings->id}/ledger?highlight={$out->transferPeer->id}",
            $html
        );
        $this->assertStringContainsString("#txn-{$out->transferPeer->id}", $html);
    }

    /**
     * Category is a live picker on an ordinary row. A transfer offers it quietly
     * from either side, and once one side holds it the other only says where.
     */
    public function test_a_transfer_offers_its_one_category_instead_of_a_picker(): void
    {
        $income = Category::factory()->for($this->user)->create(['name' => 'Pension', 'cash_flow' => CashFlow::Income]);
        $savings = Account::factory()->for($this->user)->create(['name' => 'Savings']);
        $out = app(TransferService::class)->create($savings, $this->account, ['date' => '2026-04-01', 'amount' => 100]);
        $in = $out->transferPeer;
        $ledger = fn (Account $account) => $this->get("/accounts/{$account->id}/ledger")->assertOk()->getContent();

        foreach ([[$savings, $out], [$this->account, $in]] as [$account, $leg]) {
            $html = $ledger($account);
            $this->assertStringNotContainsString('class="form-select form-select-sm category-select"', $html);
            $this->assertSame(2, substr_count($html, 'data-transfer-category="'.$leg->id.'"'), 'the cell and the subline');
            $this->assertStringNotContainsString('>Uncategorized<', $html);
        }

        $this->putJson("/transactions/{$out->id}/category", ['category_id' => $income->id])->assertOk();

        $this->assertStringContainsString('title="Pension, in '.$this->account->name.'"', $ledger($savings));
        // Either side's Edit opens on the transfer's category.
        $this->assertStringContainsString('data-category="'.$income->id.'"', $ledger($savings));
        $this->assertStringNotContainsString('data-transfer-category="'.$out->id.'"', $ledger($savings));
        $this->assertSame(2, substr_count($ledger($this->account), 'data-transfer-category="'.$in->id.'"'));
    }

    /**
     * Below md the Category column is dropped, so its fact comes back as a line
     * under the payee: the name (tap to change), Uncategorized when there is none,
     * and a split's count (a transfer's is the test above's). It lives inside the payee cell, so the column ladder's
     * th/td counts are untouched.
     */
    public function test_payee_cell_carries_a_category_subline_below_md(): void
    {
        $groceries = Category::factory()->for($this->user)->create(['name' => 'Groceries']);
        $filed = Transaction::factory()->for($this->user)->for($this->account)
            ->create(['category_id' => $groceries->id, 'payee' => 'Corner Market']);
        $loose = Transaction::factory()->for($this->user)->for($this->account)
            ->create(['category_id' => null, 'payee' => 'Mystery Shop']);
        $split = Transaction::factory()->for($this->user)->for($this->account)
            ->create(['amount' => -40, 'payee' => 'Big Box']);
        TransactionSplit::factory()->count(3)->create(['transaction_id' => $split->id, 'amount' => -10]);

        $html = $this->get("/accounts/{$this->account->id}/ledger")->assertOk()->getContent();

        $this->assertStringContainsString('class="ledger-subline d-md-none"', $html);
        $this->assertMatchesRegularExpression(
            '/data-subline-category="'.$filed->id.'"\s+data-category="'.$groceries->id.'"[^>]*>Groceries</', $html);
        $this->assertMatchesRegularExpression(
            '/class="ledger-subline-link text-warning-emphasis"\s+data-subline-category="'.$loose->id.'"[^>]*>Uncategorized</', $html);
        $this->assertStringContainsString('Split &middot; 3 categories', $html);

        // Below sm Memo's column is gone too, so a note that exists rides on the end
        // of this line, and its popover's Edit opens the row's own Edit dialog.
        $noted = Transaction::factory()->for($this->user)->for($this->account)
            ->create(['category_id' => $groceries->id, 'payee' => 'Noted Cafe', 'memo' => 'Team lunch']);
        $html = $this->get("/accounts/{$this->account->id}/ledger")->assertOk()->getContent();
        $this->assertStringContainsString('ledger-subline-memo has-note d-sm-none', $html);
        $this->assertStringContainsString('data-note="Team lunch"', $html);
        $this->assertStringContainsString('data-note-edit="#txn-'.$noted->id.' button[data-mode=edit]"', $html);
        $this->assertSame(1, substr_count($html, 'ledger-subline-memo'));
        $this->assertStringNotContainsString('data-subline-category="'.$split->id.'"', $html);
    }

    /** A bank's payee can run past a hundred characters: the row trims it, and the title keeps it whole. */
    public function test_long_names_are_trimmed_and_keep_their_full_text_in_the_title(): void
    {
        $payee = 'PURCHASE AUTHORIZED ON 03/14 AMAZON MARKETPLACE*2K4TY81Z0 SEATTLE WA CARD 4821';
        $memo = 'What this purchase was for, at some length';
        $category = Category::factory()->for($this->user)->create(['name' => 'Homeowners Insurance and Dues']);
        Transaction::factory()->for($this->user)->for($this->account)
            ->create(['payee' => $payee, 'memo' => $memo, 'category_id' => $category->id]);
        $split = Transaction::factory()->for($this->user)->for($this->account)->create(['amount' => -40, 'payee' => 'Big Box']);
        TransactionSplit::factory()->count(2)->create(['transaction_id' => $split->id, 'category_id' => $category->id, 'amount' => -20]);

        $html = $this->get("/accounts/{$this->account->id}/ledger")->assertOk()->getContent();

        $this->assertStringContainsString('<span class="ledger-clip" title="'.$payee.'">'.$payee.'</span>', $html);
        $this->assertMatchesRegularExpression('/class="memo-preview[^>]*title="'.$memo.'"/', $html);
        $this->assertMatchesRegularExpression('/data-subline-category=[^>]*title="'.$category->name.'"/', $html);
        $this->assertStringContainsString('title="'.$split->fresh()->splitSummarySentence().'"', $html);
    }

    /**
     * Every write on this page that is not a modal form repaints by *reloading*,
     * and a browser restores form controls on a reload of the same history entry
     * — so without the opt-out a bulk recategorize reloaded straight back onto
     * each row's old category, and so did a manual refresh. Only a navigation
     * (applying a filter) showed what was stored. The server half was right
     * throughout, which is why this pins the markup rather than the write.
     */
    public function test_row_controls_opt_out_of_form_state_restoration(): void
    {
        $old = Category::factory()->for($this->user)->create();
        $new = Category::factory()->for($this->user)->create();
        $transaction = Transaction::factory()->for($this->user)->for($this->account)
            ->create(['category_id' => $old->id]);

        $this->postJson("/accounts/{$this->account->id}/transactions/bulk", [
            'action' => 'category', 'category_id' => $new->id, 'ids' => [$transaction->id],
        ])->assertOk();

        $html = $this->get("/accounts/{$this->account->id}/ledger")->assertOk()->getContent();

        preg_match_all('/<(?:select|input)\b[^>]*(?:category-select|cleared-toggle|data-bulk-check|data-bulk-all)[^>]*>/', $html, $tags);
        $this->assertCount(4, $tags[0]);
        foreach ($tags[0] as $tag) {
            $this->assertStringContainsString('autocomplete="off"', $tag);
        }

        $this->assertMatchesRegularExpression(
            '/<select[^>]*category-select[^>]*>.*?<option value="'.$new->id.'"\s+selected/s',
            $html
        );
    }

    public function test_category_update_saves_and_clears(): void
    {
        $category = Category::factory()->for($this->user)->create();
        $transaction = Transaction::factory()->for($this->user)->for($this->account)->create();

        $this->putJson("/transactions/{$transaction->id}/category", ['category_id' => $category->id])
            ->assertOk()
            ->assertJson(['category_id' => $category->id, 'category_name' => $category->name]);
        $this->assertSame($category->id, $transaction->refresh()->category_id);

        $this->putJson("/transactions/{$transaction->id}/category", ['category_id' => null])
            ->assertOk()
            ->assertJson(['category_id' => null]);
        $this->assertNull($transaction->refresh()->category_id);
    }

    /**
     * Once split rows exist, the transaction's own category_id is no longer
     * the operative fact — the inline picker must not overwrite it out from
     * under them.
     */
    public function test_category_update_is_blocked_once_a_transaction_is_split(): void
    {
        $category = Category::factory()->for($this->user)->create();
        $transaction = Transaction::factory()->for($this->user)->for($this->account)->create();
        TransactionSplit::factory()->create(['transaction_id' => $transaction->id, 'amount' => 5]);

        $this->putJson("/transactions/{$transaction->id}/category", ['category_id' => $category->id])
            ->assertStatus(422);
    }

    /**
     * The transaction modal reads the Edit button's dataset rather than
     * fetching, so a split row's rows have to ride along on it — otherwise the
     * modal's Category slot falls back to the picker and shows the dormant
     * category_id as though it were the row's category.
     *
     * @return list<array<string, mixed>>
     */
    private function editButtonSplits(string $html): array
    {
        $this->assertSame(1, preg_match_all('/data-splits="([^"]*)"/', $html, $matches));

        return json_decode(html_entity_decode($matches[1][0], ENT_QUOTES), true);
    }

    public function test_edit_button_carries_the_split_rows_for_a_split_transaction(): void
    {
        $groceries = Category::factory()->for($this->user)->create(['name' => 'Groceries']);
        $gas = Category::factory()->for($this->user)->create(['name' => 'Gas']);
        $transaction = Transaction::factory()->for($this->user)->for($this->account)->create();
        $first = TransactionSplit::factory()->create(['transaction_id' => $transaction->id, 'category_id' => $groceries->id, 'amount' => 30, 'sort_order' => 0]);
        $second = TransactionSplit::factory()->create(['transaction_id' => $transaction->id, 'category_id' => $gas->id, 'amount' => 12.50, 'sort_order' => 1]);

        $html = $this->get("/accounts/{$this->account->id}/ledger")->assertOk()->getContent();

        $this->assertSame([
            ['id' => $first->id, 'category_id' => $groceries->id, 'amount' => '30.00'],
            ['id' => $second->id, 'category_id' => $gas->id, 'amount' => '12.50'],
        ], $this->editButtonSplits($html));
    }

    public function test_edit_button_carries_no_split_rows_for_an_unsplit_transaction(): void
    {
        Transaction::factory()->for($this->user)->for($this->account)->create();

        $html = $this->get("/accounts/{$this->account->id}/ledger")->assertOk()->getContent();

        $this->assertSame([], $this->editButtonSplits($html));
    }

    /**
     * Splitting lives in the Edit Transaction modal now, beside the picker —
     * the separate split modal, and the handoff between the two, are gone.
     */
    public function test_the_transaction_modal_carries_the_split_editor_and_no_split_modal_remains(): void
    {
        Transaction::factory()->for($this->user)->for($this->account)->create();

        $html = $this->get("/accounts/{$this->account->id}/ledger")->assertOk()->getContent();

        $this->assertStringContainsString('id="txnSplitBtn"', $html);
        $this->assertStringContainsString('name="split_mode"', $html);
        $this->assertStringContainsString('id="txnSplitList"', $html);
        $this->assertStringNotContainsString('id="splitModal"', $html);
    }

    /**
     * Exactly two splits render as two stacked "Category · Amount" lines
     * rather than a joined sentence — see .split-summary-lines in app.scss.
     */
    public function test_split_summary_shows_a_line_per_split_for_exactly_two_splits(): void
    {
        $groceries = Category::factory()->for($this->user)->create(['name' => 'Groceries']);
        $gas = Category::factory()->for($this->user)->create(['name' => 'Gas']);
        $transaction = Transaction::factory()->for($this->user)->for($this->account)->create();
        TransactionSplit::factory()->create(['transaction_id' => $transaction->id, 'category_id' => $groceries->id, 'amount' => 42.10]);
        TransactionSplit::factory()->create(['transaction_id' => $transaction->id, 'category_id' => $gas->id, 'amount' => 10]);

        $html = $this->get("/accounts/{$this->account->id}/ledger")->assertOk()->getContent();

        $this->assertStringContainsString('split-summary-lines', $html);
        $this->assertStringContainsString('Groceries', $html);
        $this->assertStringContainsString('$42.10', $html);
        $this->assertStringContainsString('Gas', $html);
        $this->assertStringContainsString('$10.00', $html);
    }

    /**
     * Three or more splits run together as one comma-joined, clamped
     * sentence — see .split-summary-sentence in app.scss.
     */
    public function test_split_summary_joins_three_or_more_splits_as_a_sentence(): void
    {
        $groceries = Category::factory()->for($this->user)->create(['name' => 'Groceries']);
        $gas = Category::factory()->for($this->user)->create(['name' => 'Gas']);
        $dining = Category::factory()->for($this->user)->create(['name' => 'Dining']);
        $transaction = Transaction::factory()->for($this->user)->for($this->account)->create();
        TransactionSplit::factory()->create(['transaction_id' => $transaction->id, 'category_id' => $groceries->id, 'amount' => 10]);
        TransactionSplit::factory()->create(['transaction_id' => $transaction->id, 'category_id' => $gas->id, 'amount' => 20]);
        TransactionSplit::factory()->create(['transaction_id' => $transaction->id, 'category_id' => $dining->id, 'amount' => 30]);

        $html = $this->get("/accounts/{$this->account->id}/ledger")->assertOk()->getContent();

        $this->assertStringContainsString('split-summary-sentence', $html);
        $this->assertStringContainsString('Groceries $10.00, Gas $20.00, Dining $30.00', $html);
    }

    /**
     * Filtering by a category also surfaces a split transaction whose relevant
     * category only appears in one of its split rows, not its own (untouched,
     * possibly stale) category_id.
     */
    public function test_category_filter_matches_a_split_row_not_just_the_transactions_own_category(): void
    {
        $groceries = Category::factory()->for($this->user)->create();
        $other = Category::factory()->for($this->user)->create();

        $whole = Transaction::factory()->for($this->user)->for($this->account)
            ->create(['category_id' => $groceries->id, 'payee' => 'Whole Groceries']);
        $split = Transaction::factory()->for($this->user)->for($this->account)
            ->create(['category_id' => $other->id, 'payee' => 'Split Costco']);
        TransactionSplit::factory()->create(['transaction_id' => $split->id, 'category_id' => $groceries->id, 'amount' => 10]);
        $unrelated = Transaction::factory()->for($this->user)->for($this->account)
            ->create(['category_id' => $other->id, 'payee' => 'Unrelated']);

        $html = $this->get("/accounts/{$this->account->id}/ledger?category={$groceries->id}")
            ->assertOk()->getContent();

        $this->assertStringContainsString('Whole Groceries', $html);
        $this->assertStringContainsString('Split Costco', $html);
        $this->assertStringNotContainsString('Unrelated', $html);
    }

    public function test_memo_updates_and_clears_from_the_row_icon(): void
    {
        $transaction = Transaction::factory()->for($this->user)->for($this->account)->create(['memo' => null]);

        $this->putJson("/transactions/{$transaction->id}/memo", ['memo' => 'Split with roommate'])
            ->assertOk()
            ->assertJson(['memo' => 'Split with roommate']);
        $this->assertSame('Split with roommate', $transaction->refresh()->memo);

        $this->putJson("/transactions/{$transaction->id}/memo", ['memo' => null])
            ->assertOk()
            ->assertJson(['memo' => null]);
        $this->assertNull($transaction->refresh()->memo);

        $this->putJson("/transactions/{$transaction->id}/memo", ['memo' => str_repeat('x', 256)])
            ->assertJsonValidationErrors('memo');

        $foreign = Transaction::factory()->create(); // belongs to another user
        $this->putJson("/transactions/{$foreign->id}/memo", ['memo' => 'nope'])
            ->assertNotFound();
    }

    /**
     * A transfer's peer is rarely on page 1 of its own account's ledger (50/page);
     * the highlight link has to resolve the actual page rather than rely on the
     * anchor alone.
     */
    public function test_highlighted_transaction_resolves_to_its_actual_page(): void
    {
        $savings = Account::factory()->for($this->user)->create();
        foreach (range(1, 51) as $i) {
            Transaction::factory()->for($this->user)->for($savings)->create([
                'date' => now()->subDays(60 - $i)->toDateString(),
            ]);
        }
        $oldest = Transaction::query()->where('account_id', $savings->id)->orderBy('date')->firstOrFail();

        $html = $this->get("/accounts/{$savings->id}/ledger?highlight={$oldest->id}")
            ->assertOk()->getContent();

        $this->assertStringContainsString("id=\"txn-{$oldest->id}\"", $html);
    }

    public function test_foreign_category_is_rejected(): void
    {
        $foreignCategory = Category::factory()->create(); // belongs to another user

        $this->post("/accounts/{$this->account->id}/transactions", [
            'date' => '2026-03-10',
            'payee' => 'Sneaky',
            'amount' => 5,
            'direction' => 'outflow',
            'category_id' => $foreignCategory->id,
        ])->assertSessionHasErrors('category_id');
    }

    /**
     * Full width below lg, `.container`'s own maximums above. The ledger drops columns
     * to fit, so a container narrower than the screen costs it a column rather than
     * just some margin — which is why this page has a width tier at all.
     */
    public function test_the_ledger_takes_the_whole_viewport_below_lg(): void
    {
        $this->get("/accounts/{$this->account->id}/ledger")
            ->assertOk()
            ->assertSee('class="container-fluid container-columns"', false);
    }

    /**
     * The responsive column ladder. Every one of these is a `d-none d-*-table-cell`
     * pair that has to stay matched between the <th> and the <td> — a head that drops
     * at md over a body that drops at lg shifts every cell in the row by one from that
     * breakpoint down, and the page still renders, so nothing else catches it.
     */
    public function test_the_column_ladder_pairs_every_head_with_its_body_cell(): void
    {
        Transaction::factory()->for($this->user)->for($this->account)->create([
            'date' => '2026-03-01', 'payee' => 'Grocery Mart', 'amount' => -40.25, 'memo' => 'Weekly shop',
        ]);

        // Scoped to the table, not the whole page: the card header above it now carries
        // its own d-none/d-*-none pairs for the collapsing toolbar (see the ledger
        // toolbar rule), and counting those here would make this test fail for reasons
        // that have nothing to do with the column ladder it is about.
        $html = $this->tableMarkup(
            $this->get("/accounts/{$this->account->id}/ledger")->assertOk()->getContent(),
        );

        // tier => how many cells carry it (one <th>, one <td> for the one row here, and
        // one for the opening balance line beneath it, which must hold the same ladder).
        // Memo is no longer a restored-last text column (see the ledger columns
        // rule) — it's an icon at every tier, swapped for an inline preview at xl,
        // so it contributes to the xl tiers below rather than d-none d-lg-table-cell.
        $tiers = [
            'd-none d-md-table-cell' => 3,   // Category
            'd-none d-lg-table-cell' => 6,   // Debit, Credit
            'd-lg-none' => 3,                // the merged signed Amount
            'd-none d-sm-table-cell' => 9,   // Balance (unfiltered only), Cleared, Memo
            'd-xl-none' => 1,                // Memo icon, hidden once the preview takes over
            'd-none d-xl-inline-block' => 1, // Memo inline preview
        ];

        foreach ($tiers as $tier => $expected) {
            $this->assertSame($expected, substr_count($html, $tier), "expected {$expected} cells at tier {$tier}");
        }

        // The condensed date is rendered alongside the full one, not instead of it —
        // both are in the markup and CSS picks. Losing either leaves a blank column.
        $this->assertStringContainsString('Mar 1, 2026', $html);
        $this->assertStringContainsString('3/1/26', $html);

        // Bulk edit's two columns are a head/body pair each, exactly like the tiers
        // above, but they are *not* rungs of this ladder and must never take a
        // `d-*-table-cell` class — they swap for each other under .bulk-mode, which
        // is what keeps a tenth column affordable here. The counts above are the
        // assertion that they stayed out of it; these two are the assertion that
        // they stayed matched, which nothing else would catch.
        $this->assertSame(3, substr_count($html, 'bulk-col'));
        $this->assertSame(3, substr_count($html, 'row-actions'));
    }

    public function test_the_last_page_ends_on_the_opening_balance_the_running_balances_start_from(): void
    {
        $this->account->update(['starting_balance' => 1342.00, 'started_on' => '2026-01-09']);
        Transaction::factory()->count(51)->for($this->user)->for($this->account)->create(['date' => '2026-03-01', 'amount' => -1]);
        $url = "/accounts/{$this->account->id}/ledger";

        $this->get($url)->assertOk()->assertDontSee('data-opening-balance', false);
        $this->get("{$url}?page=2")->assertOk()
            ->assertSeeInOrder(['data-opening-balance', 'Jan 9, 2026', 'Opening balance', '$1,342.00'], false);
        // A filtered ledger draws no running balance, so it has nothing to start.
        $this->get("{$url}?from=2026-01-01")->assertOk()->assertDontSee('data-opening-balance', false);
        // A line on the page and nothing else: it is in no count and no total.
        $this->assertSame(51, $this->account->transactions()->count());
        $this->assertSame(1291.0, $this->account->currentBalance());
    }

    public function test_the_opening_balance_carries_no_date_when_older_rows_were_imported_behind_it(): void
    {
        $this->account->update(['starting_balance' => 10, 'started_on' => '2026-02-01']);
        Transaction::factory()->for($this->user)->for($this->account)->create(['date' => '2025-12-01', 'amount' => -1]);

        $this->get("/accounts/{$this->account->id}/ledger")->assertOk()
            ->assertSee('data-opening-balance', false)->assertDontSee('Feb 1, 2026');
    }

    /** Everything between the ledger table's opening and closing tags. */
    private function tableMarkup(string $html): string
    {
        $start = strpos($html, '<table');
        $end = strpos($html, '</table>', (int) $start);
        $this->assertNotFalse($start);
        $this->assertNotFalse($end);

        return substr($html, (int) $start, (int) $end - (int) $start);
    }

    /**
     * Status is the one filter with no control on the bar at any width, so the bar's
     * own copy is permanently `d-none`. It still has to be *rendered* there: a
     * display:none field posts, and leaving it out is how a submit from the bar would
     * silently reset a filter the reader never touched — which is the same reason every
     * other field the ladder has cut stays in the markup.
     */
    public function test_status_is_rendered_into_both_forms_though_the_bar_never_draws_it(): void
    {
        foreach (['', '?status=cleared', '?status=uncleared'] as $query) {
            $html = $this->get("/accounts/{$this->account->id}/ledger{$query}")->assertOk()->getContent();

            $this->assertSame(1, substr_count($html, 'id="ledgerFilterBarStatus"'), "bar copy, {$query}");
            $this->assertSame(1, substr_count($html, 'id="ledgerFilterDialogStatus"'), "modal copy, {$query}");
        }
    }

    /**
     * Three states rather than the boolean this replaced. Uncleared is *not cleared*,
     * which is how the checkbox always behaved, so a Pending row goes with it rather
     * than falling between the two options — see App\Enums\LedgerStatusFilter.
     */
    public function test_the_status_filter_selects_each_of_its_three_states(): void
    {
        foreach ([
            'Settled' => TransactionStatus::Cleared,
            'Outstanding' => TransactionStatus::Uncleared,
            'Inflight' => TransactionStatus::Pending,
        ] as $payee => $status) {
            Transaction::factory()->for($this->user)->for($this->account)
                ->create(['payee' => $payee, 'status' => $status]);
        }

        $rows = function (string $query) {
            $html = $this->tableMarkup($this->get("/accounts/{$this->account->id}/ledger{$query}")->assertOk()->getContent());

            return array_values(array_filter(
                ['Settled', 'Outstanding', 'Inflight'],
                fn ($payee) => str_contains($html, $payee),
            ));
        };

        $this->assertSame(['Settled', 'Outstanding', 'Inflight'], $rows('?status=all'));
        $this->assertSame(['Settled'], $rows('?status=cleared'));
        $this->assertSame(['Outstanding', 'Inflight'], $rows('?status=uncleared'));

        // The boolean the select replaced. A bookmark from before 2026-09 still
        // filters rather than quietly coming back as an unfiltered page.
        $this->assertSame(['Outstanding', 'Inflight'], $rows('?uncleared=1'));
    }

    /**
     * The collapsing toolbar's contract on this page. Import and Export are declared
     * once and rendered twice — inline at xl, in the ⋯ menu below it — so a reader
     * never loses an action to a narrow viewport, which is what the old
     * `d-none d-md-inline-block` did. The two counts have to match: an action present
     * in only one rendering is an action that disappears at some width.
     */
    public function test_every_toolbar_action_is_rendered_both_inline_and_in_the_menu(): void
    {
        Transaction::factory()->for($this->user)->for($this->account)->create(['date' => '2026-03-01']);

        $html = $this->get("/accounts/{$this->account->id}/ledger")->assertOk()->getContent();

        foreach (['Import', 'Export', 'Select'] as $label) {
            $this->assertSame(2, substr_count($html, 'data-toolbar-action="'.$label.'"'), $label);
        }

        // And nothing else slipped into either rendering: three actions, two copies each.
        $this->assertSame(6, substr_count($html, 'data-toolbar-action='));
    }

    /**
     * Below xl the five filters live in #ledgerFilterModal instead of on the header
     * row. Driven off LedgerFilter::rules() rather than a written-out list: the whole
     * reason the fields are one partial rendered twice is that a sixth filter reaching
     * only one of the forms would work at one width and silently vanish at another.
     */
    public function test_the_filter_modal_carries_every_field_the_filter_declares(): void
    {
        $html = $this->get("/accounts/{$this->account->id}/ledger")->assertOk()->getContent();

        $modal = substr($html, (int) strpos($html, 'id="ledgerFilterModal"'));
        $modal = substr($modal, 0, (int) strpos($modal, '</form>'));

        foreach (array_keys(LedgerFilter::rules()) as $field) {
            $this->assertStringContainsString('name="'.$field.'"', $modal, $field);
        }
    }

    /**
     * Every active filter shows as its own chip beside the bar, regardless of viewport —
     * not just the ones a narrow width has pushed off screen, and not folded into one
     * sentence the way the old collapsed-button summary was.
     */
    public function test_every_active_filter_is_listed_as_its_own_chip(): void
    {
        $html = $this->get("/accounts/{$this->account->id}/ledger?from=2026-03-01&to=2026-03-31&search=amazon")
            ->assertOk()
            ->getContent();

        $this->assertStringContainsString('Mar 1, 2026 – Mar 31, 2026', $html);
        $this->assertStringContainsString('“amazon”', $html);
    }

    /**
     * A chip's clear link is the current filter minus only that chip's own fields —
     * clicking one drops that filter and leaves the rest of the query string alone.
     */
    public function test_a_filter_chips_clear_link_drops_only_that_filter(): void
    {
        $html = $this->get("/accounts/{$this->account->id}/ledger?from=2026-03-01&to=2026-03-31&search=amazon")
            ->assertOk()
            ->getContent();

        // Blade escapes the href attribute, so a multi-param query string's "&"
        // reaches the page as "&amp;".
        $this->assertStringContainsString(
            route('ledger.index', ['account' => $this->account, 'search' => 'amazon']),
            $html,
        );
        $this->assertStringContainsString(
            str_replace(
                '&',
                '&amp;',
                route('ledger.index', ['account' => $this->account, 'from' => '2026-03-01', 'to' => '2026-03-31']),
            ),
            $html,
        );
    }

    /**
     * Once a field is filtered its bar control disappears entirely — at every width,
     * not just a narrow one — so a reader can never open a dropdown, pick a new value
     * and have the page look filtered to something that was never submitted. It stays
     * in the form as `d-none`, so it still posts; #ledgerFilterModal is the place to
     * change its value in place.
     */
    public function test_an_active_fields_bar_control_is_hidden_but_still_posts(): void
    {
        $category = Category::factory()->for($this->user)->create();

        $html = $this->get("/accounts/{$this->account->id}/ledger?category={$category->id}")
            ->assertOk()
            ->getContent();

        // The wrapping <div> carries the visibility class; the <select> itself carries
        // none, so the wrapper's opening tag is what has to be re-found from the id.
        $selectStart = (int) strpos($html, 'id="ledgerFilterBarCategory"');
        $wrapperStart = (int) strrpos(substr($html, 0, $selectStart), '<div class="');
        $wrapper = substr($html, $wrapperStart, strpos($html, '</select>', $selectStart) - $wrapperStart);

        $this->assertStringContainsString('d-none', substr($wrapper, 0, strpos($wrapper, '>')));
        $this->assertMatchesRegularExpression(
            '/<option value="'.$category->id.'"[^>]*selected/',
            $wrapper,
        );
    }

    public function test_foreign_account_and_transaction_are_not_found(): void
    {
        $foreignAccount = Account::factory()->create();
        $foreignTransaction = Transaction::factory()->for($foreignAccount)->create([
            'user_id' => $foreignAccount->user_id,
        ]);

        $this->get("/accounts/{$foreignAccount->id}/ledger")->assertNotFound();
        $this->post("/accounts/{$foreignAccount->id}/transactions", [])->assertNotFound();
        $this->put("/transactions/{$foreignTransaction->id}", [])->assertNotFound();
        $this->delete("/transactions/{$foreignTransaction->id}")->assertNotFound();
        $this->putJson("/transactions/{$foreignTransaction->id}/status", ['cleared' => true])->assertNotFound();
        $this->putJson("/transactions/{$foreignTransaction->id}/category", ['category_id' => null])->assertNotFound();
    }
}
