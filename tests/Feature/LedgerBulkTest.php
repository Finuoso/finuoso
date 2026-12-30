<?php

namespace Tests\Feature;

use App\Enums\CashFlow;
use App\Enums\TransactionSource;
use App\Enums\TransactionStatus;
use App\Models\Account;
use App\Models\Category;
use App\Models\Transaction;
use App\Models\TransactionSplit;
use App\Models\User;
use App\Services\TransferService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The ledger's bulk edit. Its whole reason to exist is that a batch is not
 * fifty single-row calls: it has a selection to resolve (which is a security
 * boundary), rows that cannot take the action (which must be named, not
 * silently dropped), and a fingerprint that only a model save maintains.
 */
class LedgerBulkTest extends TestCase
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

    private function bulk(array $body, ?Account $account = null)
    {
        return $this->postJson(
            '/accounts/'.($account ?? $this->account)->id.'/transactions/bulk',
            $body
        );
    }

    private function transactions(int $count, array $attributes = [])
    {
        return Transaction::factory()->count($count)->for($this->user)->for($this->account)->create($attributes);
    }

    // ----------------------------------------------------------------- markup

    /**
     * The mode is a class flip, so every part of it has to be *rendered* before
     * anything is selected — the bar, the checkbox column and the three dialogs.
     * A control the module reaches for and does not find fails silently.
     */
    public function test_the_page_renders_the_whole_mode_up_front(): void
    {
        $this->transactions(2);

        $html = $this->get("/accounts/{$this->account->id}/ledger")->assertOk()->getContent();

        $this->assertStringContainsString('id="ledgerCard"', $html);
        $this->assertStringContainsString('ledger-bulk-bar', $html);
        $this->assertStringContainsString('data-bulk-all', $html);
        $this->assertSame(2, substr_count($html, 'data-bulk-check'));

        foreach (['#bulkCategoryModal', '#bulkPayeeModal', '#bulkDeleteModal'] as $modal) {
            $this->assertStringContainsString('id="'.ltrim($modal, '#').'"', $html);
            $this->assertStringContainsString('data-bulk-open="'.$modal.'"', $html);
        }

        // The escalation offer counts what the filter matches, not what fits on
        // the page, and the filter rides along as the export modal's own JSON.
        $this->assertStringContainsString('data-bulk-total="2"', $html);
        $this->assertStringContainsString('data-filter-params=', $html);
    }

    /**
     * The bulk category picker is rendered *empty* on purpose — ledger-bulk.js
     * clones #txnCategory's options into it, because a fourth
     * <x-category-options> on this page breaks CategoryOptionsTest's exact count.
     */
    public function test_the_bulk_category_picker_is_left_empty_for_the_client_to_fill(): void
    {
        Category::factory()->for($this->user)->create(['name' => 'Groceries']);
        $this->transactions(1);

        $html = $this->get("/accounts/{$this->account->id}/ledger")->assertOk()->getContent();

        $this->assertMatchesRegularExpression('/<select[^>]*id="bulkCategory"[^>]*>\s*<\/select>/', $html);
    }

    /** Nothing to select means no bar, no checkbox column and no dialogs. */
    public function test_an_empty_ledger_renders_none_of_it(): void
    {
        $html = $this->get("/accounts/{$this->account->id}/ledger")->assertOk()->getContent();

        $this->assertStringNotContainsString('ledger-bulk-bar', $html);
        $this->assertStringNotContainsString('data-bulk-check', $html);
        $this->assertStringNotContainsString('bulkDeleteModal', $html);
        $this->assertStringNotContainsString('data-toolbar-action="Select"', $html);
    }

    // ---------------------------------------------------------------- actions

    public function test_it_sets_one_category_across_the_selection(): void
    {
        $category = Category::factory()->for($this->user)->create();
        $rows = $this->transactions(3);

        $this->bulk([
            'action' => 'category',
            'ids' => $rows->pluck('id')->all(),
            'category_id' => $category->id,
        ])->assertOk()->assertJson(['applied' => 3]);

        foreach ($rows as $row) {
            $this->assertSame($category->id, $row->fresh()->category_id);
        }
    }

    /**
     * Null is a real answer, not a missing one — "— Uncategorized —" is a choice
     * a reader makes on purpose, which is why the rule is `present` not `required`.
     */
    public function test_it_clears_the_category_when_given_null(): void
    {
        $category = Category::factory()->for($this->user)->create();
        $rows = $this->transactions(2, ['category_id' => $category->id]);

        $this->bulk([
            'action' => 'category',
            'ids' => $rows->pluck('id')->all(),
            'category_id' => null,
        ])->assertOk()->assertJson(['applied' => 2]);

        $this->assertNull($rows->first()->fresh()->category_id);
    }

    public function test_it_renames_the_payee_across_the_selection(): void
    {
        $rows = $this->transactions(3, ['payee' => 'TRADER JOES #412']);

        $this->bulk([
            'action' => 'payee',
            'ids' => $rows->pluck('id')->all(),
            'payee' => "Trader Joe's",
        ])->assertOk()->assertJson(['applied' => 3]);

        foreach ($rows as $row) {
            $this->assertSame("Trader Joe's", $row->fresh()->payee);
        }
    }

    /**
     * The reason a rename cannot be one UPDATE. `fingerprint` is the CSV
     * importer's dedupe key and is maintained in a model `saving()` hook, which
     * a query-builder update never fires — so a mass rename would leave every
     * row hashed against a payee it no longer has, and the damage would only
     * surface on the next import. Mirrors LedgerTest's single-row version.
     */
    public function test_renaming_refreshes_each_rows_fingerprint(): void
    {
        $rows = $this->transactions(2, ['payee' => 'Old Name', 'date' => '2026-03-01', 'amount' => -12.34]);
        $before = $rows->map(fn ($row) => $row->fresh()->fingerprint);

        $this->bulk([
            'action' => 'payee',
            'ids' => $rows->pluck('id')->all(),
            'payee' => 'New Name',
        ])->assertOk();

        foreach ($rows as $index => $row) {
            $fresh = $row->fresh();
            $this->assertNotSame($before[$index], $fresh->fingerprint);
            $this->assertSame(
                Transaction::fingerprintFor('2026-03-01', -12.34, 'New Name'),
                $fresh->fingerprint,
            );
        }
    }

    /** The other half of the hook's decision: an imported row stays frozen. */
    public function test_renaming_leaves_an_imported_rows_fingerprint_alone(): void
    {
        $rows = $this->transactions(2, [
            'payee' => 'Old Name', 'date' => '2026-03-01', 'amount' => -12.34,
            'source' => TransactionSource::Import,
        ]);

        $this->bulk([
            'action' => 'payee',
            'ids' => $rows->pluck('id')->all(),
            'payee' => 'New Name',
        ])->assertOk();

        foreach ($rows as $row) {
            $fresh = $row->fresh();
            $this->assertSame('New Name', $fresh->payee);
            $this->assertSame(Transaction::fingerprintFor('2026-03-01', -12.34, 'Old Name'), $fresh->fingerprint);
        }
    }

    public function test_it_marks_the_selection_cleared_and_uncleared(): void
    {
        $rows = $this->transactions(3);

        $this->bulk(['action' => 'cleared', 'ids' => $rows->pluck('id')->all(), 'cleared' => true])
            ->assertOk()->assertJson(['applied' => 3]);
        $this->assertSame(TransactionStatus::Cleared, $rows->first()->fresh()->status);

        $this->bulk(['action' => 'cleared', 'ids' => $rows->pluck('id')->all(), 'cleared' => false])
            ->assertOk();
        $this->assertSame(TransactionStatus::Uncleared, $rows->first()->fresh()->status);
    }

    /** The module reloads after a batch, so the page that comes back is the header's new figure. */
    public function test_the_header_cleared_balance_follows_a_bulk_clear(): void
    {
        $rows = $this->transactions(3, ['amount' => -20, 'status' => TransactionStatus::Uncleared]);

        foreach ([[true, '$40.00'], [false, '$100.00']] as [$cleared, $figure]) {
            $this->bulk(['action' => 'cleared', 'ids' => $rows->pluck('id')->all(), 'cleared' => $cleared])->assertOk();

            $this->get("/accounts/{$this->account->id}/ledger")
                ->assertOk()
                ->assertSee('<span id="clearedBalance">'.$figure.'</span>', false);
        }
    }

    public function test_it_deletes_the_selection(): void
    {
        $rows = $this->transactions(3);
        $survivor = $this->transactions(1)->first();

        $this->bulk(['action' => 'delete', 'ids' => $rows->pluck('id')->all()])
            ->assertOk()->assertJson(['applied' => 3]);

        $this->assertSame(0, Transaction::whereIn('id', $rows->pluck('id'))->count());
        $this->assertNotNull($survivor->fresh());
    }

    /**
     * A split row's allocations go with it, by database cascade rather than by
     * anything this feature does — worth pinning, since a bulk delete is the
     * first thing that removes many parents at once.
     */
    public function test_deleting_a_split_row_takes_its_allocations(): void
    {
        $transaction = $this->transactions(1)->first();
        TransactionSplit::factory()->create(['transaction_id' => $transaction->id, 'amount' => 5]);

        $this->bulk(['action' => 'delete', 'ids' => [$transaction->id]])->assertOk();

        $this->assertSame(0, TransactionSplit::where('transaction_id', $transaction->id)->count());
    }

    // ------------------------------------------------------------------ skips

    /**
     * Partial application is the normal case and is always named. A transfer's
     * inflow leg sits among a card's purchases, where filing it would write in
     * another ledger, and a split row's own category_id has stopped being the
     * operative fact.
     */
    public function test_categorizing_skips_transfer_inflow_legs_and_split_rows(): void
    {
        $category = Category::factory()->for($this->user)->create();
        $other = Account::factory()->for($this->user)->create();

        $plain = $this->transactions(2);
        $outflow = app(TransferService::class)->create($this->account, $other, ['date' => '2026-03-01', 'amount' => 25]);
        $inflow = $outflow->transferPeer;

        $split = $this->transactions(1)->first();
        TransactionSplit::factory()->create(['transaction_id' => $split->id, 'amount' => 5]);

        // The inflow leg lives in the other account, so ask that ledger.
        $response = $this->bulk([
            'action' => 'category',
            'ids' => [$inflow->id],
            'category_id' => $category->id,
        ], $other)->assertOk();

        $response->assertJson(['applied' => 0, 'skipped' => ['transfer' => 1]]);
        $this->assertNull($inflow->fresh()->category_id);

        // And in this account: two plain rows apply, the split one does not.
        $this->bulk([
            'action' => 'category',
            'ids' => [...$plain->pluck('id')->all(), $split->id],
            'category_id' => $category->id,
        ])->assertOk()->assertJson(['applied' => 2, 'skipped' => ['split' => 1]]);

        $this->assertNull($split->fresh()->category_id);
        $this->assertSame($category->id, $plain->first()->fresh()->category_id);
    }

    /**
     * A transfer's outflow leg is *not* skipped, the thing a too-broad "skip
     * transfers" rule would break, and the category lands by the transfer's own
     * rule rather than on the row that was ticked.
     */
    public function test_categorizing_still_reaches_a_transfer_outflow_leg(): void
    {
        $income = Category::factory()->for($this->user)->create(['cash_flow' => CashFlow::Income]);
        $category = Category::factory()->for($this->user)->create(['cash_flow' => CashFlow::Expense]);
        $other = Account::factory()->for($this->user)->create();
        $outflow = app(TransferService::class)->create($this->account, $other, ['date' => '2026-03-01', 'amount' => 25]);

        $this->bulk([
            'action' => 'category',
            'ids' => [$outflow->id],
            'category_id' => $category->id,
        ])->assertOk()->assertJson(['applied' => 1]);

        $this->assertSame($category->id, $outflow->fresh()->category_id);

        $this->bulk(['action' => 'category', 'ids' => [$outflow->id], 'category_id' => $income->id])->assertOk();
        $this->assertNull($outflow->fresh()->category_id);
        $this->assertSame($income->id, $outflow->transferPeer->fresh()->category_id);
    }

    /** A transfer's name is only where it starts, so a rename reaches it and the next edit keeps it. */
    public function test_renaming_reaches_a_transfer_and_sticks(): void
    {
        $other = Account::factory()->for($this->user)->create();
        $outflow = app(TransferService::class)->create($this->account, $other, ['date' => '2026-03-01', 'amount' => 25]);

        $this->bulk(['action' => 'payee', 'ids' => [$outflow->id], 'payee' => 'Renamed'])
            ->assertOk()->assertJson(['applied' => 1]);
        app(TransferService::class)->update($outflow->fresh(), ['date' => '2026-03-02', 'amount' => 25]);

        $this->assertSame('Renamed', $outflow->fresh()->payee);
    }

    /** A side a bank stated stays, and the sentence claims nothing went with it. */
    public function test_deleting_beside_a_bank_record_takes_only_the_selected_side(): void
    {
        $other = Account::factory()->for($this->user)->create();
        $outflow = app(TransferService::class)->create($this->account, $other, ['date' => '2026-03-01', 'amount' => 25]);
        $peer = $outflow->transferPeer;
        $peer->forceFill(['source' => TransactionSource::Sync])->save();

        $this->bulk(['action' => 'delete', 'ids' => [$outflow->id]])
            ->assertOk()->assertJson(['applied' => 1, 'message' => 'Deleted 1 transaction']);

        $this->assertNull($outflow->fresh());
        $this->assertNull($peer->fresh()->transfer_id);
    }

    public function test_the_message_names_what_was_skipped_and_why(): void
    {
        $category = Category::factory()->for($this->user)->create();
        $plain = $this->transactions(2);
        $split = $this->transactions(1)->first();
        TransactionSplit::factory()->create(['transaction_id' => $split->id, 'amount' => 5]);

        $this->bulk([
            'action' => 'category',
            'ids' => [...$plain->pluck('id')->all(), $split->id],
            'category_id' => $category->id,
        ])->assertOk()->assertJson([
            'message' => 'Categorized 2 transactions · skipped 1 (1 split)',
        ]);
    }

    public function test_a_selection_that_can_take_nothing_says_so_rather_than_claiming_success(): void
    {
        $category = Category::factory()->for($this->user)->create();
        $split = $this->transactions(1)->first();
        TransactionSplit::factory()->create(['transaction_id' => $split->id, 'amount' => 5]);

        $this->bulk([
            'action' => 'category',
            'ids' => [$split->id],
            'category_id' => $category->id,
        ])->assertOk()->assertJson([
            'applied' => 0,
            'message' => 'Nothing to change · skipped 1 (1 split)',
        ]);
    }

    // -------------------------------------------------------------- transfers

    /**
     * Deleting one leg removes the peer, which lives in an account the reader is
     * not looking at — so the sentence says so rather than leaving them to find
     * out.
     */
    public function test_deleting_a_transfer_leg_removes_its_peer_in_the_other_account(): void
    {
        $other = Account::factory()->for($this->user)->create();
        $outflow = app(TransferService::class)->create($this->account, $other, ['date' => '2026-03-01', 'amount' => 25]);
        $peerId = $outflow->transfer_id;

        $this->bulk(['action' => 'delete', 'ids' => [$outflow->id]])
            ->assertOk()
            ->assertJson([
                'applied' => 1,
                'message' => 'Deleted 1 transaction · 1 transfer also removed the matching entry in the other account',
            ]);

        $this->assertNull(Transaction::find($outflow->id));
        $this->assertNull(Transaction::find($peerId));
    }

    /**
     * The `$seen` map. `transfer_id` is nullOnDelete and TransferService takes
     * out both legs, so a selection holding *both* would otherwise come back for
     * a row that is already gone — which is exactly what "select all and delete"
     * produces on a ledger containing an internal transfer.
     */
    public function test_selecting_both_legs_of_a_transfer_deletes_two_rows_without_erroring(): void
    {
        $outflow = app(TransferService::class)->create(
            $this->account,
            Account::factory()->for($this->user)->create(),
            ['date' => '2026-03-01', 'amount' => 25],
        );
        $peer = $outflow->transferPeer;

        // Move the peer into this account so one selection can hold both legs.
        $peer->update(['account_id' => $this->account->id]);

        $this->bulk(['action' => 'delete', 'ids' => [$outflow->id, $peer->id]])
            ->assertOk()
            // Both legs were selected, so nothing disappeared behind the
            // reader's back and the sentence carries no peer note.
            ->assertJson(['applied' => 2, 'message' => 'Deleted 2 transactions']);

        $this->assertNull(Transaction::find($outflow->id));
        $this->assertNull(Transaction::find($peer->id));
    }

    // ---------------------------------------------------------------- scoping

    /**
     * `all` re-runs the page's own filter against this account's own rows. It
     * can only ever narrow — every LedgerFilter clause is a `where` — which is
     * the property that makes the mode safe at all.
     */
    public function test_all_mode_applies_to_every_row_matching_the_filter_and_only_those(): void
    {
        $category = Category::factory()->for($this->user)->create();

        $inRange = $this->transactions(3, ['date' => '2026-03-15', 'payee' => 'Dining Out']);
        $wrongDate = $this->transactions(1, ['date' => '2025-01-01', 'payee' => 'Dining Out'])->first();
        $wrongPayee = $this->transactions(1, ['date' => '2026-03-15', 'payee' => 'Hardware Store'])->first();

        $this->bulk([
            'action' => 'category',
            'all' => true,
            'filter' => ['from' => '2026-03-01', 'to' => '2026-03-31', 'search' => 'Dining'],
            'category_id' => $category->id,
        ])->assertOk()->assertJson(['applied' => 3]);

        foreach ($inRange as $row) {
            $this->assertSame($category->id, $row->fresh()->category_id);
        }
        $this->assertNull($wrongDate->fresh()->category_id);
        $this->assertNull($wrongPayee->fresh()->category_id);
    }

    /**
     * `all` with no filter at all means every row in this account — the
     * "delete a double-imported month, then realize it was the whole account"
     * case. Still bounded by the account, which is the only bound that matters.
     */
    public function test_all_mode_without_a_filter_covers_the_whole_account_but_no_further(): void
    {
        $mine = $this->transactions(3);
        $otherAccount = Account::factory()->for($this->user)->create();
        $elsewhere = Transaction::factory()->for($this->user)->for($otherAccount)->create();

        $this->bulk(['action' => 'delete', 'all' => true])->assertOk()->assertJson(['applied' => 3]);

        $this->assertSame(0, Transaction::whereIn('id', $mine->pluck('id'))->count());
        $this->assertNotNull($elsewhere->fresh());
    }

    public function test_another_users_transaction_is_never_touched(): void
    {
        $category = Category::factory()->for($this->user)->create();
        $intruder = User::factory()->create();
        $theirAccount = Account::factory()->for($intruder)->create();
        $theirs = Transaction::factory()->for($intruder)->for($theirAccount)->create();
        $mine = $this->transactions(1)->first();

        $this->bulk([
            'action' => 'category',
            'ids' => [$mine->id, $theirs->id],
            'category_id' => $category->id,
        ])->assertOk()->assertJson(['applied' => 1]);

        $this->assertNull($theirs->fresh()->category_id);
    }

    public function test_a_transaction_in_another_account_of_mine_is_not_touched(): void
    {
        $category = Category::factory()->for($this->user)->create();
        $otherAccount = Account::factory()->for($this->user)->create();
        $elsewhere = Transaction::factory()->for($this->user)->for($otherAccount)->create();
        $mine = $this->transactions(1)->first();

        $this->bulk([
            'action' => 'category',
            'ids' => [$mine->id, $elsewhere->id],
            'category_id' => $category->id,
        ])->assertOk()->assertJson(['applied' => 1]);

        $this->assertNull($elsewhere->fresh()->category_id);
    }

    /**
     * A filter naming a category that is not this user's narrows to nothing
     * rather than reaching across — the same property, arrived at from the
     * filter side instead of the id side.
     */
    public function test_a_filter_naming_another_users_category_matches_nothing(): void
    {
        $intruder = User::factory()->create();
        $theirCategory = Category::factory()->for($intruder)->create();
        $mine = $this->transactions(2);

        $this->bulk([
            'action' => 'delete',
            'all' => true,
            'filter' => ['category' => $theirCategory->id],
        ])->assertOk()->assertJson(['applied' => 0]);

        $this->assertSame(2, Transaction::whereIn('id', $mine->pluck('id'))->count());
    }

    public function test_a_foreign_category_cannot_be_assigned(): void
    {
        $intruder = User::factory()->create();
        $theirCategory = Category::factory()->for($intruder)->create();
        $mine = $this->transactions(1)->first();

        $this->bulk([
            'action' => 'category',
            'ids' => [$mine->id],
            'category_id' => $theirCategory->id,
        ])->assertStatus(422);
    }

    public function test_another_users_account_is_not_found(): void
    {
        $intruder = User::factory()->create();
        $theirAccount = Account::factory()->for($intruder)->create();

        $this->bulk(['action' => 'delete', 'all' => true], $theirAccount)->assertNotFound();
    }

    // ------------------------------------------------------------- validation

    public function test_an_unknown_action_is_rejected(): void
    {
        $this->bulk(['action' => 'incinerate', 'ids' => [1]])->assertStatus(422);
    }

    public function test_a_selection_is_required(): void
    {
        $this->bulk(['action' => 'delete'])->assertStatus(422);
    }

    /**
     * `all: false` is a malformed request rather than a silent no-op: the caller
     * is stating a mode, not answering a question, so a false here means the
     * client built the body wrong and should hear about it.
     */
    public function test_all_false_is_rejected_rather_than_treated_as_no_selection(): void
    {
        $this->bulk(['action' => 'delete', 'all' => false])->assertStatus(422);
    }

    public function test_each_action_requires_its_own_payload(): void
    {
        $row = $this->transactions(1)->first();

        $this->bulk(['action' => 'category', 'ids' => [$row->id]])->assertStatus(422);
        $this->bulk(['action' => 'payee', 'ids' => [$row->id]])->assertStatus(422);
        $this->bulk(['action' => 'cleared', 'ids' => [$row->id]])->assertStatus(422);
        // Delete needs none.
        $this->bulk(['action' => 'delete', 'ids' => [$row->id]])->assertOk();
    }

    public function test_a_payee_longer_than_the_column_is_rejected(): void
    {
        $row = $this->transactions(1)->first();

        $this->bulk(['action' => 'payee', 'ids' => [$row->id], 'payee' => str_repeat('a', 121)])
            ->assertStatus(422);
    }

    public function test_the_endpoint_is_gone_when_accounts_are_turned_off(): void
    {
        $this->user->settings()->create(['accounts_enabled' => false]);

        $this->bulk(['action' => 'delete', 'all' => true])->assertNotFound();
    }
}
