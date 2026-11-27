<?php

namespace Tests\Unit;

use App\Enums\BackupStateProblem;
use App\Services\BackupInspector;
use Tests\TestCase;

/**
 * The contract that matters here is that nothing throws: the page an operator
 * opens when backups are broken is the page a broken state file would break.
 *
 * BackupStateProblem::Unreadable is deliberately not exercised through the
 * filesystem. The dev container and CI both run the test process as root, and
 * root ignores permission bits — a chmod 000 fixture is still readable, so the
 * test would pass while testing nothing at all. That branch is covered where it
 * is decidable, in BackupHealthTest and the enum itself.
 */
class BackupInspectorTest extends TestCase
{
    private string $path;

    protected function setUp(): void
    {
        parent::setUp();

        $this->path = sys_get_temp_dir().'/finuoso-backup-state-'.getmypid().'.json';
        config(['finuoso.status.backup.state_path' => $this->path]);
    }

    protected function tearDown(): void
    {
        @unlink($this->path);
        parent::tearDown();
    }

    private function write(mixed $contents): void
    {
        file_put_contents($this->path, is_string($contents) ? $contents : json_encode($contents));
    }

    private function inspect()
    {
        return app(BackupInspector::class)->inspect();
    }

    public function test_a_blank_path_reports_nothing_rather_than_warning(): void
    {
        config(['finuoso.status.backup.state_path' => '']);

        $this->assertSame(BackupStateProblem::NotConfigured, $this->inspect()->problem);
    }

    public function test_a_missing_file_is_reported_not_thrown(): void
    {
        @unlink($this->path);

        $this->assertSame(BackupStateProblem::Missing, $this->inspect()->problem);
    }

    public function test_malformed_json_degrades_to_a_reported_state(): void
    {
        $this->write('{ not json');

        $this->assertSame(BackupStateProblem::Malformed, $this->inspect()->problem);
    }

    public function test_an_empty_file_is_not_a_healthy_backup(): void
    {
        $this->write('');

        $this->assertSame(BackupStateProblem::Malformed, $this->inspect()->problem);
    }

    /**
     * A rollback guard. This host may run an older application than the sidecar
     * beside it, and reading a newer file's fields as though they were this
     * schema's is how a confident wrong figure reaches the page.
     */
    public function test_a_schema_this_release_does_not_know_is_refused(): void
    {
        $this->write(['schema' => 2, 'last_success_at' => now()->toIso8601String()]);

        $health = $this->inspect();

        $this->assertSame(BackupStateProblem::UnknownSchema, $health->problem);
        $this->assertNull($health->lastSuccessAt);
    }

    public function test_a_missing_schema_key_is_refused(): void
    {
        $this->write(['last_success_at' => now()->toIso8601String()]);

        $this->assertSame(BackupStateProblem::UnknownSchema, $this->inspect()->problem);
    }

    public function test_a_healthy_file_is_read_whole(): void
    {
        $this->write([
            'schema' => 1,
            'last_attempt_at' => now()->subMinutes(11)->toIso8601String(),
            'last_success_at' => now()->subMinutes(10)->toIso8601String(),
            'last_error' => null,
            'consecutive_failures' => 0,
            'run_seconds' => 24,
            'dump_bytes' => 4_185_233,
            'local_copies' => 14,
            'local_bytes' => 58_000_000,
            'offsite' => ['enabled' => true, 'last_success_at' => now()->subMinutes(9)->toIso8601String(), 'remote_copies' => 97],
            'verify' => ['enabled' => true, 'last_success_at' => now()->subDays(2)->toIso8601String(), 'tables' => 47, 'rows_sampled' => 128_341],
        ]);

        $health = $this->inspect();

        $this->assertTrue($health->isReported());
        $this->assertSame(24, $health->runSeconds);
        $this->assertSame(4_185_233.0, $health->dumpBytes);
        $this->assertSame(14, $health->localCopies);
        $this->assertTrue($health->offsiteEnabled);
        $this->assertSame(97, $health->remoteCopies);
        $this->assertSame(47, $health->verifyTables);
        $this->assertFalse($health->needsAttention());
    }

    public function test_an_unparseable_timestamp_does_not_throw(): void
    {
        $this->write(['schema' => 1, 'last_success_at' => 'yesterday-ish']);

        $this->assertSame(BackupStateProblem::Malformed, $this->inspect()->problem);
    }

    public function test_a_long_error_is_truncated(): void
    {
        $this->write(['schema' => 1, 'last_error' => str_repeat('x', 5000)]);

        $this->assertLessThanOrEqual(505, strlen($this->inspect()->lastError));
    }

    public function test_absent_optional_keys_default_rather_than_throw(): void
    {
        $this->write(['schema' => 1]);

        $health = $this->inspect();

        $this->assertTrue($health->isReported());
        $this->assertNull($health->lastSuccessAt);
        $this->assertNull($health->dumpBytes);
        $this->assertSame(0, $health->consecutiveFailures);
        $this->assertFalse($health->offsiteEnabled);
        // Reported, and reporting that it has never succeeded.
        $this->assertTrue($health->looksStalled());
    }

    public function test_encryption_is_read_only_when_it_is_a_real_boolean(): void
    {
        $now = now()->toIso8601String();

        $this->write(['schema' => 1, 'last_success_at' => $now, 'encrypted' => false]);
        $this->assertFalse($this->inspect()->encrypted);
        $this->assertTrue($this->inspect()->keptUnencrypted());

        $this->write(['schema' => 1, 'last_success_at' => $now, 'encrypted' => true]);
        $this->assertTrue($this->inspect()->encrypted);

        // An older sidecar sends nothing, and a mangled value is not a claim either.
        foreach ([[], ['encrypted' => 'no'], ['encrypted' => 0], ['encrypted' => null]] as $extra) {
            $this->write(['schema' => 1, 'last_success_at' => $now] + $extra);
            $this->assertNull($this->inspect()->encrypted);
            $this->assertFalse($this->inspect()->keptUnencrypted());
        }
    }
}
