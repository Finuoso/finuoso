<?php

namespace App\Support;

use App\Enums\AuthEventKind;
use App\Enums\LimitState;
use Carbon\CarbonImmutable;

/**
 * Everything the operator's status page and the emailed digest say, assembled
 * once by App\Services\StatusReporter. See docs/status-reporting.md.
 *
 * One object serving two very different renderers is the point: the page is
 * Blade and the digest is a markdown mailable that draws no HTML at all, and
 * the figure each reports has to be the same figure. Anything either of them
 * computes for itself is a place the two can drift.
 *
 * **Aggregates only.** No name, no email, no user row reaches this object.
 * the hosting operator's hardening checklist states as a deliberate property that no in-app admin role
 * can read another user's data, and the status page does not become the
 * exception.
 */
final class StatusReport
{
    /**
     * @param  array<string, int>  $counts  AuthEventKind value => today's total
     * @param  array<string, int>  $counts7  AuthEventKind value => last 7 days
     * @param  array<string, array<string, int>>  $series  AuthEventKind value => date => total
     * @param  list<LimitWatch>  $limits
     * @param  array<string, mixed>  $build
     * @param  array<string, array<string, int>>  $bankConnections  provider key => BankConnectionStatus value => connections
     * @param  array<string, int>  $bankFailing  provider key => Active connections erroring for over a day
     */
    public function __construct(
        public readonly CarbonImmutable $generatedAt,
        public readonly int $usersTotal,
        public readonly int $usersToday,
        public readonly int $users7,
        public readonly int $users30,
        public readonly int $invitationsPending,
        public readonly int $sessionsActive,
        public readonly array $counts,
        public readonly array $counts7,
        public readonly array $series,
        public readonly DatabaseHealth $database,
        public readonly BackupHealth $backup,
        public readonly array $limits,
        public readonly int $jobsPending,
        public readonly int $jobsFailed,
        public readonly ?CarbonImmutable $oldestFailedJob,
        public readonly ?CarbonImmutable $lastSnapshotOn,
        public readonly ?float $bytesPerDay7,
        public readonly ?float $bytesPerDay30,
        public readonly ?int $daysToBufferPool,
        public readonly array $build,
        public readonly array $bankConnections = [],
        public readonly ?KeyHealth $keys = null,
        public readonly array $bankFailing = [],
    ) {}

    public function count(AuthEventKind $kind): int
    {
        return $this->counts[$kind->value] ?? 0;
    }

    public function count7(AuthEventKind $kind): int
    {
        return $this->counts7[$kind->value] ?? 0;
    }

    /** @return array<string, int> */
    public function seriesFor(AuthEventKind $kind): array
    {
        return $this->series[$kind->value] ?? [];
    }

    /**
     * Sign-ins today that were somebody's second or later. Reported rather than
     * left to the reader because "47 sign-ins" and "19 people" side by side
     * invites exactly this subtraction, and getting it wrong is easy when one
     * of the two is zero.
     */
    public function repeatLogins(): int
    {
        return max(0, $this->count(AuthEventKind::Login) - $this->count(AuthEventKind::DistinctLogin));
    }

    /**
     * The worst state any watched limit is in — what the digest's subject line
     * and the page's summary badge report.
     */
    public function worstLimitState(): LimitState
    {
        $worst = LimitState::Ok;

        foreach ($this->limits as $limit) {
            $state = $limit->state();

            if ($state === LimitState::Critical) {
                return LimitState::Critical;
            }

            if ($state === LimitState::Watch) {
                $worst = LimitState::Watch;
            }
        }

        return $worst;
    }

    /**
     * The worst state anything on this report is in — what the digest's subject
     * line and the page's summary badge report.
     *
     * Not worstLimitState(), which means exactly what its name says. A backup
     * that is not being reported at all produces **no LimitWatch**, because
     * there is no honest number to put in one: LimitWatch::$value is a
     * non-nullable float, zero is the greenest possible reading for the worst
     * possible state, and a sentinel is a fabricated figure this page would then
     * print. StatusReporter::limits() therefore emits that watch only when a
     * real age exists, and this method is what keeps the subject line honest —
     * the whole value of that line is that an ordinary night can be skimmed, and
     * a missing backup is the one thing that must never be skimmable.
     *
     * The same structural split schedulerLooksStalled() already uses: some
     * failures are a bar approaching a ceiling, and some are the absence of a
     * reading altogether.
     */
    public function overallState(): LimitState
    {
        // Key health joins for the same reason: a secret no configured key can
        // open is an absence, not a bar approaching a ceiling.
        $states = [$this->worstLimitState(), $this->backup->state(), $this->keys?->state() ?? LimitState::Ok];

        if (in_array(LimitState::Critical, $states, true)) {
            return LimitState::Critical;
        }

        return in_array(LimitState::Watch, $states, true) ? LimitState::Watch : LimitState::Ok;
    }

    /** @return list<LimitWatch> */
    public function limitsNeedingAttention(): array
    {
        return array_values(array_filter(
            $this->limits,
            fn (LimitWatch $limit) => $limit->state() !== LimitState::Ok,
        ));
    }

    /**
     * Whether the daily snapshot has stopped being written — which is how this
     * deployment's scheduler fails.
     *
     * the hosting operator's hardening checklist records that production ran no scheduler at all for
     * most of this app's life, and that the failure mode of adding one is
     * *silence*: docker-compose.prod.yml is a host-side file, so a scheduler
     * service that never reached the host simply never starts and nothing
     * anywhere says so. The one surface that would notice is this one, so it
     * has to be the one that says it out loud.
     *
     * Yesterday, not today: the scheduled run is at 09:10 UTC, so between midnight
     * and then the newest snapshot is legitimately yesterday's.
     */
    public function schedulerLooksStalled(): bool
    {
        if ($this->lastSnapshotOn === null) {
            // Nothing has ever run. True on a fresh install too, which is the
            // right moment to say the scheduler is not proven yet.
            return true;
        }

        return $this->lastSnapshotOn->lt($this->generatedAt->subDay()->startOfDay());
    }
}
