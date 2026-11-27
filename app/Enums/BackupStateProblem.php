<?php

namespace App\Enums;

/**
 * Why the app is not reading a usable backup heartbeat — see
 * App\Services\BackupInspector and docs/backup-rules.md.
 *
 * An enum rather than a boolean because each of these has a different fix and
 * only one of them is an error at all. The page, the digest and the console all
 * print `sentence()`, so the three surfaces cannot end up describing the same
 * situation differently — the reason StatusReport exists, applied one level
 * down.
 *
 * The backup sidecar writes its state into a small volume mounted read-only
 * into app/queue/scheduler. Everything below is a way that path can be broken
 * while the application itself is perfectly healthy, which is exactly the class
 * of failure this feature exists to make loud.
 */
enum BackupStateProblem: string
{
    /**
     * No path is configured, so this deployment never claimed to back anything
     * up. Dev, the test suite and a fresh clone all land here and must stay
     * silent: a permanent red banner about a sidecar that was never meant to
     * exist teaches the reader to ignore the banner, which costs more than the
     * thing it reports.
     */
    case NotConfigured = 'not_configured';

    /** A path is configured and nothing is there. */
    case Missing = 'missing';

    /** It is there and this process cannot open it. Almost always the mode. */
    case Unreadable = 'unreadable';

    /** It opened and is not JSON this app can use. */
    case Malformed = 'malformed';

    /** It is JSON, carrying a schema this release does not know. */
    case UnknownSchema = 'unknown_schema';

    public function label(): string
    {
        return match ($this) {
            self::NotConfigured => 'Not configured',
            self::Missing => 'Never reported',
            self::Unreadable => 'Unreadable',
            self::Malformed => 'Unreadable',
            self::UnknownSchema => 'Newer than this release',
        };
    }

    /**
     * The one operator-facing sentence every surface prints. Each names the fix
     * rather than the symptom, because the reader of this sentence is looking
     * at it precisely because they do not already know what it means.
     */
    public function sentence(): string
    {
        return match ($this) {
            self::NotConfigured => 'This deployment does not report on its backups. Set BACKUP_STATE_FILE to switch it on.',
            self::Missing => 'The backup service has never written its state file. docker-compose.prod.yml is a host-side file, '
                .'so a backup-state volume that never reached the host means no backup is running at all.',
            self::Unreadable => 'The state file exists but cannot be read. It is written by the backup container as root and read '
                .'here as www-data, so this is almost always its file mode rather than the backup itself.',
            self::Malformed => 'The state file is not readable as JSON. It is rewritten every night, so a single bad read is worth '
                .'re-checking before treating it as a failure.',
            self::UnknownSchema => 'The backup service is newer than this release of the application. Its figures are deliberately '
                .'not shown rather than guessed at — this host has most likely been rolled back.',
        };
    }

    /**
     * Not configured is a configuration; everything else is a backup this
     * installation believes in and is not hearing from.
     */
    public function state(): LimitState
    {
        return $this === self::NotConfigured ? LimitState::Ok : LimitState::Critical;
    }
}
