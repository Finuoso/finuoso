<?php

namespace Tests\Feature;

use App\Enums\LimitState;
use App\Models\StatusSnapshot;
use App\Models\User;
use App\Services\StatusReporter;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StatusReporterTest extends TestCase
{
    use RefreshDatabase;

    private function snapshot(int $daysAgo, int $bytes): void
    {
        StatusSnapshot::create([
            'captured_on' => CarbonImmutable::now()->subDays($daysAgo)->toDateString(),
            'database_bytes' => $bytes,
        ]);
    }

    public function test_growth_needs_two_snapshots(): void
    {
        $this->snapshot(0, 1_000_000);

        $this->assertNull(app(StatusReporter::class)->report()->bytesPerDay7);
    }

    public function test_growth_is_bytes_per_day_between_the_snapshots(): void
    {
        $this->snapshot(6, 1_000_000);
        $this->snapshot(0, 1_600_000);

        // 600,000 bytes over the six days between the two readings.
        $this->assertSame(100_000.0, app(StatusReporter::class)->report()->bytesPerDay7);
    }

    /**
     * The rate is divided by the real span between the two rows, not by the
     * requested window. A gap in the series — the scheduler was down, the host
     * was rebooted — would otherwise divide a week of growth by thirty days and
     * report a quarter of the true rate, understating exactly the situation the
     * figure exists to warn about.
     */
    public function test_a_gap_in_the_series_does_not_understate_the_rate(): void
    {
        // Nothing recorded for the first three weeks of the window.
        $this->snapshot(6, 1_000_000);
        $this->snapshot(0, 1_600_000);

        $report = app(StatusReporter::class)->report();

        $this->assertSame(100_000.0, $report->bytesPerDay30);
    }

    public function test_it_reports_aggregate_counts_only(): void
    {
        User::factory()->count(4)->create();

        $report = app(StatusReporter::class)->report();

        $this->assertSame(4, $report->usersTotal);
        $this->assertSame(4, $report->usersToday);
    }

    /**
     * The page's short cache exists only to stop a reload re-running
     * information_schema. It must never be so aggressive that an operator
     * cannot get a fresh reading, so the report carries the moment it was made
     * and the console path skips the cache entirely.
     */
    public function test_the_cache_can_be_dropped(): void
    {
        $reporter = app(StatusReporter::class);

        $first = $reporter->cached();
        $this->assertSame($first->generatedAt, $reporter->cached()->generatedAt);

        $reporter->forget();
        $this->assertNotSame($first->generatedAt, $reporter->cached()->generatedAt);
    }

    private function writeBackupState(array $data): string
    {
        $path = sys_get_temp_dir().'/finuoso-reporter-backup-'.getmypid().'.json';
        file_put_contents($path, json_encode($data + ['schema' => 1]));
        config(['finuoso.status.backup.state_path' => $path]);

        return $path;
    }

    /**
     * The finding this test exists to pin: an unreported backup produces no
     * LimitWatch, because LimitWatch::$value is a non-nullable float and both
     * ways of inventing one are wrong — zero is the greenest reading for the
     * worst state, and a sentinel is a fabricated number the page would print.
     *
     * The consequence is that worstLimitState() stays Ok, which is why
     * overallState() exists and why the digest's subject reads from it. Anyone
     * later "fixing" limits() by giving the watch a sentinel value breaks this.
     */
    public function test_an_unreported_backup_emits_no_limit_watch(): void
    {
        config(['finuoso.status.backup.state_path' => '/nonexistent/backup-status.json']);

        $report = app(StatusReporter::class)->report();

        $this->assertSame([], array_values(array_filter(
            $report->limits,
            fn ($limit) => str_contains($limit->name, 'backup'),
        )));

        $this->assertSame(LimitState::Ok, $report->worstLimitState());
        $this->assertSame(LimitState::Critical, $report->overallState());
    }

    public function test_a_reported_backup_is_watched_against_its_ceiling(): void
    {
        $path = $this->writeBackupState([
            'last_success_at' => CarbonImmutable::now()->subHours(40)->toIso8601String(),
        ]);

        $report = app(StatusReporter::class)->report();

        $watch = collect($report->limits)->firstWhere('name', 'Hours since the last successful backup');

        $this->assertNotNull($watch);
        $this->assertSame(48.0, $watch->ceiling);
        $this->assertSame(LimitState::Watch, $watch->state());

        @unlink($path);
    }

    public function test_a_healthy_backup_leaves_the_overall_state_alone(): void
    {
        $path = $this->writeBackupState([
            'last_success_at' => CarbonImmutable::now()->subHours(3)->toIso8601String(),
        ]);

        $this->assertSame(LimitState::Ok, app(StatusReporter::class)->report()->overallState());

        @unlink($path);
    }
}
