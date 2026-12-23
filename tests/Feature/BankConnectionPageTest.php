<?php

namespace Tests\Feature;

use App\BankSync\BankConnector;
use App\BankSync\BankConsentTerms;
use App\BankSync\BankSyncer;
use App\BankSync\ConnectFlow;
use App\BankSync\ConnectionsPanel;
use App\BankSync\ConnectKind;
use App\BankSync\Exceptions\ProviderAuthFailed;
use App\BankSync\Exceptions\ProviderPaymentRequired;
use App\BankSync\ProviderAccount;
use App\BankSync\ProviderRegistry;
use App\Enums\BankConnectionStatus;
use App\Enums\TransactionSource;
use App\Guidance\Rules\BankConnectionAttentionRule;
use App\Jobs\SyncBankConnection;
use App\Models\Account;
use App\Models\BankConnection;
use App\Models\RemoteAccount;
use App\Models\Transaction;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FakeBankProvider;
use Tests\TestCase;

/**
 * The Accounts page's Bank connections card and the endpoints behind it: the
 * console's lifecycle over the same BankConnector, gated by both switches.
 */
class BankConnectionPageTest extends TestCase
{
    use RefreshDatabase;

    private FakeBankProvider $fake;

    private User $user;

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
    }

    /**
     * Posts as the connect modal does, agreement ticked: the consent rule has
     * its own tests (BankConsentTest), and every other test here is about what
     * happens after it.
     */
    private function modalPost(string $uri, array $data, string $method = 'POST')
    {
        return $this->withHeaders(['X-Modal-Form' => '1'])->json($method, $uri, $data + ['consent' => BankConsentTerms::VERSION]);
    }

    private function connection(BankConnectionStatus $status = BankConnectionStatus::Active): BankConnection
    {
        $connection = new BankConnection(['provider' => 'fake', 'label' => 'Fake Bank', 'status' => $status]);
        $connection->credentials = ['token' => 'tok'];
        $connection->forceFill(['user_id' => $this->user->id])->save();
        RemoteAccount::query()->forceCreate([
            'user_id' => $this->user->id, 'bank_connection_id' => $connection->id,
            'external_id' => 'ACT-1', 'name' => 'Everyday Checking',
        ]);

        return $connection;
    }

    public function test_the_card_and_its_routes_are_absent_while_bank_sync_is_off(): void
    {
        config()->set('finuoso.bank_sync.enabled', false);
        $connection = $this->connection();

        $this->get('/accounts')->assertOk()->assertDontSee('Bank connections');
        $this->post('/bank-connections', ['provider' => 'fake', 'setup_token' => 'x'])->assertNotFound();
        $this->post("/bank-connections/{$connection->id}/sync")->assertNotFound();
    }

    public function test_the_card_offers_the_offered_providers_paste_flow(): void
    {
        $this->get('/accounts')
            ->assertOk()
            ->assertSee('Bank connections')
            ->assertSee('Connect a bank')
            ->assertSee('data-field="setup_token"', false)
            ->assertSee('data-allow-digits', false)
            // data-help is the help-link hook; a URL there fetched /help/https…
            // on every click, which a browser drive caught.
            ->assertSee('data-help="bank-sync"', false)
            ->assertDontSee('data-help="https', false);
    }

    /** The provider's own steps reach the Connect trigger, and its repair steps the Reconnect one. */
    public function test_the_connect_modal_is_given_the_providers_steps(): void
    {
        $this->fake->flow = ConnectFlow::paste(
            'Setup token', 'https://bridge.example.test/create',
            steps: ['Make an account there.', 'Paste the token here.'],
            repairSteps: ['Make a new token.'],
            helpLabel: 'Open the bridge',
        );
        $this->connection(BankConnectionStatus::NeedsAttention);

        $html = $this->get('/accounts')->assertOk()->getContent();

        $this->assertStringContainsString('data-steps="'.e(json_encode(['Make an account there.', 'Paste the token here.'])).'"', $html);
        $this->assertStringContainsString('data-steps="'.e(json_encode(['Make a new token.'])).'"', $html);
        $this->assertStringContainsString('data-help-label="Open the bridge"', $html);
        $this->assertStringContainsString('id="bankConnectSteps"', $html);
    }

    /** Nothing converts, so a feed in another currency says so on its row and when it is linked. */
    public function test_a_feed_in_another_currency_is_flagged_rather_than_written_silently(): void
    {
        $connection = $this->connection();
        $connection->forceFill(['last_synced_at' => now()])->save();
        $remote = RemoteAccount::query()->sole();
        $ledger = Account::factory()->for($this->user)->create(['name' => 'Checking', 'active' => true]);

        $remote->forceFill(['currency' => 'USD'])->save();
        $this->assertStringNotContainsString('data-feed-currency', $this->get('/accounts')->assertOk()->getContent());

        $remote->forceFill(['currency' => 'EUR'])->save();
        $this->get('/accounts')->assertSee('data-feed-currency', false)->assertSee('reports this account in EUR');

        $this->put("/remote-accounts/{$remote->id}/link", ['account_id' => $ledger->id, 'sync_from' => '2026-03-01'])
            ->assertRedirect('/accounts')
            ->assertSessionHas('status', fn (string $status) => str_contains($status, 'reports this account in EUR')
                && str_contains($status, 'does not convert'));
    }

    /** What the provider says about one account is stored on its feed, shown there, and cleared by a clean report. */
    public function test_a_warning_about_one_account_is_shown_on_its_feed(): void
    {
        $connection = $this->connection();
        $this->fake->accounts = [new ProviderAccount('ACT-1', 'Everyday Checking', 'Fake Bank', 'USD', 10.0, 10.0, CarbonImmutable::now(), 'Sign in to that bank again.')];

        $this->post("/bank-connections/{$connection->id}/sync");
        $this->assertSame('Sign in to that bank again.', RemoteAccount::query()->where('external_id', 'ACT-1')->value('last_warning'));
        $this->get('/accounts')->assertSee('Sign in to that bank again.');

        $this->fake->accounts = [new ProviderAccount('ACT-1', 'Everyday Checking', 'Fake Bank', 'USD', 10.0, 10.0, CarbonImmutable::now())];
        $this->travel(7)->hours();
        $this->post("/bank-connections/{$connection->id}/sync");
        $this->assertNull(RemoteAccount::query()->where('external_id', 'ACT-1')->value('last_warning'));
    }

    public function test_connecting_claims_the_token_and_lists_the_reported_accounts(): void
    {
        $this->modalPost('/bank-connections', ['provider' => 'fake', 'setup_token' => ' good-token '])
            ->assertOk()->assertJson(['redirect' => url('/accounts')]);

        $connection = BankConnection::query()->sole();
        $this->assertSame(['token' => 'good-token'], $connection->credentials);
        $this->assertSame($this->user->id, $connection->user_id);

        $this->get('/accounts')->assertSee('Everyday Checking')->assertSee('Not synced yet');
    }

    public function test_a_refused_token_lands_on_the_token_field(): void
    {
        $this->modalPost('/bank-connections', ['provider' => 'fake', 'setup_token' => 'bad'])
            ->assertUnprocessable()->assertJsonValidationErrors(['setup_token']);

        $this->assertSame(0, BankConnection::query()->count());
    }

    public function test_connect_attempts_are_limited_per_user(): void
    {
        config()->set('finuoso.bank_sync.connect_per_hour', 2);

        // Refused tokens still spend the budget: each one asked the provider.
        $this->modalPost('/bank-connections', ['provider' => 'fake', 'setup_token' => 'bad'])->assertUnprocessable();
        $this->modalPost('/bank-connections', ['provider' => 'fake', 'setup_token' => 'bad'])->assertUnprocessable();

        $this->modalPost('/bank-connections', ['provider' => 'fake', 'setup_token' => 'good'])
            ->assertStatus(429)->assertJsonPath('message', 'Too many connection attempts. Wait a while before trying again.');
        $this->assertSame(0, BankConnection::query()->count());

        // Reconnect shares the budget, and a plain form post is sent back to the page.
        $connection = $this->connection(BankConnectionStatus::NeedsAttention);
        $this->put("/bank-connections/{$connection->id}", ['setup_token' => 'fresh'])
            ->assertRedirect('/accounts')->assertSessionHasErrors('bank');
    }

    public function test_a_billing_lapse_after_the_claim_keeps_the_connection_and_shows_on_the_card(): void
    {
        $this->fake->failWith = new ProviderPaymentRequired('SimpleFIN says the Bridge subscription needs payment.');

        $this->modalPost('/bank-connections', ['provider' => 'fake', 'setup_token' => 'good-token'])
            ->assertOk()->assertJson(['redirect' => url('/accounts')]);

        $connection = BankConnection::query()->sole();
        $this->assertSame(['token' => 'good-token'], $connection->credentials);
        $this->assertSame(BankConnectionStatus::Active, $connection->status);
        $this->assertSame('SimpleFIN says the Bridge subscription needs payment.', $connection->last_error);

        $this->get('/accounts')->assertSee('the Bridge subscription needs payment')->assertSee('Sync now');
    }

    public function test_a_credential_refused_after_the_claim_needs_attention_without_blocking_the_modal(): void
    {
        $this->fake->failWith = new ProviderAuthFailed('Refused.');

        $this->modalPost('/bank-connections', ['provider' => 'fake', 'setup_token' => 'good-token'])->assertOk();

        $this->assertSame(BankConnectionStatus::NeedsAttention, BankConnection::query()->sole()->status);
    }

    public function test_a_failed_sync_is_alerted_once_at_the_top_and_not_again_inside_the_card(): void
    {
        $connection = $this->connection();
        $this->fake->failWith = new ProviderPaymentRequired('The Bridge subscription needs payment.');

        $html = $this->followingRedirects()->post("/bank-connections/{$connection->id}/sync")->assertOk()->getContent();

        // Shown, that is: a layout dialog may carry an empty one of its own, hidden.
        $this->assertSame(1, preg_match_all('/class="alert alert-danger(?![^"]*\bd-none\b)/', $html));
        $this->assertSame(2, substr_count($html, 'The Bridge subscription needs payment.'));
    }

    public function test_a_form_rendered_before_a_pivot_is_refused(): void
    {
        $this->modalPost('/bank-connections', ['provider' => 'simplefin', 'setup_token' => 'good'])
            ->assertUnprocessable()->assertJsonValidationErrors(['setup_token']);

        $this->assertSame([], $this->fake->claims);
    }

    public function test_reconnect_repairs_a_connection_in_place(): void
    {
        $connection = $this->connection(BankConnectionStatus::NeedsAttention);
        $this->get('/accounts')->assertSee('Needs attention')->assertSee('Reconnect');

        $this->modalPost("/bank-connections/{$connection->id}", ['setup_token' => 'fresh'], 'PUT')->assertOk();

        $this->assertSame(BankConnectionStatus::Active, $connection->fresh()->status);
        $this->assertSame(['token' => 'fresh'], $connection->fresh()->credentials);
    }

    /**
     * A first sync is several chunks, and each provider request may take 30
     * seconds, which outlasted nginx's 60 and showed a 504 over a sync that
     * went on to finish. Past its budget the inline fetch stops before the
     * next chunk, writes nothing, and the queue takes the whole sync over.
     */
    public function test_a_slow_first_fetch_carries_on_in_the_background_rather_than_timing_out(): void
    {
        Queue::fake();
        $connection = $this->connection();
        $ledger = Account::factory()->for($this->user)->create(['name' => 'Checking', 'active' => true]);
        $remote = RemoteAccount::query()->sole();
        $this->fake->posted('T1', 'ACT-1', '2026-03-19', -42.10, 'Corner Grocer');
        $this->fake->onFetch = fn () => $this->travel(25)->seconds();

        $this->put("/remote-accounts/{$remote->id}/link", ['account_id' => $ledger->id, 'sync_from' => '2026-01-01'])
            ->assertRedirect('/accounts')
            ->assertSessionHas('status', fn (string $status) => str_contains($status, "The bank's history is still being fetched."));

        // One chunk asked, then stopped short of the next: nothing written, nothing recorded.
        $this->assertCount(1, $this->fake->fetches);
        $this->assertSame(0, Transaction::query()->count());
        $this->assertNull($connection->fresh()->last_synced_at);
        $this->assertNull($connection->fresh()->last_error);
        Queue::assertPushed(SyncBankConnection::class, fn (SyncBankConnection $job) => $job->bankConnection->is($connection));

        // Sync now on a slow provider is handed over the same way.
        Queue::fake();
        $this->post("/bank-connections/{$connection->id}/sync")
            ->assertRedirect('/accounts')
            ->assertSessionHas('status', fn (string $status) => str_contains($status, 'carries on in the background'));
        Queue::assertPushed(SyncBankConnection::class);

        // The job has no budget, and finishes what the request could not.
        $this->fake->fetches = [];
        (new SyncBankConnection($connection->fresh()))->handle(app(BankSyncer::class));
        $this->assertGreaterThan(1, count($this->fake->fetches));
        $this->assertSame(1, Transaction::query()->count());
    }

    public function test_a_routine_sync_now_is_one_chunk_and_never_reaches_the_budget(): void
    {
        Queue::fake();
        $connection = $this->connection();
        $connection->forceFill(['last_synced_at' => now()->subDay(), 'fetched_from' => '2025-12-20'])->save();
        $this->fake->onFetch = fn () => $this->travel(40)->seconds();

        $this->post("/bank-connections/{$connection->id}/sync")
            ->assertRedirect('/accounts')
            ->assertSessionHas('status', fn (string $status) => str_starts_with($status, 'Synced '));
        $this->assertCount(1, $this->fake->fetches);
        Queue::assertNothingPushed();
    }

    public function test_linking_a_ledger_fetches_and_writes_without_a_sync_now_press(): void
    {
        $connection = $this->connection();
        $ledger = Account::factory()->for($this->user)->create(['name' => 'Checking', 'active' => true]);
        $remote = RemoteAccount::query()->sole();
        $this->fake->posted('T1', 'ACT-1', '2026-03-19', -42.10, 'Corner Grocer');

        // A connection that has never synced fetches on its first link: no
        // Sync now press stands between linking and seeing transactions.
        $this->put("/remote-accounts/{$remote->id}/link", ['account_id' => $ledger->id, 'sync_from' => '2026-03-01'])
            ->assertRedirect('/accounts')
            ->assertSessionHas('status', fn (string $status) => str_contains($status, "Fetched the bank's history: 1 transaction written."));
        $this->assertSame($ledger->id, $remote->fresh()->account_id);
        $this->assertSame(TransactionSource::Sync, Transaction::query()->sole()->source);
        $this->assertNotNull($connection->fresh()->last_synced_at);

        // Sync now then waits out the provider's interval like any other press.
        $this->post("/bank-connections/{$connection->id}/sync")->assertSessionHasErrors('bank');

        $this->get("/accounts/{$ledger->id}/ledger")->assertSee('Synced from');
    }

    public function test_a_fresh_connection_links_every_account_in_one_save_and_syncs(): void
    {
        $connection = $this->connection();
        $this->fake->account('ACT-2', 'Rainy Day');
        $second = RemoteAccount::query()->forceCreate([
            'user_id' => $this->user->id, 'bank_connection_id' => $connection->id,
            'external_id' => 'ACT-2', 'name' => 'Rainy Day',
        ]);
        $first = RemoteAccount::query()->where('external_id', 'ACT-1')->sole();
        $ledger = Account::factory()->for($this->user)->create(['name' => 'everyday checking', 'active' => true]);
        $this->fake->posted('T1', 'ACT-2', '2026-03-19', 25.00, 'Interest');

        // The form picks the ledger of the same name and leaves the other unanswered,
        // since this user already keeps ledgers of their own.
        $this->get('/accounts')->assertOk()
            ->assertSee('Choose a ledger for each account.')
            ->assertSee('name="links['.$first->id.']"', false)
            ->assertSee('<option value="'.$ledger->id.'" selected>', false);

        $this->put("/bank-connections/{$connection->id}/links", ['links' => [$first->id => (string) $ledger->id, $second->id => 'new']])
            ->assertRedirect('/accounts')
            ->assertSessionHas('status', fn (string $status) => str_contains($status, 'Linked 2 bank accounts.') && str_contains($status, "Fetched the bank's history"));

        $this->assertSame($ledger->id, $first->fresh()->account_id);
        $made = Account::query()->whereKey($second->fresh()->account_id)->sole();
        $this->assertSame($this->user->id, $made->user_id);
        $this->assertSame('Interest', Transaction::query()->where('account_id', $made->id)->sole()->payee);

        // Once anything is linked the form is gone; each row is where a feed changes.
        $this->get('/accounts')->assertDontSee('Choose a ledger for each account.');
    }

    public function test_one_save_linking_refuses_a_shared_ledger_and_anothers_rows(): void
    {
        $connection = $this->connection();
        $second = RemoteAccount::query()->forceCreate([
            'user_id' => $this->user->id, 'bank_connection_id' => $connection->id,
            'external_id' => 'ACT-2', 'name' => 'Rainy Day',
        ]);
        $first = RemoteAccount::query()->where('external_id', 'ACT-1')->sole();
        $ledger = Account::factory()->for($this->user)->create(['active' => true]);

        $this->put("/bank-connections/{$connection->id}/links", ['links' => [$first->id => (string) $ledger->id, $second->id => (string) $ledger->id]])
            ->assertSessionHasErrors('bank');
        $this->put("/bank-connections/{$connection->id}/links", ['links' => [$first->id => '', $second->id => '']])
            ->assertSessionHasErrors('bank');

        // Another user's ledger is not found, and another user cannot post here at all.
        $stranger = User::factory()->create();
        $theirs = Account::factory()->for($stranger)->create(['active' => true]);
        $this->put("/bank-connections/{$connection->id}/links", ['links' => [$first->id => (string) $theirs->id]])->assertNotFound();
        $this->signIn($stranger);
        $this->put("/bank-connections/{$connection->id}/links", ['links' => [$first->id => 'new']])->assertNotFound();

        $this->assertSame(0, RemoteAccount::query()->whereNotNull('account_id')->count());
    }

    public function test_linking_writes_the_rows_already_staged_without_asking_the_provider_again(): void
    {
        $connection = $this->connection();
        $ledger = Account::factory()->for($this->user)->create(['name' => 'Checking', 'active' => true]);
        $this->fake->posted('T1', 'ACT-1', '2026-03-19', -42.10, 'Corner Grocer');

        // Synced before any ledger is chosen: the row waits in staging.
        $this->post("/bank-connections/{$connection->id}/sync")->assertRedirect('/accounts');
        $this->assertSame(0, Transaction::query()->count());
        $remote = RemoteAccount::query()->sole();
        $fetches = count($this->fake->fetches);

        $this->put("/remote-accounts/{$remote->id}/link", ['account_id' => $ledger->id, 'sync_from' => '2026-03-01'])
            ->assertSessionHas('status', fn ($m) => str_contains($m, '1 transaction written'));

        $this->assertSame(1, Transaction::query()->count());
        $this->assertCount($fetches, $this->fake->fetches);

        // ...and the button is still inside the provider's interval.
        $this->post("/bank-connections/{$connection->id}/sync")->assertSessionHasErrors('bank');
    }

    public function test_a_new_ledger_can_be_made_from_the_bank_account_and_opens_at_the_banks_balance(): void
    {
        $connection = $this->connection();
        $this->fake->posted('T1', 'ACT-1', '2026-03-19', -42.10, 'Corner Grocer');
        $this->post("/bank-connections/{$connection->id}/sync");
        $remote = RemoteAccount::query()->sole();
        $this->get('/accounts')->assertSee('Create a new ledger for this account')->assertSee('Import from');

        $this->put("/remote-accounts/{$remote->id}/link", ['account_id' => 'new', 'sync_from' => '2026-03-01'])
            ->assertRedirect('/accounts')
            ->assertSessionHas('status', fn ($m) => str_contains($m, 'Created Everyday Checking.') && str_contains($m, '1 transaction written'));

        $ledger = Account::query()->where('name', 'Everyday Checking')->sole();
        $this->assertSame($this->user->id, $ledger->user_id);
        $this->assertSame('Fake Bank', $ledger->institution);
        // Opened at the bank's 1000 on the day it was read, then the history
        // landed inside it (the opening-balance rule): the opening moves back
        // to the end of the day before the feed's first day.
        $this->assertSame('1042.10', $ledger->starting_balance);
        $this->assertSame('2026-02-28', $ledger->started_on->toDateString());
        $this->assertSame(1000.0, $ledger->currentBalance());
        $this->assertSame($ledger->id, $remote->fresh()->account_id);
        $this->assertSame(1, Transaction::query()->where('account_id', $ledger->id)->count());
    }

    public function test_import_from_states_the_default_and_offers_only_what_the_bank_has_sent(): void
    {
        $connection = $this->connection();
        $ledger = Account::factory()->for($this->user)->create(['name' => 'Checking', 'active' => true]);
        $this->fake->posted('T1', 'ACT-1', '2026-03-10', -10.00, 'Older');
        $this->fake->posted('T2', 'ACT-1', '2026-03-19', -42.10, 'Corner Grocer');
        $this->post("/bank-connections/{$connection->id}/sync");
        $remote = RemoteAccount::query()->sole();

        $start = app(ConnectionsPanel::class)->for($this->user)['starts'][$remote->id];
        // The first sync asked for the provider's whole 90 days.
        $this->assertSame('2025-12-21', $start['floor']);

        // An existing ledger holding nothing from the bank's oldest day on is
        // suggested everything, and asked rather than told; nothing older is offered.
        $existing = $start['choices'][$ledger->id];
        $this->assertSame('Dec 21, 2025: everything the bank has sent. Nothing in this ledger is dated from then on, so nothing is repeated. 2 received transactions will be written.', $existing['default']['readout']);
        $this->assertSame(['Everything available, from Dec 21, 2025', 'Only new transactions, from today'], array_column($existing['options'], 'label'));
        $this->assertSame(['', '2026-03-20'], array_column($existing['options'], 'value'));
        $this->assertTrue($existing['ask']);

        // A ledger made from the account takes everything, posts nothing for it,
        // and is only told: nothing is in it to repeat.
        $new = $start['choices']['new'];
        $this->assertSame('Dec 21, 2025: everything the bank has sent. 2 received transactions will be written.', $new['default']['readout']);
        $this->assertSame(['', '2026-03-20'], array_column($new['options'], 'value'));
        $this->assertFalse($new['ask']);

        $this->assertSame(['default' => [], 'options' => [], 'ask' => false], $start['choices']['none']);

        // Unlinked: there for the templates, hidden until a ledger is picked.
        $page = $this->get('/accounts')
            ->assertSee('data-start-for="'.$ledger->id.'"', false)
            ->assertSee('min="2025-12-21"', false)
            ->assertDontSee('Start from');
        $this->assertMatchesRegularExpression('/data-bank-start\s+hidden/', $page->getContent());
        // Unlinked: the picker is open, since picking a ledger is the point.
        $this->assertMatchesRegularExpression('/class="bank-link-form\s+is-editing/', $page->getContent());
        $page->assertDontSee('data-link-edit-open', false);
    }

    public function test_import_from_into_a_ledger_with_its_own_history_suggests_where_it_leaves_off_and_counts_the_overlap(): void
    {
        $connection = $this->connection();
        $ledger = Account::factory()->for($this->user)->create(['name' => 'Checking', 'active' => true]);
        foreach (['2025-06-01' => TransactionSource::Import, '2026-02-01' => TransactionSource::Import, '2026-03-05' => TransactionSource::Manual] as $date => $source) {
            Transaction::factory()->create(['account_id' => $ledger->id, 'user_id' => $this->user->id, 'date' => $date, 'source' => $source]);
        }
        $this->fake->posted('T1', 'ACT-1', '2026-03-10', -10.00, 'Older');
        $this->fake->posted('T2', 'ACT-1', '2026-03-19', -42.10, 'Corner Grocer');
        $this->post("/bank-connections/{$connection->id}/sync");
        $remote = RemoteAccount::query()->sole();

        $existing = app(ConnectionsPanel::class)->for($this->user)['starts'][$remote->id]['choices'][$ledger->id];
        $this->assertTrue($existing['ask']);
        $this->assertSame("Mar 3, 2026, where this ledger's own transactions leave off. 2 received transactions will be written. 1 transaction already in this ledger is dated from then on; where the bank sends the same one, it is held for you to review rather than added twice.", $existing['default']['readout']);
        $this->assertSame(['Everything available, from Dec 21, 2025', "Where this ledger's own transactions leave off, Mar 3, 2026", 'Only new transactions, from today'], array_column($existing['options'], 'label'));
        $this->assertSame(['2025-12-21', '', '2026-03-20'], array_column($existing['options'], 'value'));
        // Reaching back for everything says how much of the ledger it overlaps.
        $this->assertStringContainsString('2 transactions already in this ledger are dated from then on', $existing['options'][0]['readout']);
        $this->assertStringNotContainsString('already in this ledger', $existing['options'][2]['readout']);

        // Asked, so drawn open with the suggestion marked and no Change link.
        $template = $this->templateFor($this->get('/accounts')->getContent(), (string) $ledger->id);
        $this->assertStringContainsString('(suggested)', $template);
        $this->assertStringNotContainsString('data-start-change', $template);
        $this->assertDoesNotMatchRegularExpression('/data-start-options\s+hidden/', $template);

        // Posting nothing applies the suggestion.
        $this->put("/remote-accounts/{$remote->id}/link", ['account_id' => $ledger->id])->assertRedirect('/accounts');
        $this->assertSame('2026-03-03', $remote->fresh()->sync_from->toDateString());
    }

    public function test_the_one_save_form_asks_where_each_existing_ledger_starts_and_honours_the_answer(): void
    {
        $connection = $this->connection();
        $second = RemoteAccount::query()->forceCreate([
            'user_id' => $this->user->id, 'bank_connection_id' => $connection->id,
            'external_id' => 'ACT-2', 'name' => 'Rainy Day',
        ]);
        $first = RemoteAccount::query()->where('external_id', 'ACT-1')->sole();
        $checking = Account::factory()->for($this->user)->create(['name' => 'Everyday Checking', 'active' => true]);
        $savings = Account::factory()->for($this->user)->create(['name' => 'Rainy Day', 'active' => true]);
        Transaction::factory()->create(['account_id' => $checking->id, 'user_id' => $this->user->id, 'date' => '2026-03-05', 'source' => TransactionSource::Import]);

        $this->get('/accounts')->assertOk()
            ->assertDontSee('A ledger you already have starts today')
            ->assertSee('name="starts['.$first->id.']"', false)
            ->assertSee('data-setup-row', false);

        // One row answered, one left to the suggestion.
        $this->put("/bank-connections/{$connection->id}/links", [
            'links' => [$first->id => (string) $checking->id, $second->id => (string) $savings->id],
            'starts' => [$first->id => '2026-01-15', $second->id => ''],
        ])->assertRedirect('/accounts')->assertSessionHasNoErrors();

        $this->assertSame('2026-01-15', $first->fresh()->sync_from->toDateString());
        // An empty ledger takes everything the bank has sent.
        $this->assertSame('2025-12-21', $second->fresh()->sync_from->toDateString());
    }

    public function test_the_one_save_form_refuses_a_start_older_than_anything_received(): void
    {
        $connection = $this->connection();
        $second = RemoteAccount::query()->forceCreate([
            'user_id' => $this->user->id, 'bank_connection_id' => $connection->id,
            'external_id' => 'ACT-2', 'name' => 'Rainy Day',
        ]);
        $first = RemoteAccount::query()->where('external_id', 'ACT-1')->sole();
        $ledger = Account::factory()->for($this->user)->create(['active' => true]);

        $this->put("/bank-connections/{$connection->id}/links", [
            'links' => [$first->id => (string) $ledger->id, $second->id => ''],
            'starts' => [$first->id => '2025-01-01'],
        ])->assertSessionHasErrors('starts.'.$first->id);
        $this->assertNull($first->fresh()->account_id);
    }

    /** The `<template>` holding one ledger choice's Import from, as rendered. */
    private function templateFor(string $html, string $key): string
    {
        $this->assertSame(1, preg_match('/<template data-start-for="'.preg_quote($key, '/').'">(.*?)<\/template>/s', $html, $m));

        return $m[1];
    }

    public function test_import_from_offers_nothing_where_a_ledgers_last_feed_left_off(): void
    {
        $connection = $this->connection();
        $ledger = Account::factory()->for($this->user)->create(['name' => 'Checking', 'active' => true]);
        $other = Account::factory()->for($this->user)->create(['name' => 'Savings', 'active' => true]);
        Transaction::factory()->create(['account_id' => $other->id, 'user_id' => $this->user->id, 'date' => '2026-03-15', 'source' => TransactionSource::Sync]);
        $this->fake->posted('T1', 'ACT-1', '2026-03-02', -10.00, 'Older');
        $this->post("/bank-connections/{$connection->id}/sync");
        $remote = RemoteAccount::query()->sole();
        $remote->forceFill(['account_id' => $ledger->id, 'sync_from' => '2026-03-01'])->save();

        $choices = app(ConnectionsPanel::class)->for($this->user)['starts'][$remote->id]['choices'];

        // Any other date either repeats the last feed's rows or loses days.
        $handover = app(BankConnector::class)->handoverFrom($other);
        $this->assertSame($handover->format('M j, Y').", where this ledger's last bank feed left off.", $choices[$other->id]['default']['readout']);
        $this->assertSame([], $choices[$other->id]['options']);

        // The ledger it already feeds: reaching further back is the choice, not later.
        $this->assertSame('Mar 1, 2026, where this feed starts now. 1 received transaction will be written.', $choices[$ledger->id]['default']['readout']);
        $this->assertSame(['Everything available, from Dec 21, 2025', 'Current start, Mar 1, 2026'], array_column($choices[$ledger->id]['options'], 'label'));

        // Still rendered for the editor, which CSS shows only while editing.
        $page = $this->get('/accounts')->assertSee('Import from')->assertSee('Mar 1, 2026, where this feed starts now.');
        $this->assertDoesNotMatchRegularExpression('/data-bank-start\s+hidden/', $page->getContent());
        // Linked: the ledger is stated, bare, and the picker waits behind Change.
        $this->assertMatchesRegularExpression('/data-link-summary>\s*Checking\s*<button/', $page->getContent());
        $page->assertDontSee('Feeds</span>', false);
        $this->assertDoesNotMatchRegularExpression('/class="bank-link-form\s+is-editing/', $page->getContent());
    }

    public function test_the_card_stays_collapsed_until_something_is_waiting(): void
    {
        $open = '/id="bankConnectionsBody"/';
        $isOpen = fn () => str_contains($this->get('/accounts')->getContent(), 'card-body collapse show" id="bankConnectionsBody"');

        // No connection yet: the header's Connect button is the whole offer.
        $this->assertMatchesRegularExpression($open, $this->get('/accounts')->getContent());
        $this->assertFalse($isOpen());

        // A bank account no ledger takes is waiting for its owner.
        $connection = $this->connection();
        $remote = RemoteAccount::query()->sole();
        $this->assertTrue($isOpen());

        // Linked and healthy: nothing to do here.
        $ledger = Account::factory()->for($this->user)->create(['name' => 'Checking', 'active' => true]);
        $remote->forceFill(['account_id' => $ledger->id])->save();
        $this->assertFalse($isOpen());

        // A failing connection opens it again.
        $connection->forceFill(['last_error' => 'The bank refused the request.'])->save();
        $this->assertTrue($isOpen());
        $connection->forceFill(['last_error' => null, 'status' => BankConnectionStatus::NeedsAttention])->save();
        $this->assertTrue($isOpen());
    }

    public function test_each_feed_states_its_status_and_how_fresh_the_banks_data_is(): void
    {
        $connection = $this->connection();
        $remote = RemoteAccount::query()->sole();

        $page = $this->get('/accounts')->assertSee('Linked account')->assertSee('Not linked')->assertSee('No data from the bank yet');
        // The bank's balance is the ledger's business, not this table's.
        $page->assertDontSee('<th class="text-end d-none d-sm-table-cell">Balance</th>', false);

        $ledger = Account::factory()->for($this->user)->create(['name' => 'Checking', 'active' => true]);
        $remote->forceFill(['account_id' => $ledger->id, 'balance_as_of' => '2026-03-19 08:00:00'])->save();
        $status = app(ConnectionsPanel::class)->for($this->user)['feedStatus'][$remote->id];
        $this->assertSame(['label' => 'Active', 'tone' => 'success', 'asOf' => 'Mar 19, 2026', 'warning' => null, 'currency' => null, 'stale' => false], $status);
        $this->get('/accounts')->assertSee('Bank data as of Mar 19, 2026');

        // A bank that has stopped reporting, while the sync itself succeeds.
        $remote->forceFill(['balance_as_of' => '2026-03-10 08:00:00'])->save();
        $this->assertTrue(app(ConnectionsPanel::class)->for($this->user)['feedStatus'][$remote->id]['stale']);

        // Paused is the connection's state, and staleness is not its question then.
        $connection->forceFill(['status' => BankConnectionStatus::NeedsAttention])->save();
        $status = app(ConnectionsPanel::class)->for($this->user)['feedStatus'][$remote->id];
        $this->assertSame(['Paused', 'warning', false], [$status['label'], $status['tone'], $status['stale']]);
    }

    public function test_a_start_older_than_anything_received_reads_as_everything_and_names_a_lost_gap(): void
    {
        $connection = $this->connection();
        $ledger = Account::factory()->for($this->user)->create(['name' => 'Checking', 'active' => true]);
        $other = Account::factory()->for($this->user)->create(['name' => 'Savings', 'active' => true]);
        // The last feed into Savings stopped long before this connection's history begins.
        Transaction::factory()->create(['account_id' => $other->id, 'user_id' => $this->user->id, 'date' => '2025-11-01', 'source' => TransactionSource::Sync]);
        $this->post("/bank-connections/{$connection->id}/sync");
        $remote = RemoteAccount::query()->sole();
        $remote->forceFill(['account_id' => $ledger->id, 'sync_from' => '2025-06-01'])->save();

        $choices = app(ConnectionsPanel::class)->for($this->user)['starts'][$remote->id]['choices'];

        $this->assertSame('Dec 21, 2025: everything the bank has sent.', $choices[$ledger->id]['default']['readout']);
        // Already writing everything there is: nothing earlier to reach for.
        $this->assertSame([], $choices[$ledger->id]['options']);
        $this->assertSame("Dec 21, 2025: everything the bank has sent. This ledger's last feed left off on Oct 30, 2025, so the days between are missing.",
            $choices[$other->id]['default']['readout']);
    }

    public function test_a_new_ledger_takes_a_free_name(): void
    {
        $connection = $this->connection();
        Account::factory()->for($this->user)->create(['name' => 'Everyday Checking', 'active' => true]);
        $this->post("/bank-connections/{$connection->id}/sync");

        $this->put('/remote-accounts/'.RemoteAccount::query()->sole()->id.'/link', ['account_id' => 'new']);

        $this->assertSame(1, Account::query()->where('name', 'Everyday Checking (2)')->count());
    }

    /** The provider says how often asking is worth anything; the button agrees. */
    public function test_sync_now_waits_out_the_providers_interval(): void
    {
        $connection = $this->connection();
        $connection->forceFill(['last_synced_at' => now()->subMinutes(10)])->save();

        $this->post("/bank-connections/{$connection->id}/sync")->assertSessionHasErrors('bank');
        $this->assertSame([], $this->fake->fetches);
    }

    public function test_a_ledger_a_live_feed_keeps_cannot_be_taken_without_confirming(): void
    {
        $ledger = Account::factory()->for($this->user)->create(['name' => 'Checking', 'active' => true]);
        $first = $this->connection();
        RemoteAccount::query()->sole()->forceFill(['account_id' => $ledger->id])->save();
        $second = $this->connection();
        $remote = $second->remoteAccounts()->sole();

        $this->put("/remote-accounts/{$remote->id}/link", ['account_id' => $ledger->id])
            ->assertRedirect('/accounts')->assertSessionHasErrors('bank');
        $this->assertNull($remote->fresh()->account_id);
        $this->assertSame(BankConnectionStatus::Active, $first->fresh()->status);
    }

    private function widgetFlow(): ConnectFlow
    {
        return $this->fake->flow = new ConnectFlow(
            ConnectKind::Widget, 'Connect your bank',
            script: 'https://cdn.widget.test/connect.js',
            options: ['applicationId' => 'app_test'],
            cspSources: ['script-src' => ['https://cdn.widget.test'], 'frame-src' => ['https://connect.widget.test']],
            nonceOption: 'nonce',
            consoleField: 'accessToken',
        );
    }

    /** The nonce the last page load issued, as the widget would have been opened with. */
    private function issuedNonce(): string
    {
        return last(session('bank_sync.widget_nonces'));
    }

    /** The connect-flow rule: a widget is drawn, and only its page's CSP admits it. */
    public function test_a_widget_flow_is_drawn_with_a_nonce_and_widens_only_its_pages_policy(): void
    {
        $this->widgetFlow();

        $page = $this->get('/accounts')->assertOk()->assertSee('data-bank-widget', false)->assertSee('bankWidgetForm', false);
        $nonce = $this->issuedNonce();
        $page->assertSee(e(json_encode(['applicationId' => 'app_test', 'nonce' => $nonce])), false);
        $policy = $page->headers->get('Content-Security-Policy');
        $this->assertStringContainsString('https://cdn.widget.test', $policy);
        $this->assertStringContainsString("frame-src 'self' https://connect.widget.test", $policy);

        $elsewhere = $this->get('/dashboard')->headers->get('Content-Security-Policy');
        $this->assertStringNotContainsString('widget.test', $elsewhere);
        $this->assertStringNotContainsString('frame-src', $elsewhere);
    }

    public function test_a_verified_widget_answer_connects_and_its_nonce_is_spent(): void
    {
        $this->widgetFlow();
        $this->get('/accounts');
        $nonce = $this->issuedNonce();
        $answer = json_encode(['accessToken' => 'tok_widget', 'signed_for' => $nonce]);

        $this->post('/bank-connections', ['provider' => 'fake', 'widget' => $answer, 'nonce' => $nonce, 'consent' => BankConsentTerms::VERSION])
            ->assertRedirect('/accounts')->assertSessionHasNoErrors();

        $this->assertSame(['token' => 'tok_widget'], BankConnection::query()->sole()->credentials);
        $this->assertSame($nonce, $this->fake->verified[0]['nonce']);

        // Replayed, the same answer finds its nonce spent and reaches nobody.
        $this->post('/bank-connections', ['provider' => 'fake', 'widget' => $answer, 'nonce' => $nonce, 'consent' => BankConsentTerms::VERSION])
            ->assertSessionHasErrors('bank');
        $this->assertCount(1, $this->fake->claims);
        $this->assertSame(1, BankConnection::query()->count());
    }

    public function test_a_widget_answer_is_refused_without_a_nonce_this_session_issued_or_a_valid_signature(): void
    {
        $this->widgetFlow();
        $this->get('/accounts');
        $nonce = $this->issuedNonce();

        // A nonce of the poster's own choosing: refused before the provider hears of it.
        $this->post('/bank-connections', ['provider' => 'fake', 'widget' => json_encode(['accessToken' => 'x', 'signed_for' => 'mine']), 'nonce' => 'mine', 'consent' => BankConsentTerms::VERSION])
            ->assertSessionHasErrors('bank');
        $this->assertSame([], $this->fake->verified);

        // Our nonce, but an answer the provider did not sign over it.
        $this->post('/bank-connections', ['provider' => 'fake', 'widget' => json_encode(['accessToken' => 'x', 'signed_for' => 'other']), 'nonce' => $nonce, 'consent' => BankConsentTerms::VERSION])
            ->assertSessionHasErrors('bank');

        // A paste field posted at a widget flow is no answer at all.
        $this->get('/accounts');
        $this->modalPost('/bank-connections', ['provider' => 'fake', 'accessToken' => 'tok'])
            ->assertUnprocessable()->assertJsonValidationErrors(['widget', 'nonce']);

        $this->assertSame([], $this->fake->claims);
        $this->assertSame(0, BankConnection::query()->count());
    }

    /** Reconnect opens the widget on the connection being repaired, and repairs it in place. */
    public function test_reconnect_through_a_widget_repairs_the_connection_it_was_opened_for(): void
    {
        $this->widgetFlow();
        $connection = $this->connection(BankConnectionStatus::NeedsAttention);

        $this->get('/accounts')->assertSee(route('bank-connections.update', $connection), false);
        $this->assertContains(['token' => 'tok'], $this->fake->repairing, 'the flow was asked to repair this connection');
        $nonce = $this->issuedNonce();

        $this->put("/bank-connections/{$connection->id}", ['widget' => json_encode(['accessToken' => 'tok', 'signed_for' => $nonce]), 'nonce' => $nonce, 'consent' => BankConsentTerms::VERSION])
            ->assertRedirect('/accounts')->assertSessionHasNoErrors();

        $this->assertSame(BankConnectionStatus::Active, $connection->fresh()->status);
        $this->assertSame(1, BankConnection::query()->count());
    }

    public function test_a_disconnected_connection_is_not_brought_back_by_reconnecting(): void
    {
        $connection = $this->connection(BankConnectionStatus::Disconnected);

        $this->modalPost("/bank-connections/{$connection->id}", ['setup_token' => 'fresh'], 'PUT')->assertNotFound();

        $this->assertSame(BankConnectionStatus::Disconnected, $connection->fresh()->status);
        $this->assertSame([], $this->fake->claims);
    }

    /** A disconnected row is kept for its identities and asks nothing, so it no longer spends the cap. */
    public function test_a_disconnected_connection_leaves_room_under_the_cap(): void
    {
        config()->set('finuoso.limits.rows', [...config('finuoso.limits.rows'), BankConnection::class => 1]);
        $old = $this->connection();
        $this->delete("/bank-connections/{$old->id}")->assertRedirect('/accounts');
        // RowQuota keeps a per-request tally; a real next request starts a fresh one.
        $this->app->forgetScopedInstances();

        $this->modalPost('/bank-connections', ['provider' => 'fake', 'setup_token' => 'again'])->assertOk();
        $this->assertSame(2, BankConnection::query()->count());

        $this->modalPost('/bank-connections', ['provider' => 'fake', 'setup_token' => 'third'])
            ->assertUnprocessable();
        $this->assertSame(['again'], array_column($this->fake->claims, 'setup_token'), 'a live one still counts');
    }

    /** The billing rule's second half: the token is spent, so a refusal after the claim is the connection's state. */
    public function test_a_quota_refusal_listing_accounts_after_the_claim_still_reports_connected(): void
    {
        config()->set('finuoso.limits.rows', [...config('finuoso.limits.rows'), RemoteAccount::class => 0]);

        $this->modalPost('/bank-connections', ['provider' => 'fake', 'setup_token' => 'good-token'])
            ->assertOk()->assertJson(['redirect' => url('/accounts')]);

        $connection = BankConnection::query()->sole();
        $this->assertSame(BankConnectionStatus::NeedsAttention, $connection->status);
        $this->assertStringContainsString('limit', $connection->last_error);
    }

    /** Connect-time names are cleaned the way a sync cleans them, before a ledger can be named for one. */
    public function test_account_names_listed_at_connect_are_cleaned_like_synced_ones(): void
    {
        $this->fake->accounts = [];
        $this->fake->account('ACT-1', "=HYPERLINK(\"x\")\nChecking");

        $this->modalPost('/bank-connections', ['provider' => 'fake', 'setup_token' => 'good-token'])->assertOk();

        $this->assertSame("'=HYPERLINK(\"x\") Checking", RemoteAccount::query()->sole()->name);
    }

    public function test_another_users_connection_or_ledger_is_not_found(): void
    {
        $connection = $this->connection();
        $theirs = Account::factory()->for(User::factory())->create(['active' => true]);
        $remote = RemoteAccount::query()->sole();

        $this->put("/remote-accounts/{$remote->id}/link", ['account_id' => $theirs->id])->assertNotFound();

        $this->signIn(User::factory()->create());
        $this->post("/bank-connections/{$connection->id}/sync")->assertNotFound();
        $this->delete("/bank-connections/{$connection->id}")->assertNotFound();
        $this->put("/remote-accounts/{$remote->id}/link", ['account_id' => null])->assertNotFound();
    }

    public function test_disconnecting_releases_the_ledger_and_hides_the_connection(): void
    {
        $connection = $this->connection();
        $ledger = Account::factory()->for($this->user)->create(['active' => true, 'name' => 'Joint']);
        RemoteAccount::query()->sole()->forceFill(['account_id' => $ledger->id])->save();

        $this->delete("/bank-connections/{$connection->id}")->assertRedirect('/accounts');

        $this->assertSame(BankConnectionStatus::Disconnected, $connection->fresh()->status);
        $this->assertNull(RemoteAccount::query()->sole()->account_id);
        $this->get('/accounts')->assertDontSee('Everyday Checking');
    }

    public function test_a_connection_needing_attention_is_nudged(): void
    {
        $rule = new BankConnectionAttentionRule;
        $this->assertSame('once you connect a bank', $rule->dormantReason($this->user));

        $connection = $this->connection();
        $this->assertNull($rule->evaluate($this->user));

        $connection->forceFill(['status' => BankConnectionStatus::NeedsAttention, 'last_error' => 'Payment required', 'last_error_at' => now()])->save();
        $nudge = $rule->evaluate($this->user);

        $this->assertSame('Fake Bank has stopped syncing', $nudge->title);
        $this->assertStringContainsString('Payment required', $nudge->body);
        $this->get('/guidance')->assertOk()
            ->assertSee('Bank connection needs attention')
            ->assertSee('accounts#bankConnections', false);
    }

    public function test_the_status_page_counts_connections_by_provider_and_status(): void
    {
        $this->connection();
        $this->connection(BankConnectionStatus::NeedsAttention);
        $this->signInAsAdmin();

        $this->get('/settings/status')
            ->assertOk()
            ->assertSee('Connections by provider')
            ->assertDontSee('Everyday Checking');
    }

    /**
     * A lapsed subscription or a provider that is down leaves a connection
     * Active, so the count by status could not see it, and the operator heard
     * nothing until its owner's three-day mail.
     */
    public function test_the_status_page_counts_active_connections_that_have_been_erroring_for_a_day(): void
    {
        $failing = $this->connection();
        $failing->forceFill(['last_error' => 'The bridge is down.', 'last_error_at' => now()])->save();
        $fresh = $this->connection();
        $this->signInAsAdmin();

        // Erroring for a few hours is not yet worth a column.
        $this->travel(6)->hours();
        $fresh->forceFill(['last_error' => 'The bridge is down.', 'last_error_at' => now()])->save();
        $this->assertStringContainsString('data-bank-erroring="fake">0<', $this->get('/settings/status')->assertOk()->assertSee('Erroring 1d+')->getContent());

        Cache::flush();
        $this->travel(20)->hours();
        $this->assertStringContainsString('data-bank-erroring="fake">1<', $this->get('/settings/status')->getContent());

        // A clean sync ends the run (AttentionNotifier clears failing_since).
        $failing->forceFill(['last_error' => null, 'last_error_at' => null])->save();
        Cache::flush();
        $this->assertStringContainsString('data-bank-erroring="fake">0<', $this->get('/settings/status')->getContent());
    }
}
