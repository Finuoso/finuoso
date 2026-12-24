<?php

namespace Tests\Feature;

use App\BankSync\BankConnector;
use App\BankSync\ConnectFlow;
use App\BankSync\ConnectKind;
use App\BankSync\Exceptions\ProviderUnavailable;
use App\BankSync\ProviderRegistry;
use App\Enums\BankConnectionStatus;
use App\Models\BankConnection;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakeBankProvider;
use Tests\TestCase;

/**
 * POST /bank-connections/widget-session: the options a widget can only have as
 * it opens (ConnectFlow::$session, Plaid's link token), asked at the click
 * rather than on every page view. The widget rule in docs/bank-sync-rules.md.
 */
class BankWidgetSessionTest extends TestCase
{
    use RefreshDatabase;

    private FakeBankProvider $fake;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('finuoso.bank_sync.enabled', true);
        config()->set('finuoso.bank_sync.provider', 'fake');
        config()->set('finuoso.bank_sync.providers', ['fake' => ['enabled' => true]]);
        $this->fake = new FakeBankProvider;
        $this->fake->flow = new ConnectFlow(
            ConnectKind::Widget, 'Connect your bank',
            script: 'https://cdn.widget.test/connect.js',
            cspSources: ['script-src' => ['https://cdn.widget.test']],
            consoleField: 'public_token',
            session: true,
        );
        $this->app->instance(FakeBankProvider::class, $this->fake);
        $this->app->instance(ProviderRegistry::class, new ProviderRegistry($this->app, ['fake' => FakeBankProvider::class]));
        $this->user = $this->signIn();
    }

    private function connection(BankConnectionStatus $status, ?User $owner = null): BankConnection
    {
        $connection = new BankConnection(['provider' => 'fake', 'label' => 'Fake Bank', 'status' => $status]);
        $connection->credentials = ['token' => 'stored'];
        $connection->forceFill(['user_id' => ($owner ?? $this->user)->id])->save();

        return $connection;
    }

    private function ask(array $body)
    {
        return $this->postJson(route('bank-connections.widget-session'), ['provider' => 'fake', ...$body]);
    }

    public function test_the_card_draws_no_session_token_and_says_where_to_ask_for_one(): void
    {
        $this->get(route('accounts.index'))->assertOk()
            ->assertSee('data-widget-session="'.route('bank-connections.widget-session').'"', false);

        $this->assertSame([], $this->fake->sessions, 'drawing the page asked the provider nothing');
    }

    public function test_a_new_connection_gets_a_session_for_its_owner(): void
    {
        $this->ask([])->assertOk()->assertExactJson(['options' => ['token' => 'session-token']]);

        $this->assertSame([['user' => (string) $this->user->id, 'repairing' => []]], $this->fake->sessions);
    }

    public function test_a_repair_hands_the_provider_the_stored_credential(): void
    {
        $connection = $this->connection(BankConnectionStatus::NeedsAttention);

        $this->ask(['connection' => $connection->id])->assertOk();

        $this->assertSame(['token' => 'stored'], $this->fake->sessions[0]['repairing']);
    }

    /** Exactly what the card offers Reconnect on, and nobody else's. */
    public function test_only_a_connection_the_card_would_repair_gets_one(): void
    {
        $this->ask(['connection' => $this->connection(BankConnectionStatus::Active)->id])->assertNotFound();
        $this->ask(['connection' => $this->connection(BankConnectionStatus::Disconnected)->id])->assertNotFound();
        $theirs = $this->connection(BankConnectionStatus::NeedsAttention, User::factory()->create());
        $this->ask(['connection' => $theirs->id])->assertNotFound();

        $this->assertSame([], $this->fake->sessions);
    }

    public function test_a_provider_not_offered_or_without_a_session_step_gets_nothing(): void
    {
        $this->ask(['provider' => 'other'])->assertNotFound();

        $this->fake->flow = ConnectFlow::paste('Setup token');
        $this->ask([])->assertNotFound();

        $this->assertSame([], $this->fake->sessions);
    }

    /** Refused before anyone signs in at their bank, not after. */
    public function test_a_full_connection_quota_is_refused_before_the_provider_is_asked(): void
    {
        config()->set('finuoso.limits.rows.'.BankConnection::class, 1);
        $this->connection(BankConnectionStatus::Active);

        $this->ask([])->assertUnprocessable();

        $this->assertSame([], $this->fake->sessions);
    }

    public function test_the_providers_own_refusal_is_said(): void
    {
        $this->fake->session = new ProviderUnavailable('Plaid could not be reached.');

        $this->ask([])->assertUnprocessable()->assertJson(['message' => 'Plaid could not be reached.']);
    }

    public function test_it_is_absent_while_bank_sync_is_off(): void
    {
        config()->set('finuoso.bank_sync.enabled', false);

        $this->ask([])->assertNotFound();
    }

    /** Plaid's update mode keeps its access token, so a repair's claim is handed the stored one. */
    public function test_a_reconnect_hands_claim_the_stored_credential(): void
    {
        $connection = $this->connection(BankConnectionStatus::NeedsAttention);

        app(BankConnector::class)->reconnect($connection, ['setup_token' => 'fresh']);

        $this->assertSame([['token' => 'stored']], $this->fake->claimRepairing);
    }
}
