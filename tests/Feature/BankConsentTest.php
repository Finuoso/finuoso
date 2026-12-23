<?php

namespace Tests\Feature;

use App\BankSync\BankConsentTerms;
use App\BankSync\ConnectFlow;
use App\BankSync\ConnectKind;
use App\BankSync\ProviderRegistry;
use App\Enums\BankConnectionStatus;
use App\Models\BankConnection;
use App\Models\BankConsent;
use App\Models\RemoteAccount;
use App\Models\User;
use App\Services\LedgerDataPurger;
use App\Services\UserAccountDeleter;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakeBankProvider;
use Tests\TestCase;

/**
 * The consent rule in docs/bank-sync-rules.md: nothing is connected or
 * repaired until its owner has agreed to how Finuoso uses their bank data, and
 * every agreement is recorded with the exact wording it was given to.
 */
class BankConsentTest extends TestCase
{
    use RefreshDatabase;

    /** A Reconnect button that will show the agreement first. */
    private const RECONNECT_ASKS = '/data-mode="reconnect"\s+data-consent="1"/';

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

    private function connect(array $data)
    {
        return $this->withHeaders(['X-Modal-Form' => '1', 'User-Agent' => 'TestBrowser/1.0'])
            ->json('POST', '/bank-connections', ['provider' => 'fake', 'setup_token' => 'good-token', ...$data]);
    }

    private function connection(BankConnectionStatus $status = BankConnectionStatus::NeedsAttention): BankConnection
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

    private function agreed(BankConnection $connection, int $version = BankConsentTerms::VERSION): void
    {
        BankConsent::query()->forceCreate([
            'user_id' => $this->user->id, 'bank_connection_id' => $connection->id, 'provider' => 'fake',
            'version' => $version, 'text_hash' => str_repeat('0', 64), 'accepted_at' => now(),
        ]);
    }

    private function widgetFlow(): void
    {
        $this->fake->flow = new ConnectFlow(
            ConnectKind::Widget, 'Connect your bank',
            script: 'https://cdn.widget.test/connect.js',
            options: ['applicationId' => 'app_test'],
            cspSources: ['script-src' => ['https://cdn.widget.test']],
            nonceOption: 'nonce',
            consoleField: 'accessToken',
        );
    }

    public function test_the_connect_modal_asks_in_a_step_of_its_own(): void
    {
        $terms = app(BankConsentTerms::class)->sections($this->fake);

        $this->get('/accounts')->assertOk()
            ->assertSee('data-consent="1"', false)
            ->assertSee('data-consent-version="'.BankConsentTerms::VERSION.'"', false)
            ->assertSee('data-bank-consent-terms="fake"', false)
            // The summary first, the full terms behind a disclosure.
            ->assertSee($terms['summary'][0]['text'])
            ->assertSeeInOrder(['What Finuoso gets', '<details', 'Read the full terms', 'What Finuoso receives'], false)
            ->assertSee('Finuoso never sells your data')
            ->assertSee('data-connect-step="agree"', false)
            ->assertSee('Agree and continue')
            // No box to tick: the version goes on a hidden field, disabled until Agree.
            ->assertDontSee('type="checkbox" name="consent"', false)
            ->assertSee('name="consent" id="bankConsentValue" value="" disabled', false);
    }

    public function test_connecting_without_agreeing_is_refused_before_the_provider_is_asked(): void
    {
        $this->connect([])->assertUnprocessable()->assertJsonValidationErrors(['consent']);

        $this->assertSame([], $this->fake->claims);
        $this->assertSame(0, BankConnection::query()->count());
        $this->assertSame(0, BankConsent::query()->count());
    }

    public function test_an_agreement_to_older_wording_is_refused(): void
    {
        $this->connect(['consent' => BankConsentTerms::VERSION + 1])
            ->assertUnprocessable()->assertJsonValidationErrors(['consent' => 'reworded since this page loaded']);

        $this->assertSame([], $this->fake->claims);
    }

    public function test_an_agreement_is_recorded_with_the_wording_it_was_given_to(): void
    {
        $this->connect(['consent' => BankConsentTerms::VERSION])->assertOk();

        $consent = BankConsent::query()->sole();
        $connection = BankConnection::query()->sole();
        $this->assertSame($this->user->id, $consent->user_id);
        $this->assertSame($connection->id, $consent->bank_connection_id);
        $this->assertSame('fake', $consent->provider);
        $this->assertSame(BankConsentTerms::VERSION, $consent->version);
        $this->assertSame(app(BankConsentTerms::class)->hash($this->fake), $consent->text_hash);
        $this->assertSame('127.0.0.1', $consent->ip_address);
        $this->assertSame('TestBrowser/1.0', $consent->user_agent);
        $this->assertTrue($consent->accepted_at->equalTo(now()));
    }

    public function test_an_agreement_stays_on_record_when_the_claim_then_fails(): void
    {
        $this->connect(['consent' => BankConsentTerms::VERSION, 'setup_token' => 'bad'])
            ->assertUnprocessable()->assertJsonValidationErrors(['setup_token']);

        $this->assertNull(BankConsent::query()->sole()->bank_connection_id);
        $this->assertSame(0, BankConnection::query()->count());
    }

    public function test_reconnect_asks_again_only_without_an_agreement_to_todays_wording(): void
    {
        $connection = $this->connection();
        $this->assertMatchesRegularExpression(self::RECONNECT_ASKS, $this->get('/accounts')->assertOk()->getContent());

        $this->withHeaders(['X-Modal-Form' => '1'])->json('PUT', "/bank-connections/{$connection->id}", ['setup_token' => 'fresh'])
            ->assertUnprocessable()->assertJsonValidationErrors(['consent']);
        $this->assertSame([], $this->fake->claims);

        $this->withHeaders(['X-Modal-Form' => '1'])->json('PUT', "/bank-connections/{$connection->id}", ['setup_token' => 'fresh', 'consent' => BankConsentTerms::VERSION])
            ->assertOk();
        $this->assertSame($connection->id, BankConsent::query()->sole()->bank_connection_id);

        // Agreed to today's wording now, so the next Reconnect does not ask.
        $connection->refresh()->forceFill(['status' => BankConnectionStatus::NeedsAttention])->save();
        $page = $this->get('/accounts')->assertOk()->assertSee('data-mode="reconnect"', false)->getContent();
        $this->assertDoesNotMatchRegularExpression(self::RECONNECT_ASKS, $page);
        $this->withHeaders(['X-Modal-Form' => '1'])->json('PUT', "/bank-connections/{$connection->id}", ['setup_token' => 'again'])
            ->assertOk();
        $this->assertSame(1, BankConsent::query()->count());
    }

    public function test_an_agreement_to_an_older_version_is_asked_again_at_reconnect(): void
    {
        $connection = $this->connection();
        $this->agreed($connection, BankConsentTerms::VERSION - 1);

        $this->withHeaders(['X-Modal-Form' => '1'])->json('PUT', "/bank-connections/{$connection->id}", ['setup_token' => 'fresh'])
            ->assertUnprocessable()->assertJsonValidationErrors(['consent']);
    }

    public function test_a_widget_asks_first_and_an_unagreed_answer_leaves_its_nonce_unspent(): void
    {
        $this->widgetFlow();
        $this->get('/accounts')->assertDontSee('bankConsentModal', false)->assertSee('Agree and continue')
            ->assertSee('data-consent-provider="fake"', false)
            ->assertSee('data-consent-version="'.BankConsentTerms::VERSION.'"', false);
        $nonce = last(session('bank_sync.widget_nonces'));
        $answer = json_encode(['accessToken' => 'tok_widget', 'signed_for' => $nonce]);

        $this->post('/bank-connections', ['provider' => 'fake', 'widget' => $answer, 'nonce' => $nonce])
            ->assertSessionHasErrors('bank');
        $this->assertSame([], $this->fake->verified);

        $this->post('/bank-connections', ['provider' => 'fake', 'widget' => $answer, 'nonce' => $nonce, 'consent' => BankConsentTerms::VERSION])
            ->assertRedirect('/accounts')->assertSessionHasNoErrors();
        $this->assertSame(BankConnection::query()->sole()->id, BankConsent::query()->sole()->bank_connection_id);
    }

    public function test_the_record_outlives_a_disconnect_and_loses_its_owner_when_the_account_closes(): void
    {
        $this->connect(['consent' => BankConsentTerms::VERSION])->assertOk();
        $connection = BankConnection::query()->sole();
        $this->flushHeaders();

        $this->travel(1)->days();
        $this->delete("/bank-connections/{$connection->id}")->assertRedirect('/accounts');
        $consent = BankConsent::query()->sole();
        $this->assertSame($connection->id, $consent->bank_connection_id);
        // Disconnect is how a person stops, so the record says when.
        $this->assertSame('2026-03-21 12:00:00', $consent->withdrawn_at->toDateTimeString());
        // The account is still there, so what it agreed from still means something.
        $this->assertSame('127.0.0.1', $consent->ip_address);
        $hash = $consent->text_hash;

        // Somebody else's record, which this account's closing must not touch.
        $other = BankConsent::query()->forceCreate(['user_id' => User::factory()->create()->id, 'provider' => 'simplefin',
            'version' => 1, 'text_hash' => str_repeat('a', 64), 'ip_address' => '203.0.113.9', 'user_agent' => 'Other', 'accepted_at' => now()]);

        $this->travel(1)->days();
        app(UserAccountDeleter::class)->delete($this->user);

        $this->assertSame('203.0.113.9', $other->fresh()->ip_address);
        $this->assertNull($other->fresh()->withdrawn_at);

        $consent->refresh();
        $this->assertNull($consent->user_id);
        $this->assertNull($consent->bank_connection_id);
        // Which wording, when and for whom to ask: kept. Who and from where: gone.
        $this->assertNull($consent->ip_address);
        $this->assertNull($consent->user_agent);
        $this->assertSame($hash, $consent->text_hash);
        $this->assertSame(BankConsentTerms::VERSION, $consent->version);
        // Withdrawn once: closing the account keeps the first date.
        $this->assertSame('2026-03-21 12:00:00', $consent->withdrawn_at->toDateTimeString());
    }

    public function test_closing_the_account_withdraws_an_agreement_still_standing(): void
    {
        $this->agreed($this->connection(BankConnectionStatus::Active));

        app(UserAccountDeleter::class)->delete($this->user);

        $consent = BankConsent::query()->sole();
        $this->assertSame(now()->toDateTimeString(), $consent->withdrawn_at->toDateTimeString());
    }

    public function test_purging_ledger_data_withdraws_every_agreement(): void
    {
        $this->agreed($this->connection(BankConnectionStatus::Active));
        $this->user->settings->forceFill(['accounts_enabled' => false])->save();

        app(LedgerDataPurger::class)->purge();

        $consent = BankConsent::query()->sole();
        $this->assertNull($consent->bank_connection_id);
        $this->assertNotNull($consent->withdrawn_at);
    }

    public function test_a_working_connection_without_an_agreement_is_asked_on_the_card(): void
    {
        $connection = $this->connection(BankConnectionStatus::Active);

        $this->get('/accounts')->assertOk()
            ->assertSee('data-consent-review', false)
            ->assertSee('Finuoso now asks you to agree to how it uses your bank data.')
            ->assertSee('data-mode="review"', false)
            ->assertSee('Review and agree')
            ->assertDontSee('data-consent-agreed', false);

        $this->agreed($connection);
        $this->get('/accounts')->assertOk()
            ->assertDontSee('data-consent-review', false)
            ->assertSee('Agreed to how Finuoso uses your bank data on Mar 20, 2026.');
    }

    public function test_a_connection_agreed_to_older_wording_is_told_it_changed(): void
    {
        $this->agreed($this->connection(BankConnectionStatus::Active), BankConsentTerms::VERSION - 1);

        $this->get('/accounts')->assertOk()
            ->assertSee('How Finuoso uses your bank data was reworded since you agreed on Mar 20, 2026.')
            ->assertSee('Review and agree');
    }

    public function test_a_connection_whose_reconnect_asks_gets_no_second_notice(): void
    {
        $this->connection();

        $html = $this->get('/accounts')->assertOk()->getContent();
        $this->assertMatchesRegularExpression(self::RECONNECT_ASKS, $html);
        $this->assertStringNotContainsString('data-consent-review', $html);
    }

    public function test_agreeing_in_place_records_it_without_reconnecting(): void
    {
        $connection = $this->connection(BankConnectionStatus::Active);
        $post = fn (array $data) => $this->withHeaders(['X-Modal-Form' => '1', 'User-Agent' => 'TestBrowser/1.0'])
            ->json('POST', "/bank-connections/{$connection->id}/consent", $data);

        $post([])->assertUnprocessable()->assertJsonValidationErrors(['consent']);
        $this->assertSame(0, BankConsent::query()->count());

        $post(['consent' => BankConsentTerms::VERSION])->assertOk()->assertJson(['redirect' => url('/accounts')]);
        $consent = BankConsent::query()->sole();
        $this->assertSame($connection->id, $consent->bank_connection_id);
        $this->assertSame($this->user->id, $consent->user_id);
        $this->assertSame('TestBrowser/1.0', $consent->user_agent);
        $this->assertSame([], $this->fake->claims);

        // A second tab: said, not recorded twice.
        $post(['consent' => BankConsentTerms::VERSION])->assertOk();
        $this->assertSame(1, BankConsent::query()->count());
    }

    public function test_agreeing_in_place_is_refused_for_a_connection_that_is_not_yours_or_is_gone(): void
    {
        $connection = $this->connection(BankConnectionStatus::Disconnected);
        $this->post("/bank-connections/{$connection->id}/consent", ['consent' => BankConsentTerms::VERSION])->assertNotFound();

        $other = User::factory()->create();
        $theirs = new BankConnection(['provider' => 'fake', 'label' => 'Theirs', 'status' => BankConnectionStatus::Active]);
        $theirs->credentials = ['token' => 'tok'];
        $theirs->forceFill(['user_id' => $other->id])->save();
        $this->post("/bank-connections/{$theirs->id}/consent", ['consent' => BankConsentTerms::VERSION])->assertNotFound();

        $this->assertSame(0, BankConsent::query()->count());
    }
}
