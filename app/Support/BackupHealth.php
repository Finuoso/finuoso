<?php

namespace App\Support;

use App\Enums\BackupStateProblem;
use App\Enums\LimitState;
use Carbon\CarbonImmutable;

/**
 * What the backup sidecar last said about itself — see App\Services\BackupInspector
 * and docs/backup-rules.md.
 *
 * **Nothing here is measured by this application.** The dump, its encryption,
 * its offsite copy and the weekly restore drill all happen in a separate
 * container with no PHP in it; this object is a reading of the heartbeat file
 * that container writes, and the page says so out loud rather than implying the
 * app verified anything.
 *
 * Deliberately flat, with `offsite`/`verify` prefixes rather than two nested
 * value objects. Three classes for one panel is machinery this repo declines
 * elsewhere, and DatabaseHealth is flat at eleven properties. A third leg is
 * the moment to reconsider, not before.
 *
 * `readAt` is a property rather than an argument to looksStalled(), because the
 * report is cached for up to a minute and a figure that answered from
 * CarbonImmutable::now() would disagree with the `generatedAt` stamp printed
 * beside it. Stamping the reading with the moment it was taken also lets the
 * unit tests assert the thresholds without travelling the clock.
 */
final class BackupHealth
{
    private function __construct(
        public readonly CarbonImmutable $readAt,
        public readonly ?BackupStateProblem $problem,
        public readonly ?string $path,
        public readonly ?CarbonImmutable $lastAttemptAt,
        public readonly ?CarbonImmutable $lastSuccessAt,
        public readonly ?string $lastError,
        public readonly ?CarbonImmutable $lastErrorAt,
        public readonly int $consecutiveFailures,
        public readonly ?int $runSeconds,
        public readonly ?float $dumpBytes,
        public readonly ?int $localCopies,
        public readonly ?float $localBytes,
        public readonly bool $offsiteEnabled,
        public readonly ?CarbonImmutable $offsiteLastSuccessAt,
        public readonly ?string $offsiteError,
        public readonly ?int $remoteCopies,
        public readonly bool $verifyEnabled,
        public readonly ?CarbonImmutable $verifyLastRunAt,
        public readonly ?CarbonImmutable $verifyLastSuccessAt,
        public readonly ?string $verifyError,
        public readonly ?int $verifyTables,
        public readonly ?int $verifyRowsSampled,
        public readonly int $maxAgeHours,
        public readonly int $verifyMaxAgeDays,
        /**
         * Whether the sidecar is encrypting what it keeps. Three-valued on purpose:
         * `null` is a sidecar that did not say (one older than this key), and only
         * an explicit `false` is a warning — otherwise rolling back to an older
         * image would raise an alarm about a backup that is perfectly encrypted.
         */
        public readonly ?bool $encrypted = null,
    ) {}

    /**
     * A reading taken from a state file this app understood.
     *
     * Every optional figure stays null rather than defaulting to zero.
     * StatusReporter::CACHE_VERSION's docblock names the reason: a missing key
     * rendered as a zero looks like a real reading, and `0 B` beside a green
     * tick is the worst possible output for the worst possible state.
     */
    public static function make(
        CarbonImmutable $readAt,
        string $path,
        int $maxAgeHours,
        int $verifyMaxAgeDays,
        ?CarbonImmutable $lastAttemptAt = null,
        ?CarbonImmutable $lastSuccessAt = null,
        ?string $lastError = null,
        ?CarbonImmutable $lastErrorAt = null,
        int $consecutiveFailures = 0,
        ?int $runSeconds = null,
        ?float $dumpBytes = null,
        ?int $localCopies = null,
        ?float $localBytes = null,
        bool $offsiteEnabled = false,
        ?CarbonImmutable $offsiteLastSuccessAt = null,
        ?string $offsiteError = null,
        ?int $remoteCopies = null,
        bool $verifyEnabled = false,
        ?CarbonImmutable $verifyLastRunAt = null,
        ?CarbonImmutable $verifyLastSuccessAt = null,
        ?string $verifyError = null,
        ?int $verifyTables = null,
        ?int $verifyRowsSampled = null,
        ?bool $encrypted = null,
    ): self {
        return new self(
            $readAt, null, $path, $lastAttemptAt, $lastSuccessAt, $lastError, $lastErrorAt,
            $consecutiveFailures, $runSeconds, $dumpBytes, $localCopies, $localBytes,
            $offsiteEnabled, $offsiteLastSuccessAt, $offsiteError, $remoteCopies,
            $verifyEnabled, $verifyLastRunAt, $verifyLastSuccessAt, $verifyError,
            $verifyTables, $verifyRowsSampled, $maxAgeHours, $verifyMaxAgeDays, $encrypted,
        );
    }

    /** A reading that could not be taken, and the reason. */
    public static function unreported(
        CarbonImmutable $readAt,
        BackupStateProblem $problem,
        ?string $path,
        int $maxAgeHours,
        int $verifyMaxAgeDays,
    ): self {
        return new self(
            $readAt, $problem, $path, null, null, null, null, 0, null, null, null, null,
            false, null, null, null, false, null, null, null, null, null,
            $maxAgeHours, $verifyMaxAgeDays,
        );
    }

    /** Whether this deployment claims to back anything up at all. */
    public function isConfigured(): bool
    {
        return $this->problem !== BackupStateProblem::NotConfigured;
    }

    /** Whether a state file was read and understood. */
    public function isReported(): bool
    {
        return $this->problem === null;
    }

    /**
     * A run failed and no later run has succeeded.
     *
     * `consecutiveFailures` is the sidecar's own counter and the timestamps are
     * the fallback, because a sidecar that has lost its carried state after a
     * restart still knows when it last failed and last succeeded.
     */
    public function isFailing(): bool
    {
        if (! $this->isReported()) {
            return false;
        }

        if ($this->consecutiveFailures > 0) {
            return true;
        }

        return $this->lastErrorAt !== null
            && ($this->lastSuccessAt === null || $this->lastErrorAt->gt($this->lastSuccessAt));
    }

    /**
     * An attempt is under way, or a container was killed part-way through one.
     *
     * The sidecar writes `last_attempt_at` before it starts work precisely so
     * this is distinguishable from a failure — a restart during the nightly
     * dump would otherwise paint a red banner over a backup that is running.
     */
    public function runInProgress(): bool
    {
        return $this->isReported()
            && $this->lastAttemptAt !== null
            && ($this->lastSuccessAt === null || $this->lastAttemptAt->gt($this->lastSuccessAt))
            && ($this->lastErrorAt === null || $this->lastAttemptAt->gt($this->lastErrorAt));
    }

    /**
     * Whether the dump itself has stopped happening — the reading this whole
     * feature exists to produce.
     *
     * **48 hours, not 24.** The dump runs once a day at a fixed hour, so a
     * perfectly healthy reading taken shortly before tonight's run is already
     * close to 24 hours old; a 24-hour ceiling would fire every single night on
     * a working system. That is the same cry-wolf StatusReport::schedulerLooksStalled()
     * avoids by testing against *yesterday* rather than today. 48 is exactly one
     * missed night, and the phrasing the failed-jobs ceiling already uses fits:
     * one skipped dump is a thing that happened, two is a thing that is happening.
     *
     * Configurable because the cadence is a fact about this deployment, the same
     * reason the limit ceilings live in config while LimitWatch's 75/90 do not.
     */
    public function looksStalled(): bool
    {
        if (! $this->isConfigured()) {
            return false;
        }

        if (! $this->isReported()) {
            return true;
        }

        return $this->lastSuccessAt === null
            || $this->lastSuccessAt->lt($this->readAt->subHours($this->maxAgeHours));
    }

    /**
     * The upload shares the dump's cadence — it happens inside the same run —
     * so it deliberately has no ceiling of its own. A second setting would be
     * two numbers that have to be kept equal.
     */
    public function offsiteLooksStalled(): bool
    {
        if (! $this->isReported() || ! $this->offsiteEnabled) {
            return false;
        }

        return $this->offsiteLastSuccessAt === null
            || $this->offsiteLastSuccessAt->lt($this->readAt->subHours($this->maxAgeHours));
    }

    /**
     * Keyed on the last *successful* drill, never on the last run.
     *
     * A restore drill that ran and failed is strictly worse than one that did
     * not run, so reading `last_run_at` would report the failing case as the
     * healthy one — the single reading a restore drill exists to prevent.
     */
    public function verifyLooksStalled(): bool
    {
        if (! $this->isReported() || ! $this->verifyEnabled) {
            return false;
        }

        return $this->verifyLastSuccessAt === null
            || $this->verifyLastSuccessAt->lt($this->readAt->subDays($this->verifyMaxAgeDays));
    }

    /**
     * The sidecar says it is keeping unencrypted copies on this host — no
     * BACKUP_AGE_RECIPIENTS — and, for that reason, sending nothing offsite.
     *
     * Needed because the backup is on by default for a SQLite install, so "no key
     * yet" is the ordinary first state rather than a misconfiguration somebody
     * chose, and a run in that state is a success: it never counts as a failure,
     * which is what would otherwise have surfaced it. Only an explicit `false`
     * counts; see the property.
     */
    public function keptUnencrypted(): bool
    {
        return $this->isReported() && $this->encrypted === false;
    }

    public function needsAttention(): bool
    {
        return $this->looksStalled()
            || $this->isFailing()
            || $this->offsiteLooksStalled()
            || $this->verifyLooksStalled()
            || $this->keptUnencrypted();
    }

    public function state(): LimitState
    {
        if ($this->problem !== null) {
            return $this->problem->state();
        }

        if ($this->looksStalled()) {
            return LimitState::Critical;
        }

        return $this->needsAttention() ? LimitState::Watch : LimitState::Ok;
    }

    /**
     * The one sentence the banner, the digest and the console all lead with, or
     * null when there is nothing to say. Ordered worst-first: a stalled dump
     * outranks a stalled upload, which outranks an overdue drill.
     */
    public function headline(): ?string
    {
        if (! $this->isConfigured()) {
            return null;
        }

        if (! $this->isReported()) {
            return 'No backup has been reported.';
        }

        if ($this->looksStalled()) {
            return 'The database has not been backed up successfully in over '
                .$this->maxAgeHours.' hours.';
        }

        if ($this->isFailing()) {
            return $this->consecutiveFailures > 1
                ? 'The last '.$this->consecutiveFailures.' backup runs failed.'
                : 'The last backup run failed.';
        }

        if ($this->offsiteLooksStalled()) {
            return 'The backup is running, but no copy has reached the offsite remote.';
        }

        if ($this->verifyLooksStalled()) {
            return 'No restore drill has succeeded in over '.$this->verifyMaxAgeDays.' days.';
        }

        if ($this->keptUnencrypted()) {
            return 'Backups are being kept on this host without encryption, and none are sent offsite. '
                .'Set BACKUP_AGE_RECIPIENTS to a public key to encrypt them.';
        }

        return null;
    }

    /**
     * Clamped at zero. A sidecar whose clock runs ahead of this container's
     * would otherwise produce a negative age, which a LimitWatch renders as a
     * negative bar — the same reason Bytes::human() refuses to go below zero.
     */
    public function hoursSinceSuccess(): ?float
    {
        if ($this->lastSuccessAt === null) {
            return null;
        }

        return max(0.0, $this->lastSuccessAt->diffInMinutes($this->readAt) / 60);
    }

    public function daysSinceVerify(): ?float
    {
        if ($this->verifyLastSuccessAt === null) {
            return null;
        }

        return max(0.0, $this->verifyLastSuccessAt->diffInHours($this->readAt) / 24);
    }

    /**
     * The receipt stored in status_snapshots.payload, alongside the database's.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'problem' => $this->problem?->value,
            'last_attempt_at' => $this->lastAttemptAt?->toIso8601String(),
            'last_success_at' => $this->lastSuccessAt?->toIso8601String(),
            'last_error' => $this->lastError,
            'consecutive_failures' => $this->consecutiveFailures,
            'run_seconds' => $this->runSeconds,
            'dump_bytes' => $this->dumpBytes,
            'local_copies' => $this->localCopies,
            'local_bytes' => $this->localBytes,
            'offsite_enabled' => $this->offsiteEnabled,
            'offsite_last_success_at' => $this->offsiteLastSuccessAt?->toIso8601String(),
            'remote_copies' => $this->remoteCopies,
            'verify_enabled' => $this->verifyEnabled,
            'verify_last_success_at' => $this->verifyLastSuccessAt?->toIso8601String(),
            'verify_tables' => $this->verifyTables,
            'verify_rows_sampled' => $this->verifyRowsSampled,
            'encrypted' => $this->encrypted,
        ];
    }
}
