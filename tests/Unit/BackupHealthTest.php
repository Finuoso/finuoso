<?php

namespace Tests\Unit;

use App\Enums\BackupStateProblem;
use App\Enums\LimitState;
use App\Support\BackupHealth;
use Carbon\CarbonImmutable;
use Tests\TestCase;

/**
 * The thresholds and the never-reported case. No database and no clock travel:
 * BackupHealth carries the moment its reading was taken, so every boundary here
 * is asserted by moving the fixture rather than the clock.
 */
class BackupHealthTest extends TestCase
{
    private CarbonImmutable $now;

    protected function setUp(): void
    {
        parent::setUp();
        $this->now = CarbonImmutable::parse('2026-09-13 09:00:00');
    }

    private function reported(
        ?int $successHoursAgo = 3,
        int $consecutiveFailures = 0,
        ?int $errorHoursAgo = null,
        ?int $attemptHoursAgo = null,
        bool $offsiteEnabled = false,
        ?int $offsiteHoursAgo = null,
        bool $verifyEnabled = false,
        ?int $verifyRunDaysAgo = null,
        ?int $verifySuccessDaysAgo = null,
        ?bool $encrypted = null,
    ): BackupHealth {
        return BackupHealth::make(
            readAt: $this->now,
            path: '/var/backup-state/backup-status.json',
            maxAgeHours: 48,
            verifyMaxAgeDays: 9,
            lastAttemptAt: $attemptHoursAgo === null ? null : $this->now->subHours($attemptHoursAgo),
            lastSuccessAt: $successHoursAgo === null ? null : $this->now->subHours($successHoursAgo),
            lastError: $errorHoursAgo === null ? null : 'it broke',
            lastErrorAt: $errorHoursAgo === null ? null : $this->now->subHours($errorHoursAgo),
            consecutiveFailures: $consecutiveFailures,
            dumpBytes: 4_185_233.0,
            localCopies: 14,
            offsiteEnabled: $offsiteEnabled,
            offsiteLastSuccessAt: $offsiteHoursAgo === null ? null : $this->now->subHours($offsiteHoursAgo),
            verifyEnabled: $verifyEnabled,
            verifyLastRunAt: $verifyRunDaysAgo === null ? null : $this->now->subDays($verifyRunDaysAgo),
            verifyLastSuccessAt: $verifySuccessDaysAgo === null ? null : $this->now->subDays($verifySuccessDaysAgo),
            verifyTables: $verifySuccessDaysAgo === null ? null : 47,
            encrypted: $encrypted,
        );
    }

    private function unreported(BackupStateProblem $problem): BackupHealth
    {
        return BackupHealth::unreported($this->now, $problem, '/var/backup-state/backup-status.json', 48, 9);
    }

    public function test_last_nights_dump_is_not_stale(): void
    {
        $this->assertFalse($this->reported(successHoursAgo: 20)->looksStalled());
        $this->assertSame(LimitState::Ok, $this->reported(successHoursAgo: 20)->state());
    }

    /**
     * The threshold is one missed night, not one missed run. A 24-hour ceiling
     * would fire every evening on a perfectly healthy system, since the dump is
     * daily and a reading taken shortly before tonight's run is legitimately
     * almost a day old.
     */
    public function test_the_ceiling_is_one_missed_night(): void
    {
        $this->assertFalse($this->reported(successHoursAgo: 47)->looksStalled());
        $this->assertTrue($this->reported(successHoursAgo: 49)->looksStalled());
        $this->assertSame(LimitState::Critical, $this->reported(successHoursAgo: 49)->state());
    }

    public function test_a_declared_backup_that_never_reported_is_stale(): void
    {
        $health = $this->unreported(BackupStateProblem::Missing);

        $this->assertTrue($health->looksStalled());
        $this->assertSame(LimitState::Critical, $health->state());
        $this->assertNotNull($health->headline());
    }

    /**
     * Dev, CI and a fresh clone. A permanent red banner about a sidecar that was
     * never meant to exist teaches the reader to ignore banners.
     */
    public function test_a_deployment_that_never_declared_backups_is_silent(): void
    {
        $health = $this->unreported(BackupStateProblem::NotConfigured);

        $this->assertFalse($health->isConfigured());
        $this->assertFalse($health->looksStalled());
        $this->assertFalse($health->needsAttention());
        $this->assertSame(LimitState::Ok, $health->state());
        $this->assertNull($health->headline());
    }

    /**
     * `0 B` beside a green tick is the worst possible output for the worst
     * possible state — StatusReporter::CACHE_VERSION's docblock names this
     * exact failure.
     */
    public function test_nothing_reported_renders_as_nothing_rather_than_zero(): void
    {
        $health = $this->unreported(BackupStateProblem::Missing);

        $this->assertNull($health->lastSuccessAt);
        $this->assertNull($health->dumpBytes);
        $this->assertNull($health->localCopies);
        $this->assertNull($health->hoursSinceSuccess());
    }

    public function test_an_offsite_copy_that_is_switched_off_is_not_a_stale_one(): void
    {
        $this->assertFalse($this->reported(offsiteEnabled: false)->offsiteLooksStalled());
    }

    public function test_a_stale_offsite_copy_is_a_watch_rather_than_a_failure(): void
    {
        $health = $this->reported(offsiteEnabled: true, offsiteHoursAgo: 96);

        $this->assertFalse($health->looksStalled());
        $this->assertTrue($health->offsiteLooksStalled());
        $this->assertSame(LimitState::Watch, $health->state());
    }

    /**
     * A drill that ran and failed is strictly worse than one that did not run.
     * Keying the check on last_run_at would report the failing case as healthy,
     * which is the single reading a restore drill exists to prevent.
     */
    public function test_a_drill_that_ran_and_failed_is_stale(): void
    {
        $health = $this->reported(verifyEnabled: true, verifyRunDaysAgo: 1, verifySuccessDaysAgo: 20);

        $this->assertTrue($health->verifyLooksStalled());
        $this->assertSame(LimitState::Watch, $health->state());
    }

    public function test_a_recent_drill_is_not_stale(): void
    {
        $this->assertFalse(
            $this->reported(verifyEnabled: true, verifyRunDaysAgo: 2, verifySuccessDaysAgo: 2)->verifyLooksStalled(),
        );
    }

    public function test_a_failing_run_is_reported_before_it_becomes_stale(): void
    {
        $health = $this->reported(successHoursAgo: 20, consecutiveFailures: 1, errorHoursAgo: 2);

        $this->assertTrue($health->isFailing());
        $this->assertFalse($health->looksStalled());
        $this->assertSame(LimitState::Watch, $health->state());
        $this->assertSame('The last backup run failed.', $health->headline());
    }

    /**
     * The sidecar writes last_attempt_at before it starts work, so a container
     * killed mid-dump is distinguishable from one that failed.
     */
    public function test_a_run_in_progress_is_not_a_failure(): void
    {
        $health = $this->reported(successHoursAgo: 24, attemptHoursAgo: 0);

        $this->assertTrue($health->runInProgress());
        $this->assertFalse($health->isFailing());
        $this->assertFalse($health->looksStalled());
    }

    /**
     * The sidecar's clock is not this container's. A negative age renders as a
     * negative bar in a LimitWatch.
     */
    public function test_a_clock_ahead_of_ours_does_not_produce_a_negative_age(): void
    {
        $health = BackupHealth::make(
            readAt: $this->now,
            path: '/x',
            maxAgeHours: 48,
            verifyMaxAgeDays: 9,
            lastSuccessAt: $this->now->addHours(2),
        );

        $this->assertSame(0.0, $health->hoursSinceSuccess());
        $this->assertFalse($health->looksStalled());
    }

    public function test_the_receipt_carries_what_a_later_reader_needs(): void
    {
        $receipt = $this->reported(verifyEnabled: true, verifySuccessDaysAgo: 2)->toArray();

        $this->assertArrayHasKey('last_success_at', $receipt);
        $this->assertArrayHasKey('consecutive_failures', $receipt);
        $this->assertArrayHasKey('offsite_enabled', $receipt);
        $this->assertSame(47, $receipt['verify_tables']);
        $this->assertNull($receipt['problem']);
    }

    /**
     * The default install starts with no key, so "unencrypted" is the ordinary
     * first state. A run in that state succeeds, which is exactly why nothing
     * else would have said so.
     */
    public function test_a_backup_kept_without_encryption_asks_for_a_key(): void
    {
        $health = $this->reported(successHoursAgo: 2, encrypted: false);

        $this->assertTrue($health->keptUnencrypted());
        $this->assertTrue($health->needsAttention());
        $this->assertSame(LimitState::Watch, $health->state());
        $this->assertStringContainsString('BACKUP_AGE_RECIPIENTS', (string) $health->headline());
    }

    /**
     * Only an explicit false is a warning. A sidecar older than this key sends
     * nothing, and rolling back to one must not raise an alarm about a backup
     * that is perfectly encrypted.
     */
    public function test_an_unstated_encryption_is_not_a_warning(): void
    {
        foreach ([null, true] as $encrypted) {
            $health = $this->reported(successHoursAgo: 2, encrypted: $encrypted);

            $this->assertFalse($health->keptUnencrypted());
            $this->assertFalse($health->needsAttention());
            $this->assertNull($health->headline());
        }
    }

    public function test_a_stalled_dump_outranks_the_missing_key(): void
    {
        $health = $this->reported(successHoursAgo: 60, encrypted: false);

        $this->assertSame(LimitState::Critical, $health->state());
        $this->assertStringContainsString('has not been backed up', (string) $health->headline());
    }
}
