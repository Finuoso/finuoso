<?php

namespace Tests\Feature;

use App\BankSync\BankConnector;
use App\BankSync\Exceptions\ProviderCredentialGone;
use App\BankSync\Exceptions\ProviderUnavailable;
use App\BankSync\ProviderCapabilities;
use App\BankSync\ProviderRegistry;
use App\Jobs\RemoveBankCredential;
use App\Mail\JobFailedMail;
use App\Models\BankConnection;
use App\Models\User;
use App\Services\LedgerDataPurger;
use App\Services\UserAccountDeleter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\Support\FakeBankProvider;
use Tests\TestCase;

/**
 * The removal rule (docs/bank-sync-rules.md): a credential leaving Finuoso is
 * removed at the provider by a queued job that carries it encrypted, retries
 * until the provider answers, counts "already gone" as done, and tells the
 * operator when it gives up. Driven through a real database queue and worker,
 * since the retry is the point.
 */
class RemoveBankCredentialTest extends TestCase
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
        config()->set('queue.default', 'database');
        $this->fake = new FakeBankProvider;
        $this->fake->account('ACT-1');
        $this->app->instance(FakeBankProvider::class, $this->fake);
        $this->app->instance(ProviderRegistry::class, new ProviderRegistry($this->app, ['fake' => FakeBankProvider::class]));
        $this->user = $this->signIn();
    }

    private function connection(): BankConnection
    {
        return app(BankConnector::class)->connect($this->user, 'fake', ['setup_token' => 'sekrit-token']);
    }

    /** Run every job that is due now, as the queue service does. */
    private function work(): void
    {
        Artisan::call('queue:work', ['connection' => 'database', '--stop-when-empty' => true, '--sleep' => 0]);
    }

    public function test_a_disconnect_is_removed_at_the_provider_once_it_answers_again(): void
    {
        $this->fake->revokeFailures = [new ProviderUnavailable('down')];
        $connection = $this->connection();
        $secret = $connection->credentials;

        app(BankConnector::class)->disconnect($connection);

        // The row's copy is wiped; the job's is encrypted with the payload.
        $this->assertSame([], $connection->fresh()->credentials);
        $this->assertSame(1, DB::table('jobs')->count());
        $this->assertStringNotContainsString('sekrit', (string) DB::table('jobs')->value('payload'));

        $this->work();
        $this->assertSame(1, $this->fake->revokeCalls);
        $this->assertSame([], $this->fake->revoked);
        $this->assertSame(1, DB::table('jobs')->count(), 'released for a retry, not dropped');

        $this->work();
        $this->assertSame(1, $this->fake->revokeCalls, 'not before its backoff');

        $this->travel(61)->seconds();
        $this->work();

        $this->assertSame([$secret], $this->fake->revoked);
        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertSame(0, DB::table('failed_jobs')->count());
    }

    public function test_a_credential_the_provider_no_longer_has_counts_as_removed(): void
    {
        $this->fake->revokeFailures = [new ProviderCredentialGone('gone')];

        app(BankConnector::class)->disconnect($this->connection());
        $this->work();

        $this->assertSame(1, $this->fake->revokeCalls);
        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertSame(0, DB::table('failed_jobs')->count());
    }

    public function test_giving_up_tells_the_operator_and_keeps_the_job_to_retry(): void
    {
        Mail::fake();
        config()->set('finuoso.alerts.email', 'ops@example.test');
        $this->fake->revokeFailures = array_fill(0, 10, new ProviderUnavailable('Plaid answered with HTTP 503.'));
        $connection = $this->connection();

        app(BankConnector::class)->disconnect($connection);
        for ($i = 0; $i < 8; $i++) {
            $this->work();
            $this->travel(7)->hours();
        }

        $this->assertSame(6, $this->fake->revokeCalls);
        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertSame(1, DB::table('failed_jobs')->count());
        $this->assertStringNotContainsString('sekrit', (string) DB::table('failed_jobs')->value('payload'));
        Mail::assertSent(JobFailedMail::class, fn (JobFailedMail $mail) => str_contains($mail->exceptionMessage, "bank connection #{$connection->id}")
            && str_contains($mail->exceptionMessage, 'may still bill')
            && ! str_contains($mail->exceptionMessage, 'sekrit'));

        // The operator's fix: retry the failed job once the provider answers.
        $this->fake->revokeFailures = [];
        Artisan::call('queue:retry', ['id' => ['all']]);
        $this->work();
        $this->assertSame(1, count($this->fake->revoked));
    }

    public function test_deleting_stored_data_and_closing_an_account_queue_the_removal(): void
    {
        Queue::fake();
        $this->connection();
        app(LedgerDataPurger::class)->purge();
        Queue::assertPushed(RemoveBankCredential::class, fn ($job) => $job->secret === ['token' => 'sekrit-token']);

        User::factory()->create(['is_admin' => true]);
        $owner = User::factory()->create();
        app(BankConnector::class)->connect($owner, 'fake', ['setup_token' => 'their-token']);
        app(UserAccountDeleter::class)->delete($owner);
        Queue::assertPushed(RemoveBankCredential::class, fn ($job) => $job->secret === ['token' => 'their-token']);
    }

    public function test_a_claim_whose_connection_was_never_saved_is_removed(): void
    {
        Queue::fake();
        BankConnection::creating(fn () => throw new RuntimeException('the database went away'));

        try {
            $this->connection();
            $this->fail('the save was meant to fail');
        } catch (RuntimeException $e) {
            $this->assertSame('the database went away', $e->getMessage());
        }

        $this->assertSame(0, BankConnection::query()->count());
        Queue::assertPushed(RemoveBankCredential::class, fn ($job) => $job->secret === ['token' => 'sekrit-token'] && $job->connectionId === null);
    }

    public function test_a_provider_with_no_way_to_remove_queues_nothing(): void
    {
        Queue::fake();
        $this->fake->capabilities = new ProviderCapabilities(
            pending: true, maxWindowDays: 60, maxHistoryDays: 90, minIntervalMinutes: 60, revocable: false,
        );

        app(BankConnector::class)->disconnect($this->connection());

        Queue::assertNothingPushed();
    }
}
