<?php

namespace Tests\Feature;

use App\BankSync\BankConsentTerms;
use App\BankSync\ProviderRegistry;
use App\Models\Account;
use App\Models\BankConnection;
use App\Models\BankConsent;
use App\Models\RemoteAccount;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakeBankProvider;
use Tests\TestCase;

class BankConnectCommandTest extends TestCase
{
    use RefreshDatabase;

    private const AGREED = 'Has owner@example.test read these terms and agreed to them?';

    private FakeBankProvider $fake;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('finuoso.bank_sync.enabled', true);
        config()->set('finuoso.bank_sync.provider', 'fake');
        config()->set('finuoso.bank_sync.providers', ['fake' => ['enabled' => true]]);
        $this->fake = new FakeBankProvider;
        $this->fake->account('ACT-1', 'Everyday Checking');
        $this->fake->account('ACT-2', 'Savings');
        $this->app->instance(FakeBankProvider::class, $this->fake);
        $this->app->instance(ProviderRegistry::class, new ProviderRegistry($this->app, ['fake' => FakeBankProvider::class]));
    }

    public function test_it_claims_a_token_and_links_the_accounts_it_finds(): void
    {
        $user = User::factory()->create(['email' => 'owner@example.test']);
        $ledger = Account::factory()->for($user)->create(['name' => 'Checking', 'active' => true]);

        $this->artisan('finuoso:bank-connect', ['email' => 'owner@example.test'])
            ->expectsConfirmation(self::AGREED, 'yes')
            ->expectsQuestion('Setup token', 'good-token')
            ->expectsChoice('Link "Everyday Checking" (Fake Bank) to which ledger?', 'Checking', ["Don't link", 'Checking'])
            ->expectsQuestion('Write transactions posted on or after (YYYY-MM-DD)', '2026-03-01')
            ->expectsChoice('Link "Savings" (Fake Bank) to which ledger?', "Don't link", ["Don't link"])
            ->assertSuccessful();

        $connection = BankConnection::query()->sole();
        $this->assertSame(['token' => 'good-token'], $connection->credentials);
        $this->assertSame($user->id, $connection->user_id);

        $linked = RemoteAccount::query()->where('external_id', 'ACT-1')->sole();
        $this->assertSame($ledger->id, $linked->account_id);
        $this->assertSame('2026-03-01', $linked->sync_from->toDateString());
        $this->assertNull(RemoteAccount::query()->where('external_id', 'ACT-2')->value('account_id'));
    }

    public function test_reconnect_gives_an_existing_connection_new_credentials(): void
    {
        $user = User::factory()->create(['email' => 'owner@example.test']);
        $connection = new BankConnection(['provider' => 'fake', 'status' => 'needs_attention']);
        $connection->credentials = ['token' => 'stale'];
        $connection->forceFill(['user_id' => $user->id])->save();

        $this->artisan('finuoso:bank-connect', ['email' => 'owner@example.test', '--reconnect' => $connection->id])
            ->expectsConfirmation(self::AGREED, 'yes')
            ->expectsQuestion('Setup token', 'fresh')
            ->expectsOutputToContain('active again')
            ->expectsChoice('Link "Everyday Checking" (Fake Bank) to which ledger?', "Don't link", ["Don't link"])
            ->expectsChoice('Link "Savings" (Fake Bank) to which ledger?', "Don't link", ["Don't link"])
            ->assertSuccessful();

        $this->assertSame(['token' => 'fresh'], $connection->fresh()->credentials);
        $this->assertSame(1, BankConnection::query()->count());
    }

    public function test_a_refused_token_makes_no_connection(): void
    {
        User::factory()->create(['email' => 'owner@example.test']);

        $this->artisan('finuoso:bank-connect', ['email' => 'owner@example.test'])
            ->expectsConfirmation(self::AGREED, 'yes')
            ->expectsQuestion('Setup token', 'bad')
            ->expectsOutputToContain('not accepted')
            ->assertFailed();

        $this->assertSame(0, BankConnection::query()->count());
    }

    /** The card's record, the card's wording, and marked as vouched for at the console. */
    public function test_a_connect_records_the_owners_agreement_as_from_the_console(): void
    {
        $user = User::factory()->create(['email' => 'owner@example.test']);

        $this->artisan('finuoso:bank-connect', ['email' => 'owner@example.test'])
            ->expectsOutputToContain('Connect your bank with Fake Bank')
            ->expectsOutputToContain('What Finuoso receives')
            ->expectsConfirmation(self::AGREED, 'yes')
            ->expectsQuestion('Setup token', 'good-token')
            ->expectsChoice('Link "Everyday Checking" (Fake Bank) to which ledger?', "Don't link", ["Don't link"])
            ->expectsChoice('Link "Savings" (Fake Bank) to which ledger?', "Don't link", ["Don't link"])
            ->assertSuccessful();

        $consent = BankConsent::query()->sole();
        $this->assertSame($user->id, $consent->user_id);
        $this->assertSame(BankConnection::query()->sole()->id, $consent->bank_connection_id);
        $this->assertSame('fake', $consent->provider);
        $this->assertSame(BankConsentTerms::VERSION, $consent->version);
        $this->assertSame((new BankConsentTerms)->hash($this->fake), $consent->text_hash);
        $this->assertSame('console', $consent->source);
        $this->assertNull($consent->ip_address);
        $this->assertNull($consent->user_agent);
    }

    /** No by default: the token is never asked for, and nothing is written. */
    public function test_without_the_owners_agreement_nothing_is_claimed_or_recorded(): void
    {
        User::factory()->create(['email' => 'owner@example.test']);

        $this->artisan('finuoso:bank-connect', ['email' => 'owner@example.test'])
            ->expectsConfirmation(self::AGREED, 'no')
            ->expectsOutputToContain('Nothing was connected')
            ->doesntExpectOutputToContain('Setup token')
            ->assertFailed();

        $this->assertSame(0, BankConnection::query()->count());
        $this->assertSame(0, BankConsent::query()->count());
    }

    /** Recorded before the provider is asked, as the card does, so a refusal keeps it. */
    public function test_a_refused_token_keeps_the_agreement_with_no_connection(): void
    {
        User::factory()->create(['email' => 'owner@example.test']);

        $this->artisan('finuoso:bank-connect', ['email' => 'owner@example.test'])
            ->expectsConfirmation(self::AGREED, 'yes')
            ->expectsQuestion('Setup token', 'bad')
            ->assertFailed();

        $this->assertNull(BankConsent::query()->sole()->bank_connection_id);
    }

    public function test_a_repair_records_the_agreement_against_its_connection(): void
    {
        $user = User::factory()->create(['email' => 'owner@example.test']);
        $connection = $this->connection($user);

        $this->artisan('finuoso:bank-connect', ['email' => 'owner@example.test', '--reconnect' => $connection->id])
            ->expectsConfirmation(self::AGREED, 'no')
            ->expectsOutputToContain('Nothing was repaired')
            ->assertFailed();
        $this->assertSame(['token' => 'stale'], $connection->fresh()->credentials);
        $this->assertSame(0, BankConsent::query()->count());

        $this->artisan('finuoso:bank-connect', ['email' => 'owner@example.test', '--reconnect' => $connection->id])
            ->expectsConfirmation(self::AGREED, 'yes')
            ->expectsQuestion('Setup token', 'fresh')
            ->expectsChoice('Link "Everyday Checking" (Fake Bank) to which ledger?', "Don't link", ["Don't link"])
            ->expectsChoice('Link "Savings" (Fake Bank) to which ledger?', "Don't link", ["Don't link"])
            ->assertSuccessful();

        $consent = BankConsent::query()->sole();
        $this->assertSame($connection->id, $consent->bank_connection_id);
        $this->assertSame('console', $consent->source);
    }

    /** Asked again only when the card would ask: an agreement to today's wording stands. */
    public function test_a_repair_with_todays_agreement_on_record_does_not_ask_again(): void
    {
        $user = User::factory()->create(['email' => 'owner@example.test']);
        $connection = $this->connection($user);
        (new BankConsentTerms)->recordFromConsole($user, $this->fake, $connection);

        $this->artisan('finuoso:bank-connect', ['email' => 'owner@example.test', '--reconnect' => $connection->id])
            ->doesntExpectOutputToContain('agreed to them')
            ->expectsQuestion('Setup token', 'fresh')
            ->expectsChoice('Link "Everyday Checking" (Fake Bank) to which ledger?', "Don't link", ["Don't link"])
            ->expectsChoice('Link "Savings" (Fake Bank) to which ledger?', "Don't link", ["Don't link"])
            ->assertSuccessful();

        $this->assertSame(1, BankConsent::query()->count());
    }

    /** Re-linking claims nothing, so it asks nothing. */
    public function test_relinking_asks_for_no_agreement(): void
    {
        $user = User::factory()->create(['email' => 'owner@example.test']);
        $connection = $this->connection($user);
        $connection->forceFill(['status' => 'active'])->save();

        $this->artisan('finuoso:bank-connect', ['email' => 'owner@example.test', '--connection' => $connection->id])
            ->doesntExpectOutputToContain('agreed to them')
            ->expectsChoice('Link "Everyday Checking" (Fake Bank) to which ledger?', "Don't link", ["Don't link"])
            ->expectsChoice('Link "Savings" (Fake Bank) to which ledger?', "Don't link", ["Don't link"])
            ->assertSuccessful();

        $this->assertSame(0, BankConsent::query()->count());
    }

    private function connection(User $user): BankConnection
    {
        $connection = new BankConnection(['provider' => 'fake', 'status' => 'needs_attention']);
        $connection->credentials = ['token' => 'stale'];
        $connection->forceFill(['user_id' => $user->id])->save();

        return $connection;
    }

    public function test_it_refuses_while_bank_sync_is_off(): void
    {
        config()->set('finuoso.bank_sync.enabled', false);
        User::factory()->create(['email' => 'owner@example.test']);

        $this->artisan('finuoso:bank-connect', ['email' => 'owner@example.test'])->assertFailed();
    }
}
