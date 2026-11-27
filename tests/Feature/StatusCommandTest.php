<?php

namespace Tests\Feature;

use App\Mail\StatusDigestMail;
use App\Models\StatusSnapshot;
use App\Models\User;
use App\Services\StatusReporter;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class StatusCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_prints_a_report(): void
    {
        User::factory()->count(3)->create();

        $this->artisan('finuoso:status')
            ->expectsOutputToContain('Users (total 3)')
            ->expectsOutputToContain('Limits')
            ->assertSuccessful();
    }

    public function test_snapshot_records_todays_figures(): void
    {
        User::factory()->count(2)->create();

        $this->artisan('finuoso:status --snapshot')->assertSuccessful();

        $this->assertSame(1, StatusSnapshot::count());
        $this->assertSame(2, StatusSnapshot::first()->users_total);
    }

    /**
     * Safe to run repeatedly, the AnnounceRelease property: the scheduler runs
     * this nightly, an operator may run it by hand, and a redeploy may run it
     * again an hour later. A second run corrects the day rather than colliding
     * with the unique index or filing a second reading for one date.
     */
    public function test_a_second_snapshot_on_the_same_day_updates_rather_than_duplicates(): void
    {
        User::factory()->create();
        $this->artisan('finuoso:status --snapshot')->assertSuccessful();

        User::factory()->create();
        $this->artisan('finuoso:status --snapshot')->assertSuccessful();

        $this->assertSame(1, StatusSnapshot::count());
        $this->assertSame(2, StatusSnapshot::first()->users_total);
    }

    public function test_email_sends_the_digest(): void
    {
        Mail::fake();
        config(['finuoso.alerts.email' => 'ops@example.test']);

        $this->artisan('finuoso:status --email')->assertSuccessful();

        Mail::assertSent(StatusDigestMail::class, fn (StatusDigestMail $mail) => $mail->hasTo('ops@example.test'));
    }

    /**
     * The existing convention for every operator-shaped feature in this app: a
     * blank mailbox means nothing is sent, not an error. It is what keeps all
     * of this inert for a deployment that has not configured one.
     */
    public function test_email_does_nothing_without_an_operator_address(): void
    {
        Mail::fake();
        config(['finuoso.alerts.email' => '']);

        $this->artisan('finuoso:status --email')
            ->expectsOutputToContain('No ALERT_EMAIL configured')
            ->assertSuccessful();

        Mail::assertNothingSent();
    }

    /**
     * The digest reports on the queue, so it must never be queued behind it —
     * the TestMail exception, for a sharper reason.
     */
    public function test_the_digest_is_not_queued(): void
    {
        $this->assertNotInstanceOf(
            ShouldQueue::class,
            new StatusDigestMail(
                app(StatusReporter::class)->report(),
                'Finuoso',
                'http://localhost/settings/status',
            ),
        );
    }

    private function writeBackupState(array $data): void
    {
        $path = sys_get_temp_dir().'/finuoso-command-backup-'.getmypid().'.json';
        file_put_contents($path, json_encode($data + ['schema' => 1]));
        config(['finuoso.status.backup.state_path' => $path]);
    }

    protected function tearDown(): void
    {
        @unlink(sys_get_temp_dir().'/finuoso-command-backup-'.getmypid().'.json');
        parent::tearDown();
    }

    public function test_it_prints_the_backup_line(): void
    {
        $this->writeBackupState(['last_success_at' => now()->subHours(4)->toIso8601String()]);

        $this->artisan('finuoso:status')
            ->expectsOutputToContain('Backups')
            ->assertSuccessful();
    }

    public function test_it_says_so_when_the_backup_has_stopped(): void
    {
        $this->writeBackupState(['last_success_at' => now()->subDays(3)->toIso8601String()]);

        $this->artisan('finuoso:status')
            ->expectsOutputToContain('has not been backed up successfully')
            ->assertSuccessful();
    }

    /**
     * The union is additive, so a reader of a row written before this change
     * still finds every key it expects at the top level.
     */
    public function test_the_snapshot_receipt_carries_the_backup_state(): void
    {
        $this->writeBackupState(['last_success_at' => now()->subHours(4)->toIso8601String()]);

        $this->artisan('finuoso:status --snapshot')->assertSuccessful();

        $payload = StatusSnapshot::first()->payload;

        $this->assertArrayHasKey('backup', $payload);
        $this->assertArrayHasKey('driver', $payload);
        $this->assertArrayHasKey('tables', $payload);
        $this->assertNull($payload['backup']['problem']);
    }

    /**
     * An unreported backup raises no LimitWatch, so without overallState() the
     * subject would read [OK] on precisely the morning it must not.
     */
    public function test_a_missing_backup_leads_the_digest_subject(): void
    {
        Mail::fake();
        config([
            'finuoso.alerts.email' => 'ops@example.com',
            'finuoso.status.backup.state_path' => '/nonexistent/backup-status.json',
        ]);

        $this->artisan('finuoso:status --email')->assertSuccessful();

        Mail::assertSent(StatusDigestMail::class, fn (StatusDigestMail $mail) => str_contains(
            $mail->envelope()->subject, '[CRITICAL]',
        ));
    }
}
