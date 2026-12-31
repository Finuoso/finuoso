<?php

namespace Tests\Feature;

use App\BankSync\ProviderRegistry;
use App\Enums\BankConnectionStatus;
use App\Enums\RemoteTransactionState;
use App\Enums\TransactionSource;
use App\Guidance\Rules\BankHeldReviewRule;
use App\Models\Account;
use App\Models\BankConnection;
use App\Models\Category;
use App\Models\RemoteAccount;
use App\Models\RemoteTransaction;
use App\Models\Transaction;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakeBankProvider;
use Tests\TestCase;

/**
 * The review page for rows a sync held back: each shown beside the ledger row
 * it resembles, and the three answers — the same one, a different one,
 * dismiss. The held-review rule in docs/bank-sync-rules.md.
 */
class BankReviewTest extends TestCase
{
    use RefreshDatabase;

    private FakeBankProvider $fake;

    private User $user;

    private BankConnection $connection;

    private Account $ledger;

    private RemoteAccount $remote;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::parse('2026-03-20 12:00:00'));
        config()->set('finuoso.bank_sync.enabled', true);
        config()->set('finuoso.bank_sync.provider', 'fake');
        config()->set('finuoso.bank_sync.providers', ['fake' => ['enabled' => true]]);
        $this->fake = new FakeBankProvider;
        $this->fake->account('ACT-1', 'Everyday Checking');
        $this->app->instance(FakeBankProvider::class, $this->fake);
        $this->app->instance(ProviderRegistry::class, new ProviderRegistry($this->app, ['fake' => FakeBankProvider::class]));
        $this->user = $this->signIn();

        $this->connection = new BankConnection(['provider' => 'fake', 'label' => 'Fake Bank', 'status' => BankConnectionStatus::Active]);
        $this->connection->credentials = ['token' => 'tok'];
        $this->connection->forceFill(['user_id' => $this->user->id])->save();
        $this->remote = RemoteAccount::query()->forceCreate([
            'user_id' => $this->user->id, 'bank_connection_id' => $this->connection->id,
            'external_id' => 'ACT-1', 'name' => 'Everyday Checking',
        ]);
        $this->ledger = Account::factory()->for($this->user)->create(['name' => 'Checking', 'active' => true]);
    }

    /** A hand-typed row already in the ledger, then a sync whose row lands two days later for the same amount. */
    private function holdOne(): array
    {
        $typed = $this->ledger->transactions()->create([
            'date' => '2026-03-10', 'payee' => 'Rent (typed)', 'amount' => -900.00, 'source' => TransactionSource::Manual,
        ]);
        $this->fake->posted('T1', 'ACT-1', '2026-03-12', -900.00, 'PROPERTY MGMT LLC');
        $this->fake->posted('T2', 'ACT-1', '2026-03-13', -42.50, 'Corner Grocer');
        $this->post("/bank-connections/{$this->connection->id}/sync");
        $this->put("/remote-accounts/{$this->remote->id}/link", ['account_id' => $this->ledger->id, 'sync_from' => '2026-03-01']);

        $held = RemoteTransaction::query()->where('external_id', 'T1')->firstOrFail();
        $this->assertSame(RemoteTransactionState::Held, $held->state);

        return [$typed, $held];
    }

    public function test_a_held_row_records_the_ledger_row_it_resembled_and_the_page_shows_the_pair(): void
    {
        [$typed, $held] = $this->holdOne();

        $this->assertSame($typed->id, $held->matched_transaction_id);

        $this->get('/bank-review')
            ->assertOk()
            ->assertSee('PROPERTY MGMT LLC')
            ->assertSee('Rent (typed)')
            ->assertSee('The same one')
            ->assertDontSee('Corner Grocer');
        $this->get('/accounts')->assertSee(route('bank-review.index'), false);
        $this->get("/accounts/{$this->ledger->id}/ledger")->assertSee('1 to review');
    }

    /**
     * Three answer buttons side by side cannot wrap, so on a phone they set the
     * table's width and cut both text columns to a word a line. Below sm the rows
     * stack and the buttons wrap across the width (the table-stack rule).
     */
    public function test_the_review_table_stacks_on_a_phone(): void
    {
        $this->holdOne();

        $html = $this->get('/bank-review')->assertOk()->getContent();

        $this->assertStringContainsString('bank-review table-stack', $html);
        $this->assertStringContainsString('class="text-end text-nowrap stack-actions"', $html);
        $this->assertStringContainsString('data-label="Already in the ledger"', $html);
    }

    public function test_the_same_one_pairs_the_ledger_row_with_the_bank_id_and_adds_nothing(): void
    {
        [$typed, $held] = $this->holdOne();
        $before = $this->ledger->transactions()->count();

        $this->post("/bank-review/{$held->id}", ['action' => 'same', 'transaction_id' => $typed->id])
            ->assertRedirect('/bank-review');

        $this->assertSame($before, $this->ledger->transactions()->count());
        $typed->refresh();
        $this->assertSame('T1', $typed->external_id);
        $this->assertSame(TransactionSource::Manual, $typed->source);
        $this->assertSame('Rent (typed)', $typed->payee);
        $held->refresh();
        $this->assertSame(RemoteTransactionState::Written, $held->state);
        $this->assertSame($typed->id, $held->transaction_id);

        // The bank repeats the row on the next sync; it is neither held nor written again.
        $this->travel(7)->hours();
        $this->post("/bank-connections/{$this->connection->id}/sync");
        $this->assertSame($before, $this->ledger->transactions()->count());
        $this->assertSame(0, RemoteTransaction::query()->where('state', RemoteTransactionState::Held)->count());
    }

    public function test_a_different_one_writes_it_as_a_synced_row(): void
    {
        [, $held] = $this->holdOne();

        $this->post("/bank-review/{$held->id}", ['action' => 'add'])->assertRedirect('/bank-review');

        $written = $this->ledger->transactions()->where('external_id', 'T1')->firstOrFail();
        $this->assertSame(TransactionSource::Sync, $written->source);
        $this->assertSame('-900.00', $written->amount);
        $this->assertSame('2026-03-12', $written->date->toDateString());
        $this->assertSame($written->id, $held->refresh()->transaction_id);
        $this->assertSame(RemoteTransactionState::Written, $held->state);
    }

    public function test_dismiss_leaves_it_out_for_good(): void
    {
        [, $held] = $this->holdOne();
        $before = $this->ledger->transactions()->count();

        $this->post("/bank-review/{$held->id}", ['action' => 'dismiss'])->assertRedirect('/bank-review');
        $this->assertSame(RemoteTransactionState::Dismissed, $held->refresh()->state);

        $this->travel(7)->hours();
        $this->post("/bank-connections/{$this->connection->id}/sync");
        $this->assertSame(RemoteTransactionState::Dismissed, $held->refresh()->state);
        $this->assertSame($before, $this->ledger->transactions()->count());
    }

    public function test_a_decided_row_cannot_be_decided_again(): void
    {
        [$typed, $held] = $this->holdOne();
        $this->post("/bank-review/{$held->id}", ['action' => 'dismiss']);

        $this->post("/bank-review/{$held->id}", ['action' => 'add'])->assertSessionHasErrors('bank');
        $this->post("/bank-review/{$held->id}", ['action' => 'same', 'transaction_id' => $typed->id])->assertSessionHasErrors('bank');
        $this->assertNull($this->ledger->transactions()->where('external_id', 'T1')->first());
    }

    public function test_the_same_one_refuses_a_row_that_could_not_be_it(): void
    {
        [, $held] = $this->holdOne();
        $otherAmount = $this->ledger->transactions()->create([
            'date' => '2026-03-11', 'payee' => 'Something else', 'amount' => -12.00, 'source' => TransactionSource::Manual,
        ]);
        $paired = $this->ledger->transactions()->where('external_id', 'T2')->firstOrFail();
        $elsewhere = Account::factory()->for($this->user)->create(['active' => true])->transactions()->create([
            'date' => '2026-03-11', 'payee' => 'Rent', 'amount' => -900.00, 'source' => TransactionSource::Manual,
        ]);

        foreach ([$otherAmount, $paired, $elsewhere] as $wrong) {
            $this->post("/bank-review/{$held->id}", ['action' => 'same', 'transaction_id' => $wrong->id])
                ->assertSessionHasErrors('bank');
        }
        $this->assertSame(RemoteTransactionState::Held, $held->refresh()->state);
        $this->assertNull($otherAmount->refresh()->external_id);
    }

    public function test_another_users_rows_are_out_of_reach(): void
    {
        [$typed, $held] = $this->holdOne();
        $stranger = User::factory()->create();
        $theirs = Account::factory()->for($stranger)->create(['active' => true]);
        $theirRow = Transaction::query()->forceCreate([
            'user_id' => $stranger->id, 'account_id' => $theirs->id, 'date' => '2026-03-11',
            'payee' => 'Rent', 'amount' => -900.00, 'source' => TransactionSource::Manual,
        ]);

        // Their ledger row cannot be named as the match…
        $this->post("/bank-review/{$held->id}", ['action' => 'same', 'transaction_id' => $theirRow->id])->assertNotFound();

        // …and they cannot see or answer this user's held row.
        $this->signIn($stranger);
        $this->get('/bank-review')->assertOk()->assertDontSee('PROPERTY MGMT LLC');
        $this->post("/bank-review/{$held->id}", ['action' => 'dismiss'])->assertNotFound();
        $this->post('/bank-review/bulk', ['account_id' => $this->ledger->id, 'action' => 'dismiss'])->assertNotFound();
        $this->assertSame(RemoteTransactionState::Held, $held->refresh()->state);
        $this->assertNull($typed->refresh()->external_id);
    }

    public function test_a_dismissed_row_is_listed_and_can_be_restored_to_the_review(): void
    {
        [, $held] = $this->holdOne();
        $this->post("/bank-review/{$held->id}", ['action' => 'dismiss'])->assertRedirect('/bank-review');
        $this->assertSame(RemoteTransactionState::Dismissed, $held->refresh()->state);

        // No longer a question, but still on the page, under Dismissed.
        $this->get('/bank-review')->assertOk()
            ->assertSee('Nothing is waiting')
            ->assertSee('PROPERTY MGMT LLC')
            ->assertSee('Restore all');

        // A sync repeating the row leaves the decision alone…
        $this->travel(7)->hours();
        $this->fake->posted('T1', 'ACT-1', '2026-03-12', -900.00, 'PROPERTY MGMT LLC');
        $this->post("/bank-connections/{$this->connection->id}/sync");
        $this->assertSame(RemoteTransactionState::Dismissed, $held->refresh()->state);

        // …and its owner can take it back: Held again, nothing written.
        $before = $this->ledger->transactions()->count();
        $this->post("/bank-review/{$held->id}", ['action' => 'restore'])->assertRedirect('/bank-review');
        $this->assertSame(RemoteTransactionState::Held, $held->refresh()->state);
        $this->assertSame($before, $this->ledger->transactions()->count());
        $this->get('/bank-review')->assertSee('The same one');

        // Restoring a row that is not dismissed is refused.
        $this->post("/bank-review/{$held->id}", ['action' => 'restore'])->assertSessionHasErrors('bank');
        $this->assertSame(RemoteTransactionState::Held, $held->refresh()->state);
    }

    public function test_a_wrong_pairing_is_listed_and_can_be_undone(): void
    {
        [$typed, $held] = $this->holdOne();
        $this->post("/bank-review/{$held->id}", ['action' => 'same', 'transaction_id' => $typed->id]);
        $this->assertSame('T1', $typed->refresh()->external_id);

        // Listed under Paired; a row the sync wrote itself (T2) is not a pairing.
        $this->get('/bank-review')->assertOk()
            ->assertSee('Nothing is waiting')
            ->assertSee('id="bankPaired"', false)
            ->assertSee('PROPERTY MGMT LLC')
            ->assertSee('Unpair')
            ->assertDontSee('Corner Grocer');

        $before = $this->ledger->transactions()->count();
        $this->post("/bank-review/{$held->id}", ['action' => 'unpair'])->assertRedirect('/bank-review');

        // The ledger row gives the id back and is otherwise untouched; the bank row asks again.
        $typed->refresh();
        $this->assertNull($typed->external_id);
        $this->assertSame('Rent (typed)', $typed->payee);
        $held->refresh();
        $this->assertSame(RemoteTransactionState::Held, $held->state);
        $this->assertNull($held->transaction_id);
        $this->assertSame($typed->id, $held->matched_transaction_id);
        $this->assertSame($before, $this->ledger->transactions()->count());
        $this->get('/bank-review')->assertSee('The same one')->assertDontSee('id="bankPaired"', false);

        // A repeat is refused, and a sync leaves the reopened question alone.
        $this->post("/bank-review/{$held->id}", ['action' => 'unpair'])->assertSessionHasErrors('bank');
        $this->travel(7)->hours();
        $this->post("/bank-connections/{$this->connection->id}/sync");
        $this->assertSame(RemoteTransactionState::Held, $held->refresh()->state);

        // Answered the other way this time, it is written as its own row.
        $this->post("/bank-review/{$held->id}", ['action' => 'add'])->assertRedirect('/bank-review');
        $this->assertSame($before + 1, $this->ledger->transactions()->count());
    }

    public function test_only_a_pairing_can_be_unpaired_and_only_by_its_owner(): void
    {
        [$typed, $held] = $this->holdOne();

        // A row the sync wrote itself is a ledger transaction, not a pairing.
        $synced = RemoteTransaction::query()->where('external_id', 'T2')->firstOrFail();
        $this->assertSame(RemoteTransactionState::Written, $synced->state);
        $this->post("/bank-review/{$synced->id}", ['action' => 'unpair'])->assertSessionHasErrors('bank');
        $this->assertSame(RemoteTransactionState::Written, $synced->refresh()->state);

        // A held row is not paired yet.
        $this->post("/bank-review/{$held->id}", ['action' => 'unpair'])->assertSessionHasErrors('bank');

        $this->post("/bank-review/{$held->id}", ['action' => 'same', 'transaction_id' => $typed->id]);
        $this->signIn(User::factory()->create());
        $this->get('/bank-review')->assertOk()->assertDontSee('PROPERTY MGMT LLC');
        $this->post("/bank-review/{$held->id}", ['action' => 'unpair'])->assertNotFound();
        $this->assertSame(RemoteTransactionState::Written, $held->refresh()->state);
        $this->assertSame('T1', $typed->refresh()->external_id);
    }

    public function test_dismiss_all_can_be_taken_back_for_a_ledger_and_only_by_its_owner(): void
    {
        [, $held] = $this->holdOne();
        $this->post('/bank-review/bulk', ['account_id' => $this->ledger->id, 'action' => 'dismiss']);
        $this->assertSame(RemoteTransactionState::Dismissed, $held->refresh()->state);

        $stranger = User::factory()->create();
        $this->signIn($stranger);
        $this->get('/bank-review')->assertOk()->assertDontSee('PROPERTY MGMT LLC');
        $this->post("/bank-review/{$held->id}", ['action' => 'restore'])->assertNotFound();
        $this->post('/bank-review/bulk', ['account_id' => $this->ledger->id, 'action' => 'restore'])->assertNotFound();
        $this->assertSame(RemoteTransactionState::Dismissed, $held->refresh()->state);

        $this->signIn($this->user);
        $this->post('/bank-review/bulk', ['account_id' => $this->ledger->id, 'action' => 'restore'])->assertRedirect('/bank-review');
        $this->assertSame(RemoteTransactionState::Held, $held->refresh()->state);
        // A written row is never swept back with them.
        $this->assertSame(RemoteTransactionState::Written, RemoteTransaction::query()->where('external_id', 'T2')->firstOrFail()->state);
    }

    public function test_one_answer_can_be_given_for_a_whole_ledger(): void
    {
        $this->ledger->transactions()->create(['date' => '2026-03-10', 'payee' => 'A', 'amount' => -10.00, 'source' => TransactionSource::Manual]);
        $this->ledger->transactions()->create(['date' => '2026-03-11', 'payee' => 'B', 'amount' => -20.00, 'source' => TransactionSource::Manual]);
        $this->fake->posted('T1', 'ACT-1', '2026-03-10', -10.00, 'Bank A');
        $this->fake->posted('T2', 'ACT-1', '2026-03-11', -20.00, 'Bank B');
        $this->post("/bank-connections/{$this->connection->id}/sync");
        $this->put("/remote-accounts/{$this->remote->id}/link", ['account_id' => $this->ledger->id, 'sync_from' => '2026-03-01']);
        $this->assertSame(2, RemoteTransaction::query()->where('state', RemoteTransactionState::Held)->count());

        $this->post('/bank-review/bulk', ['account_id' => $this->ledger->id, 'action' => 'add'])->assertRedirect('/bank-review');

        $this->assertSame(4, $this->ledger->transactions()->count());
        $this->assertSame(2, $this->ledger->transactions()->where('source', TransactionSource::Sync)->count());
        $this->assertSame(0, RemoteTransaction::query()->where('state', RemoteTransactionState::Held)->count());
        $this->get('/bank-review')->assertSee('Nothing is waiting');
    }

    public function test_a_row_held_before_matches_were_recorded_still_finds_its_pair(): void
    {
        [$typed, $held] = $this->holdOne();
        $held->forceFill(['matched_transaction_id' => null])->save();

        $this->get('/bank-review')->assertSee('Rent (typed)')->assertSee('name="transaction_id" value="'.$typed->id.'"', false);

        // With the ledger row gone there is nothing to pair, and only two answers remain.
        $typed->delete();
        $this->get('/bank-review')->assertSee('Nothing to pair it with')->assertDontSee('The same one');
    }

    /** The day-range rule, for the page's own two searches: the window's last day is in it. */
    public function test_a_ledger_row_three_days_later_is_still_found(): void
    {
        [$typed, $held] = $this->holdOne();
        $typed->update(['date' => '2026-03-15']);
        $held->forceFill(['matched_transaction_id' => null])->save();

        $this->get('/bank-review')->assertSee('name="transaction_id" value="'.$typed->id.'"', false);

        // Carrying another bank id it cannot be the same one, and is still pointed at.
        $typed->forceFill(['external_id' => 'OTHER'])->save();
        $this->get('/bank-review')->assertSee("highlight={$typed->id}#txn-{$typed->id}", false)->assertDontSee('The same one');
    }

    /**
     * Two identical rows in one sync: the first is written with its own bank
     * id, the second held with no recorded match, and The same one cannot pair
     * it with a row carrying another bank id. The page still points at the
     * twin and links to it in the ledger, so the reader can look before
     * choosing between the two answers left.
     */
    public function test_a_repeat_within_one_sync_points_at_its_twin_in_the_ledger(): void
    {
        $this->fake->posted('T1', 'ACT-1', '2026-03-12', -5.25, 'Corner Coffee');
        $this->fake->posted('T2', 'ACT-1', '2026-03-12', -5.25, 'Corner Coffee');
        $this->post("/bank-connections/{$this->connection->id}/sync");
        $this->put("/remote-accounts/{$this->remote->id}/link", ['account_id' => $this->ledger->id, 'sync_from' => '2026-03-01']);

        $written = RemoteTransaction::query()->where('state', RemoteTransactionState::Written)->sole();
        $held = RemoteTransaction::query()->where('state', RemoteTransactionState::Held)->sole();
        $this->assertNull($held->matched_transaction_id);

        $twin = $written->transaction_id;
        $this->get('/bank-review')
            ->assertOk()
            ->assertSee("/accounts/{$this->ledger->id}/ledger?highlight={$twin}#txn-{$twin}", false)
            ->assertSee('Your bank sent this one too')
            ->assertSee('A different one')
            ->assertDontSee('The same one')
            ->assertDontSee('Nothing to pair it with');
    }

    public function test_it_is_closed_while_bank_sync_or_accounts_are_off(): void
    {
        [, $held] = $this->holdOne();

        config()->set('finuoso.bank_sync.enabled', false);
        $this->get('/bank-review')->assertNotFound();
        $this->post("/bank-review/{$held->id}", ['action' => 'dismiss'])->assertNotFound();
        $this->assertSame(RemoteTransactionState::Held, $held->refresh()->state);
    }

    public function test_waiting_rows_are_nudged(): void
    {
        $rule = new BankHeldReviewRule;
        $this->assertNull($rule->evaluate($this->user));

        $this->holdOne();
        $nudge = $rule->evaluate($this->user);

        $this->assertSame('1 bank transaction is waiting for you', $nudge->title);
        $this->assertStringEndsWith('/bank-review', $nudge->ctaUrl);
    }

    /**
     * The other half of reviewing: rows that were written but have no category.
     * The ledger's filter is the phone's `review=1`, one query for both, and a
     * suggestion is offered beside the picker rather than applied.
     */
    public function test_the_ledger_can_be_narrowed_to_synced_rows_with_no_category(): void
    {
        $groceries = Category::factory()->for($this->user)->create(['name' => 'Groceries']);
        $this->ledger->transactions()->create(['date' => '2026-03-09', 'payee' => 'Typed by hand', 'amount' => -5.00, 'source' => TransactionSource::Manual]);
        $this->fake->posted('T1', 'ACT-1', '2026-03-12', -42.50, 'Corner Grocer');
        $this->fake->posted('T2', 'ACT-1', '2026-03-13', -18.00, 'Hardware Store');
        $this->post("/bank-connections/{$this->connection->id}/sync");
        $this->put("/remote-accounts/{$this->remote->id}/link", ['account_id' => $this->ledger->id, 'sync_from' => '2026-03-01']);
        $grocer = $this->ledger->transactions()->where('external_id', 'T1')->firstOrFail();
        RemoteTransaction::query()->where('external_id', 'T1')->update(['suggested_category_id' => $groceries->id]);

        $this->get("/accounts/{$this->ledger->id}/ledger")
            ->assertOk()
            ->assertSee('2 need a category')
            ->assertSee('Typed by hand');

        $page = $this->get("/accounts/{$this->ledger->id}/ledger?review=1")->assertOk();
        $page->assertSee('Corner Grocer')->assertSee('Hardware Store')->assertDontSee('Typed by hand')
            ->assertSee('From the bank, no category yet')
            // Offered from the banner's review, not from a button on the row
            // (LedgerSuggestionTest has the review itself).
            ->assertSee('a category suggestion for')
            ->assertDontSee('suggest-category', false);

        // Nothing was applied by offering it.
        $this->assertNull($grocer->refresh()->category_id);

        // Categorizing a row takes it out of the queue, and bulk edit can take the rest.
        $this->putJson("/transactions/{$grocer->id}/category", ['category_id' => $groceries->id])->assertOk();
        $this->get("/accounts/{$this->ledger->id}/ledger?review=1")->assertDontSee('Corner Grocer')->assertSee('Hardware Store');
        $this->postJson("/accounts/{$this->ledger->id}/transactions/bulk", [
            'action' => 'category', 'category_id' => $groceries->id, 'all' => true, 'filter' => ['review' => '1'],
        ])->assertOk();
        $this->assertSame(0, $this->ledger->transactions()->needsCategory()->count());
        $this->assertNull($this->ledger->transactions()->where('payee', 'Typed by hand')->value('category_id'));
    }
}
