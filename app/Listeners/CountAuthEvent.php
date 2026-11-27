<?php

namespace App\Listeners;

use App\Enums\AuthEventKind;
use App\Services\AuthEventCounter;
use App\Services\ConnectedApps;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Laravel\Fortify\Events\TwoFactorAuthenticationFailed;
use Laravel\Passport\Events\AccessTokenCreated;
use Throwable;

/**
 * Counts the authentication events the operator's status page reports, into
 * auth_event_counts. See docs/status-reporting.md.
 *
 * **A second listener over the same events rather than a change to
 * LogAuthEvent**, because the two are different jobs: the log is the record —
 * who, from where, at what second, kept 90 days and read by fail2ban — and this
 * is the metric, which is a count of nobody. AlertOnAuthAnomaly already
 * establishes "another listener over a subset of the same events" as the shape
 * here. Keeping them apart is also what lets this one store no identity at all
 * while the log stores plenty.
 *
 * Registered **explicitly** in AppServiceProvider, not by listener discovery:
 * like LogAuthEvent and AlertOnAuthAnomaly it type-hints `object` so it can fan
 * several event classes into one handler, and discovery cannot infer that.
 *
 * It **never throws**. This runs inside authentication, so a telemetry bug here
 * would be a bug in signing in — the one failure this feature must not be able
 * to cause. Same discipline, and the same reason, as AlertOnFailedJob.
 */
class CountAuthEvent
{
    public function __construct(private readonly AuthEventCounter $counter) {}

    public function handle(object $event): void
    {
        try {
            $kind = match (true) {
                $event instanceof Login => AuthEventKind::Login,
                $event instanceof Failed => AuthEventKind::FailedLogin,
                $event instanceof Lockout => AuthEventKind::Lockout,
                $event instanceof PasswordReset => AuthEventKind::PasswordReset,
                $event instanceof TwoFactorAuthenticationFailed => AuthEventKind::TwoFactorFailed,
                $event instanceof AccessTokenCreated && ConnectedApps::isNewConnection($event) => AuthEventKind::AppConnected,
                default => null,
            };

            if ($kind === null) {
                return;
            }

            $this->counter->record($kind);

            if ($kind === AuthEventKind::Login) {
                $this->countPerson($event->user ?? null);
            }
        } catch (Throwable $e) {
            Log::warning('Could not count an auth event', [
                'event' => $event::class,
                'exception' => $e::class,
                'message' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Increment the distinct-people count, but only on this user's first login
     * of the day.
     *
     * The marker is a cache key that expires at midnight and **is never
     * persisted anywhere**: Cache::add is an atomic test-and-set — the same one
     * AlertOnAuthAnomaly uses for its per-address cooldown — so the first login
     * of the day wins the race and every later one is a no-op. Nothing about
     * which user it was survives the day.
     *
     * The key is hashed rather than holding the id in plaintext, because
     * CACHE_STORE=database in every deployed environment: an unhashed key would
     * put a readable "user 4 signed in today" row in MySQL for the rest of the
     * day. The hash is not load-bearing security — the row expires regardless —
     * it just declines to write the plaintext when it costs nothing not to.
     *
     * **Known inaccuracy, deliberately accepted**: a cache flush mid-day (a
     * deploy clearing cache) loses every marker, so that day over-counts people
     * as they sign in again. Bounded to one day, and visible as a spike rather
     * than as silence. The alternatives all mean retaining per-user history,
     * which is the trade this design exists to avoid.
     */
    private function countPerson(mixed $user): void
    {
        $id = $user->id ?? null;

        if ($id === null) {
            return;
        }

        $now = CarbonImmutable::now();
        $key = 'dau:'.hash('sha256', $id.'|'.$now->toDateString().'|'.config('app.key'));

        // endOfDay rather than a fixed 24h, so the window is the calendar day
        // the count is filed under and a marker cannot outlive its own row.
        $ttl = max(60, (int) $now->diffInSeconds($now->endOfDay()));

        if (Cache::add($key, true, $ttl)) {
            $this->counter->record(AuthEventKind::DistinctLogin, $now);
        }
    }
}
