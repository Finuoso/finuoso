<?php

namespace App\Services;

use App\Enums\BackupStateProblem;
use App\Support\BackupHealth;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;
use Throwable;

/**
 * Reads the backup sidecar's heartbeat file and turns it into a BackupHealth.
 * The DatabaseInspector shape, for the same reason: a Services class that reads
 * the outside world and hands back a Support value object. See
 * docs/backup-rules.md.
 *
 * **It never throws.** DatabaseInspector's own degraded path argues that a
 * status page which 500s because it could not take a reading is worse than one
 * reporting nothing; here it is sharper still, because the page an operator
 * opens when the backups are broken is the very page a broken state file would
 * break. Every failure — absent, unreadable, malformed, or a schema this
 * release does not know — comes back as an unreported BackupHealth carrying the
 * reason.
 *
 * **It takes no argument and reads nothing from a request.** The path comes
 * from config only, so there is no traversal surface to get wrong later.
 */
class BackupInspector
{
    /**
     * The only state-file schema this release understands.
     *
     * Refusing an unknown one is a rollback guard rather than pedantry:
     * production is pinned to an image tag and rolls back independently of
     * nothing — app and sidecar ship together — but a host that has rolled the
     * stack back will have an older app reading a newer file, and it must say
     * so rather than read v2 fields as though they were v1. Additive optional
     * keys do not bump this; a key whose meaning changes does.
     */
    private const SCHEMA = 1;

    /**
     * How much of the sidecar's error message is kept. These are shell-produced
     * strings of unbounded length that end up in an HTML page and an email;
     * AlertOnFailedJob caps exception messages for the same reason. backup.sh
     * also clips before writing, so this is the second of two.
     */
    private const ERROR_LIMIT = 500;

    public function inspect(): BackupHealth
    {
        $now = CarbonImmutable::now();
        $path = (string) config('finuoso.status.backup.state_path', '');
        $maxAge = (int) config('finuoso.status.backup.max_age_hours', 48);
        $verifyMaxAge = (int) config('finuoso.status.backup.verify_max_age_days', 9);

        $unreported = fn (BackupStateProblem $problem) => BackupHealth::unreported(
            $now, $problem, $path === '' ? null : $path, $maxAge, $verifyMaxAge,
        );

        if ($path === '') {
            return $unreported(BackupStateProblem::NotConfigured);
        }

        try {
            if (! is_file($path)) {
                return $unreported(BackupStateProblem::Missing);
            }

            if (! is_readable($path)) {
                return $unreported(BackupStateProblem::Unreadable);
            }

            $raw = @file_get_contents($path);

            if ($raw === false) {
                return $unreported(BackupStateProblem::Unreadable);
            }

            $data = json_decode($raw, true);

            if (! is_array($data)) {
                return $unreported(BackupStateProblem::Malformed);
            }

            if (($data['schema'] ?? null) !== self::SCHEMA) {
                return $unreported(BackupStateProblem::UnknownSchema);
            }

            return $this->hydrate($now, $path, $data, $maxAge, $verifyMaxAge);
        } catch (Throwable $e) {
            // Reported so it is not silent, degraded so the page still renders.
            report($e);

            return $unreported(BackupStateProblem::Malformed);
        }
    }

    /** @param array<string, mixed> $data */
    private function hydrate(
        CarbonImmutable $now,
        string $path,
        array $data,
        int $maxAge,
        int $verifyMaxAge,
    ): BackupHealth {
        $offsite = is_array($data['offsite'] ?? null) ? $data['offsite'] : [];
        $verify = is_array($data['verify'] ?? null) ? $data['verify'] : [];

        return BackupHealth::make(
            readAt: $now,
            path: $path,
            maxAgeHours: $maxAge,
            verifyMaxAgeDays: $verifyMaxAge,
            lastAttemptAt: $this->time($data['last_attempt_at'] ?? null),
            lastSuccessAt: $this->time($data['last_success_at'] ?? null),
            lastError: $this->text($data['last_error'] ?? null),
            lastErrorAt: $this->time($data['last_error_at'] ?? null),
            consecutiveFailures: (int) ($data['consecutive_failures'] ?? 0),
            runSeconds: $this->int($data['run_seconds'] ?? null),
            dumpBytes: $this->float($data['dump_bytes'] ?? null),
            localCopies: $this->int($data['local_copies'] ?? null),
            localBytes: $this->float($data['local_bytes'] ?? null),
            offsiteEnabled: (bool) ($offsite['enabled'] ?? false),
            offsiteLastSuccessAt: $this->time($offsite['last_success_at'] ?? null),
            offsiteError: $this->text($offsite['last_error'] ?? null),
            remoteCopies: $this->int($offsite['remote_copies'] ?? null),
            verifyEnabled: (bool) ($verify['enabled'] ?? false),
            verifyLastRunAt: $this->time($verify['last_run_at'] ?? null),
            verifyLastSuccessAt: $this->time($verify['last_success_at'] ?? null),
            verifyError: $this->text($verify['last_error'] ?? null),
            verifyTables: $this->int($verify['tables'] ?? null),
            verifyRowsSampled: $this->int($verify['rows_sampled'] ?? null),
            // Absent, or anything but a real boolean, is "the sidecar did not say".
            encrypted: is_bool($data['encrypted'] ?? null) ? $data['encrypted'] : null,
        );
    }

    /**
     * An unparseable timestamp is a malformed file, not a null figure — the
     * caller's catch turns it into BackupStateProblem::Malformed rather than
     * letting a half-read state file render as a partly healthy backup.
     */
    private function time(mixed $value): ?CarbonImmutable
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        return CarbonImmutable::parse($value);
    }

    private function text(mixed $value): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        return Str::limit($value, self::ERROR_LIMIT);
    }

    private function int(mixed $value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }

    private function float(mixed $value): ?float
    {
        return is_numeric($value) ? (float) $value : null;
    }
}
