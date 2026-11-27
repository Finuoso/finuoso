<?php

namespace Tests\Feature;

use App\Enums\AuthEventKind;
use App\Models\StatusSnapshot;
use App\Models\User;
use App\Services\AuthEventCounter;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SystemStatusTest extends TestCase
{
    use RefreshDatabase;

    private function signInAdmin(): User
    {
        return $this->signInAsAdmin();
    }

    private function snapshotFor(CarbonImmutable $on): StatusSnapshot
    {
        return StatusSnapshot::create([
            'captured_on' => $on->toDateString(),
            'users_total' => 1,
            'database_bytes' => 1024,
        ]);
    }

    public function test_an_admin_can_view_the_status_page(): void
    {
        $this->signInAdmin();

        $this->get('/settings/status')
            ->assertOk()
            ->assertSee('System status')
            ->assertSee('Limits to watch');
    }

    public function test_a_non_admin_cannot(): void
    {
        $this->signIn();

        $this->get('/settings/status')->assertForbidden();
    }

    public function test_a_guest_is_redirected(): void
    {
        $this->get('/settings/status')->assertRedirect('/login');
    }

    public function test_it_reports_people_and_visits_separately(): void
    {
        $this->signInAdmin();

        $counter = app(AuthEventCounter::class);
        $counter->record(AuthEventKind::Login);
        $counter->record(AuthEventKind::Login);
        $counter->record(AuthEventKind::Login);
        $counter->record(AuthEventKind::DistinctLogin);

        $this->snapshotFor(CarbonImmutable::now());

        $this->get('/settings/status')
            ->assertOk()
            ->assertSee('3 sign-ins')
            // One person, three visits, so two of them were repeats.
            ->assertSee('2 repeat');
    }

    /**
     * The page's own self-check. This deployment's scheduler fails silently —
     * docker-compose.prod.yml lives on the host, so a scheduler service that
     * never reached it simply never starts — and the only surface that would
     * notice is this one.
     */
    public function test_it_warns_when_no_snapshot_has_been_taken(): void
    {
        $this->signInAdmin();

        $this->get('/settings/status')
            ->assertOk()
            ->assertSee('No recent daily snapshot');
    }

    public function test_it_warns_when_the_snapshot_series_has_stopped(): void
    {
        $this->signInAdmin();
        $this->snapshotFor(CarbonImmutable::now()->subDays(4));

        $this->get('/settings/status')
            ->assertOk()
            ->assertSee('No recent daily snapshot');
    }

    /**
     * Yesterday's snapshot is not stale: the scheduled run is at 09:10 UTC, so
     * between midnight and then the newest one is legitimately yesterday's.
     * Warning here would cry wolf for nine hours every night.
     */
    public function test_yesterdays_snapshot_is_not_stale(): void
    {
        $this->signInAdmin();
        $this->snapshotFor(CarbonImmutable::now()->subDay());

        $this->get('/settings/status')
            ->assertOk()
            ->assertDontSee('No recent daily snapshot');
    }

    public function test_the_nav_offers_the_page_to_admins_only(): void
    {
        $this->signInAdmin();
        $this->get('/dashboard')->assertOk()->assertSee('System status');

        $this->signIn();
        $this->get('/dashboard')->assertOk()->assertDontSee('System status');
    }

    /**
     * The state file the backup sidecar writes. Tests that want it absent point
     * the config at a path that does not exist rather than deleting a file,
     * because the interesting case is a host whose compose file never carried
     * the volume at all.
     */
    private function writeBackupState(array $data): void
    {
        $path = sys_get_temp_dir().'/finuoso-page-backup-'.getmypid().'.json';
        file_put_contents($path, json_encode($data + ['schema' => 1]));
        config(['finuoso.status.backup.state_path' => $path]);
    }

    protected function tearDown(): void
    {
        @unlink(sys_get_temp_dir().'/finuoso-page-backup-'.getmypid().'.json');
        parent::tearDown();
    }

    public function test_the_page_says_nothing_about_backups_where_none_are_declared(): void
    {
        $this->signInAdmin();
        config(['finuoso.status.backup.state_path' => '']);

        $this->get('/settings/status')
            ->assertOk()
            ->assertSee('not reported')
            ->assertDontSee('No backup has been reported.');
    }

    /**
     * The case this whole feature is for: docker-compose.prod.yml is a host-side
     * file, so a backup-state volume that never reached the host means no backup
     * is running and nothing anywhere would otherwise say so.
     */
    public function test_it_warns_when_a_declared_backup_has_never_been_reported(): void
    {
        $this->signInAdmin();
        config(['finuoso.status.backup.state_path' => '/nonexistent/backup-status.json']);

        $this->get('/settings/status')
            ->assertOk()
            ->assertSee('No backup has been reported.')
            ->assertSee('alert-danger', escape: false);
    }

    public function test_it_warns_when_the_backup_has_stopped(): void
    {
        $this->signInAdmin();
        $this->writeBackupState(['last_success_at' => CarbonImmutable::now()->subDays(3)->toIso8601String()]);

        $this->get('/settings/status')
            ->assertOk()
            ->assertSee('has not been backed up successfully in over 48 hours')
            ->assertSee('alert-danger', escape: false);
    }

    public function test_a_healthy_backup_raises_no_banner(): void
    {
        $this->signInAdmin();
        $this->writeBackupState(['last_success_at' => CarbonImmutable::now()->subHours(4)->toIso8601String()]);

        $this->get('/settings/status')
            ->assertOk()
            ->assertDontSee('No backup has been reported.')
            ->assertDontSee('has not been backed up successfully');
    }

    public function test_a_stale_offsite_copy_is_a_warning_rather_than_a_failure(): void
    {
        $this->signInAdmin();
        $this->writeBackupState([
            'last_success_at' => CarbonImmutable::now()->subHours(4)->toIso8601String(),
            'offsite' => ['enabled' => true, 'last_success_at' => CarbonImmutable::now()->subDays(5)->toIso8601String()],
        ]);

        $this->get('/settings/status')
            ->assertOk()
            ->assertSee('no copy has reached the offsite remote');
    }

    /** The never-500 contract, end to end. */
    public function test_the_page_survives_a_malformed_state_file(): void
    {
        $this->signInAdmin();
        $path = sys_get_temp_dir().'/finuoso-page-backup-'.getmypid().'.json';
        file_put_contents($path, '{ not json');
        config(['finuoso.status.backup.state_path' => $path]);

        $this->get('/settings/status')
            ->assertOk()
            ->assertSee('not readable as JSON');
    }

    /** The error text is written by a shell script and printed on an admin page. */
    public function test_the_backup_scripts_error_text_is_escaped(): void
    {
        $this->signInAdmin();
        $this->writeBackupState([
            'last_success_at' => CarbonImmutable::now()->subDays(3)->toIso8601String(),
            'last_error' => '<script>alert(1)</script>',
        ]);

        $this->get('/settings/status')
            ->assertOk()
            ->assertDontSee('<script>alert(1)</script>', escape: false);
    }
}
