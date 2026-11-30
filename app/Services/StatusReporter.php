<?php

namespace App\Services;

use App\Enums\AuthEventKind;
use App\Enums\BankConnectionStatus;
use App\Models\BankConnection;
use App\Models\StatusSnapshot;
use App\Models\User;
use App\Support\BackupHealth;
use App\Support\DatabaseHealth;
use App\Support\KeyHealth;
use App\Support\LimitWatch;
use App\Support\StatusReport;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Assembles the operator's status report — the admin page, the console command
 * and the emailed digest all read one of these. See docs/status-reporting.md.
 *
 * **Aggregates only, by construction.** Every query here is a count, a sum or a
 * max; none of them selects a user row. the hosting operator's hardening checklist records as a
 * deliberate property that no in-app admin role can read another user's data,
 * and this service is the most likely place for that to erode by accident.
 *
 * **Stocks are measured here, flows are read from AuthEventCounter.** How many
 * users exist is true right now and can be counted whenever. How many people
 * signed in today is not recoverable after the fact, which is why it was
 * counted as it happened.
 *
 * "Today" is UTC throughout, because config/app.php is hardcoded UTC and this
 * app has no timezone concept yet. Both renderers label it.
 */
class StatusReporter
{
    /**
     * Bump when the shape of a cached report changes, so a warm entry written
     * by the previous deploy cannot be read back into the new page and render
     * a missing key as a zero — which on this page looks like a real reading.
     *
     * The failure is sharper than that sentence suggests once the payload is an
     * object rather than an array. cached() gates on `$stored instanceof
     * StatusReport`, which a payload serialized by the previous release still
     * satisfies — the class name is identical — but a readonly property that
     * release never wrote is left *uninitialized*, and the first read of it
     * throws "must not be accessed before initialization" on the admin page for
     * as long as the entry stays warm. So: a new property means a new version.
     *
     * v1 was the first version. v2 added BackupHealth. v3 added the bank
     * connection counts. v4 added KeyHealth. v5 added the erroring bank
     * connections.
     */
    private const CACHE_VERSION = 'v5';

    /** How many days of history the sparklines draw. */
    private const SERIES_DAYS = 30;

    public function __construct(
        private readonly AuthEventCounter $counter,
        private readonly DatabaseInspector $inspector,
        private readonly BackupInspector $backups,
        private readonly KeyRingAudit $keyRing,
    ) {}

    /**
     * A report, from cache when one is warm.
     *
     * The TTL is short and exists only to stop a reload hammering
     * information_schema on a shared vCPU — this is not a snapshot cache in the
     * GuidanceEvaluator sense, where staleness is invisible. Here it would be
     * actively misleading, so the report carries `generatedAt` and every
     * renderer prints it.
     */
    public function cached(): StatusReport
    {
        $ttl = (int) config('finuoso.status.cache_ttl', 60);

        if ($ttl <= 0) {
            return $this->report();
        }

        // Not Cache::remember: a StatusReport holds Carbon instances and value
        // objects, so a payload written by an older deploy must fall through to
        // a recompute rather than be unserialized into the wrong shape. Same
        // reasoning as GuidanceEvaluator::cached(), different failure.
        $key = 'status:'.self::CACHE_VERSION;
        $stored = Cache::get($key);

        if ($stored instanceof StatusReport) {
            return $stored;
        }

        $report = $this->report();
        Cache::put($key, $report, $ttl);

        return $report;
    }

    public function forget(): void
    {
        Cache::forget('status:'.self::CACHE_VERSION);
    }

    public function report(): StatusReport
    {
        $now = CarbonImmutable::now();
        $database = $this->inspector->inspect();
        $backup = $this->backups->inspect();

        $counts = [];
        $counts7 = [];
        $series = [];

        foreach (AuthEventKind::cases() as $kind) {
            $counts[$kind->value] = $this->counter->forDate($kind, $now);
            $counts7[$kind->value] = $this->counter->since($kind, 7);
            $series[$kind->value] = $this->counter->series($kind, self::SERIES_DAYS);
        }

        $jobsPending = $this->tableCount('jobs');
        $jobsFailed = $this->tableCount('failed_jobs');
        $growth = $this->growth($database);

        return new StatusReport(
            generatedAt: $now,
            usersTotal: User::count(),
            usersToday: User::whereDate('created_at', $now->toDateString())->count(),
            users7: User::where('created_at', '>=', $now->subDays(6)->startOfDay())->count(),
            users30: User::where('created_at', '>=', $now->subDays(29)->startOfDay())->count(),
            invitationsPending: $this->pendingInvitations($now),
            sessionsActive: $this->activeSessions($now),
            counts: $counts,
            counts7: $counts7,
            series: $series,
            database: $database,
            backup: $backup,
            limits: $this->limits($database, $backup, $jobsPending, $jobsFailed),
            jobsPending: $jobsPending,
            jobsFailed: $jobsFailed,
            oldestFailedJob: $this->oldestFailedJob(),
            lastSnapshotOn: $this->lastSnapshotOn(),
            bytesPerDay7: $growth['per_day_7'],
            bytesPerDay30: $growth['per_day_30'],
            daysToBufferPool: $growth['days_to_buffer_pool'],
            build: $this->build($database),
            bankConnections: $this->bankConnections(),
            keys: $this->keys(),
            bankFailing: $this->bankFailing(),
        );
    }

    /**
     * Whether the stored secrets still open under the configured keys — a
     * bounded sample of each encrypted column, newest first, so a wrong or
     * rotated-away APP_KEY is found here rather than by the first failed sync
     * or the first two-factor code that stops verifying. Null when it could
     * not be read at all: the page never fails over a reading it could not
     * take (the BackupInspector rule).
     */
    private function keys(): ?KeyHealth
    {
        try {
            return $this->keyRing->inspect((int) config('finuoso.status.key_sample', 25));
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Connections by provider and status — a stock, counted, never listed. It
     * is what a pivot is watched by: the retiring provider's Active count is
     * the drain still to go, and a NeedsAttention count climbing on one
     * provider is that provider failing rather than its users. Empty while
     * bank sync has never been used.
     *
     * @return array<string, array<string, int>>
     */
    private function bankConnections(): array
    {
        $counts = [];
        foreach (BankConnection::query()->selectRaw('provider, status, count(*) as total')->groupBy('provider', 'status')->toBase()->get() as $row) {
            $counts[$row->provider][$row->status] = (int) $row->total;
        }
        ksort($counts);

        return $counts;
    }

    /**
     * Active connections whose syncs have been failing for over a day, by
     * provider. The status count alone cannot see them: a lapsed subscription,
     * a provider that is down or one bank wanting a sign-in leaves the
     * connection Active, and its owner is mailed only after
     * `attention_mail_after_days`. `failing_since` is that rule's own clock
     * (AttentionNotifier), so this and the mail agree on what trouble is. A
     * day rather than the mail's three: the operator should hear first, and a
     * six-hour schedule has had four tries by then.
     *
     * @return array<string, int>
     */
    private function bankFailing(): array
    {
        $counts = BankConnection::query()
            ->where('status', BankConnectionStatus::Active)
            ->where('failing_since', '<=', CarbonImmutable::now()->subDay())
            ->selectRaw('provider, count(*) as total')
            ->groupBy('provider')
            ->toBase()
            ->pluck('total', 'provider')
            ->map(fn ($n) => (int) $n)
            ->all();
        ksort($counts);

        return $counts;
    }

    /**
     * The figures worth comparing against a ceiling on this deployment.
     *
     * Chosen for what actually bites first on a 2 GB / 1 vCPU host, not for
     * completeness: the working set outgrowing the InnoDB buffer pool is the
     * limit this box reaches long before anything else, and the hit rate is the
     * same limit visible earlier. The queue and cleanup rows are here because
     * nothing pruned them until a scheduler existed.
     *
     * @return list<LimitWatch>
     */
    private function limits(
        DatabaseHealth $database,
        BackupHealth $backup,
        int $jobsPending,
        int $jobsFailed,
    ): array {
        $thresholds = (array) config('finuoso.status.limits', []);
        $limits = [];

        // Only when there is a real figure to put in one. A backup that is not
        // being reported has no age at all, and both ways of inventing one are
        // wrong: zero is the greenest reading for the worst state, and a
        // sentinel is a made-up number this page would then print back. The
        // banner and StatusReport::overallState() carry that case instead —
        // the same split schedulerLooksStalled() already uses, and the reason
        // the existing buffer-pool watches are skipped on SQLite rather than
        // reported as zeroes.
        //
        // The unit lives in the name, as it does for "Sessions rows" and "Peak
        // connections used". One caller does not earn a format branch.
        if ($backup->hoursSinceSuccess() !== null) {
            $limits[] = LimitWatch::make(
                name: 'Hours since the last successful backup',
                value: $backup->hoursSinceSuccess(),
                ceiling: (float) $backup->maxAgeHours,
                note: 'Reported by the backup container, not measured here. A healthy nightly dump sits near half of this.',
            );
        }

        if ($database->bufferPoolBytes !== null && $database->bufferPoolBytes > 0) {
            $limits[] = LimitWatch::make(
                name: 'Data + indexes vs InnoDB buffer pool',
                value: $database->bytes,
                ceiling: $database->bufferPoolBytes,
                unit: 'bytes',
                note: 'Past the pool the working set stops fitting in memory and reads go to disk. '
                    .'MYSQL_BUFFER_POOL is the lever.',
            );
        }

        if ($database->bufferPoolHitRate !== null) {
            $limits[] = LimitWatch::make(
                name: 'Buffer pool hit rate',
                value: $database->bufferPoolHitRate,
                ceiling: (float) ($thresholds['hit_rate_floor'] ?? 99),
                unit: 'percent',
                inverted: true,
                note: 'Cumulative since the server started, so it moves slowly.',
            );
        }

        if ($database->connectionsPeak !== null && $database->connectionsMax !== null) {
            $limits[] = LimitWatch::make(
                name: 'Peak connections used',
                value: (float) $database->connectionsPeak,
                ceiling: (float) $database->connectionsMax,
                note: 'A high-water mark since startup, so it catches a spike a live reading misses.',
            );
        }

        $limits[] = LimitWatch::make(
            name: 'Failed jobs awaiting review',
            value: (float) $jobsFailed,
            ceiling: (float) ($thresholds['failed_jobs'] ?? 100),
            note: 'Pruned weekly by the scheduler. A climbing figure means jobs are failing faster than that.',
        );

        $limits[] = LimitWatch::make(
            name: 'Queue backlog',
            value: (float) $jobsPending,
            ceiling: (float) ($thresholds['jobs_pending'] ?? 50),
            note: 'A stuck or stopped worker shows here first.',
        );

        foreach (['sessions', 'cache'] as $table) {
            $rows = $database->rowCountFor($table);

            if ($rows !== null) {
                $limits[] = LimitWatch::make(
                    name: ucfirst($table).' rows',
                    value: (float) $rows,
                    ceiling: (float) ($thresholds[$table.'_rows'] ?? 0) ?: null,
                    note: $table === 'sessions'
                        ? 'Collected only by session.lottery, so this trails real usage.'
                        : 'Database-backed cache; rows are evicted lazily on read, not on expiry.',
                );
            }
        }

        return $limits;
    }

    /**
     * How fast the database is growing, from the snapshots, and how long that
     * leaves before it outgrows the buffer pool.
     *
     * There is deliberately **no days-until-full-disk figure**. Host disk is
     * out of scope for this pass, and the app container cannot see the MySQL
     * volume in any case — a projection built on a number this process does not
     * have would be a guess wearing a countdown's clothes.
     *
     * @return array{per_day_7: ?float, per_day_30: ?float, days_to_buffer_pool: ?int}
     */
    private function growth(DatabaseHealth $database): array
    {
        $perDay7 = $this->bytesPerDay(7);
        $perDay30 = $this->bytesPerDay(30);
        $rate = $perDay7 ?? $perDay30;

        $days = null;

        if ($rate !== null && $rate > 0 && $database->bufferPoolBytes !== null) {
            $headroom = $database->bufferPoolBytes - $database->bytes;
            $days = $headroom <= 0 ? 0 : (int) floor($headroom / $rate);
        }

        return ['per_day_7' => $perDay7, 'per_day_30' => $perDay30, 'days_to_buffer_pool' => $days];
    }

    /**
     * Bytes gained per day over the window, measured between the oldest and
     * newest snapshots actually inside it.
     *
     * Divided by the **real** span between those two rows rather than by the
     * requested window: a gap in the series (the scheduler was down, the host
     * was rebooted) would otherwise divide a week of growth by thirty days and
     * report a quarter of the true rate — understating exactly the situation
     * the figure exists to warn about.
     */
    private function bytesPerDay(int $days): ?float
    {
        $rows = StatusSnapshot::query()
            ->where('captured_on', '>=', CarbonImmutable::now()->subDays($days - 1)->toDateString())
            ->orderBy('captured_on')
            ->get(['captured_on', 'database_bytes']);

        if ($rows->count() < 2) {
            return null;
        }

        $first = $rows->first();
        $last = $rows->last();
        $span = $first->captured_on->diffInDays($last->captured_on);

        if ($span < 1) {
            return null;
        }

        return ($last->database_bytes - $first->database_bytes) / $span;
    }

    private function pendingInvitations(CarbonImmutable $now): int
    {
        return (int) DB::table('invitations')
            ->whereNull('accepted_at')
            ->where('expires_at', '>', $now)
            ->count();
    }

    /**
     * Sessions still inside the idle window. Returns 0 rather than throwing
     * when sessions are not database-backed — the guard SecuritySettingsController
     * already uses, and what the test suite runs under.
     */
    private function activeSessions(CarbonImmutable $now): int
    {
        if (config('session.driver') !== 'database') {
            return 0;
        }

        $cutoff = $now->subMinutes((int) config('session.lifetime', 120))->getTimestamp();

        return (int) DB::table('sessions')->where('last_activity', '>=', $cutoff)->count();
    }

    private function oldestFailedJob(): ?CarbonImmutable
    {
        $at = DB::table('failed_jobs')->min('failed_at');

        return $at === null ? null : CarbonImmutable::parse($at);
    }

    private function lastSnapshotOn(): ?CarbonImmutable
    {
        $on = StatusSnapshot::max('captured_on');

        return $on === null ? null : CarbonImmutable::parse($on);
    }

    /**
     * Tables Laravel owns and a caller may legitimately find missing — a queue
     * on a non-database connection never creates `jobs`. Counting a table that
     * is not there must read as zero, not as a 500 on the one page an operator
     * opens when things are already wrong.
     */
    private function tableCount(string $table): int
    {
        try {
            return (int) DB::table($table)->count();
        } catch (Throwable $e) {
            return 0;
        }
    }

    /** @return array<string, mixed> */
    private function build(DatabaseHealth $database): array
    {
        return [
            'version' => config('finuoso.about.version'),
            'php' => PHP_VERSION,
            'laravel' => app()->version(),
            'environment' => app()->environment(),
            'debug' => (bool) config('app.debug'),
            'database' => trim($database->driver.' '.$database->version),
            'queue' => config('queue.default'),
            'cache' => config('cache.default'),
            'session' => config('session.driver'),
            'mailer' => config('mail.default'),
            'timezone' => config('app.timezone'),
        ];
    }
}
