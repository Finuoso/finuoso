<?php

namespace Tests\Feature;

use App\BankSync\Exceptions\ProviderAuthFailed;
use App\BankSync\Exceptions\ProviderPaymentRequired;
use App\BankSync\ProviderRegistry;
use App\Enums\BankConnectionStatus;
use App\Enums\EmailList;
use App\Mail\BankConnectionAttentionMail;
use App\Models\BankConnection;
use App\Models\RemoteAccount;
use App\Models\User;
use App\Models\UserSetting;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\Support\FakeBankProvider;
use Tests\TestCase;

/**
 * The email that says a bank feed has stopped: at once when the connection
 * needs its owner, after a few days when it is still retrying, and once per
 * run of trouble either way. The attention-mail rule in docs/bank-sync-rules.md.
 */
class BankAttentionMailTest extends TestCase
{
    use RefreshDatabase;

    private FakeBankProvider $fake;

    private User $user;

    private BankConnection $connection;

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
        Mail::fake();

        $this->connection = new BankConnection(['provider' => 'fake', 'label' => 'Fake Bank', 'status' => BankConnectionStatus::Active]);
        $this->connection->credentials = ['token' => 'tok'];
        $this->connection->forceFill(['user_id' => $this->user->id])->save();
        RemoteAccount::query()->forceCreate([
            'user_id' => $this->user->id, 'bank_connection_id' => $this->connection->id,
            'external_id' => 'ACT-1', 'name' => 'Everyday Checking',
        ]);
    }

    /** One sync, seven hours on. The fake throws its error once, so a failing run sets it each time. */
    private function sync(?\Throwable $failure = null): void
    {
        $this->fake->failWith = $failure;
        $this->travel(7)->hours();
        $this->post("/bank-connections/{$this->connection->id}/sync");
    }

    public function test_a_refused_credential_mails_the_owner_once(): void
    {
        $this->sync(new ProviderAuthFailed('The bank sync service refused this connection.'));

        $this->assertSame(BankConnectionStatus::NeedsAttention, $this->connection->refresh()->status);
        Mail::assertQueued(BankConnectionAttentionMail::class, fn (BankConnectionAttentionMail $mail) => $mail->hasTo($this->user->email)
            && $mail->stopped
            && $mail->label === 'Fake Bank'
            && str_contains($mail->reason, 'refused this connection')
            && $mail->unsubscribeUrl === EmailList::Bank->unsubscribeUrl($this->user));
        Mail::assertQueuedCount(1);

        // Still broken on later saves: nothing more is sent.
        $this->connection->forceFill(['last_error_at' => now()->addDay()])->save();
        Mail::assertQueuedCount(1);
    }

    public function test_a_clean_sync_rearms_it(): void
    {
        $this->sync(new ProviderAuthFailed('Refused.'));
        Mail::assertQueuedCount(1);

        // Repaired, synced cleanly, then broken again: a new fact, a new mail.
        $this->connection->refresh()->forceFill(['status' => BankConnectionStatus::Active, 'last_error' => null, 'last_error_at' => null])->save();
        $this->sync();
        $this->assertNull($this->connection->refresh()->attention_mailed_at);
        $this->assertNull($this->connection->failing_since);

        $this->sync(new ProviderAuthFailed('Refused again.'));
        Mail::assertQueuedCount(2);
    }

    public function test_a_connection_still_retrying_mails_only_after_days_of_failing(): void
    {
        $lapsed = fn () => new ProviderPaymentRequired('The subscription needs payment.');
        $this->sync($lapsed());

        $this->assertSame(BankConnectionStatus::Active, $this->connection->refresh()->status);
        $this->assertNotNull($this->connection->failing_since);
        Mail::assertNothingQueued();

        $this->travel(2)->days();
        $this->sync($lapsed());
        Mail::assertNothingQueued();

        $this->travel(1)->days();
        $this->sync($lapsed());
        Mail::assertQueued(BankConnectionAttentionMail::class, fn (BankConnectionAttentionMail $mail) => ! $mail->stopped
            && str_contains($mail->reason, 'needs payment'));
        Mail::assertQueuedCount(1);

        $this->travel(5)->days();
        $this->sync($lapsed());
        Mail::assertQueuedCount(1);
    }

    public function test_it_respects_the_opt_out(): void
    {
        UserSetting::query()->forceCreate(['user_id' => $this->user->id, 'bank_emails' => false]);
        $this->sync(new ProviderAuthFailed('Refused.'));

        $this->assertSame(BankConnectionStatus::NeedsAttention, $this->connection->refresh()->status);
        Mail::assertNothingQueued();
    }

    public function test_the_opt_out_is_a_general_setting(): void
    {
        $this->assertTrue($this->user->settings->bank_emails);
        $this->get('/settings/general')->assertOk()->assertSee('Email me when a bank connection stops syncing');

        $this->putJson('/settings/general', [
            'landing_page' => 'dashboard', 'accounts_enabled' => true, 'cash_flow_terms' => 'cash_in_out', 'bank_emails' => false,
        ])->assertOk()->assertJsonPath('bank_emails', false);
        $this->assertFalse($this->user->refresh()->settings->bank_emails);

        // A caller that does not mention it leaves it alone.
        $this->putJson('/settings/general', [
            'landing_page' => 'dashboard', 'accounts_enabled' => true, 'cash_flow_terms' => 'cash_in_out',
        ])->assertOk();
        $this->assertFalse($this->user->refresh()->settings->bank_emails);
    }

    /** The reason is text the bank sync service wrote; a markdown mail must not turn it into a link. */
    public function test_the_reason_cannot_smuggle_markdown_into_the_mail(): void
    {
        $mail = new BankConnectionAttentionMail('Fake Bank', 'See [here](https://evil.test) <b>now</b>', 'Mar 20, 2026', true, 'https://finuoso.test/email/unsubscribe/7/bank?signature=abc');

        $html = $mail->render();

        $this->assertStringNotContainsString('href="https://evil.test"', $html);
        $this->assertStringNotContainsString('<b>now</b>', $html);
        $this->assertStringContainsString('Fake Bank has stopped syncing', $html);
        $this->assertStringContainsString('accounts#bankConnections', $html);
    }
}
