<?php

namespace App\Services;

use App\Mail\AbuseSuspensionMail;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * The throttle-strike rule: an account refused by the rate limiters minute
 * after minute is a script, and is suspended.
 *
 * **Why this exists beside fail2ban.** The limiters are keyed by *user* and the
 * caddy-abuse jail bans by *IP*, and nothing joined the two. A signed-in
 * script rotating its session cookie across proxy addresses keeps every
 * address under the jail's threshold while the account stays pinned against
 * its limiter — and on a one-vCPU host with three php-fpm workers, every
 * refused request still boots PHP and reads a session. This is the join: the
 * refusals are counted against the account, and the account is what is closed.
 *
 * **A strike is a minute, not a request.** One burst that trips a limiter is a
 * reader mashing a button; the signal is persistence. The count is of distinct
 * minutes carrying at least one 429 within the window, so a flood of a
 * thousand refusals in one minute is one strike and the arithmetic in
 * `finuoso.limits.abuse` reads as "ten of the last fifteen minutes".
 *
 * **Cost under a flood.** Every 429 does one cache read, and the full window
 * is only read when a *new* minute is struck — at most once a minute per
 * account. A new minute is claimed with Cache::add so two concurrent 429s
 * cannot both evaluate it, and a trip is claimed the same way so a race cannot
 * send two alerts.
 *
 * **Administrators are alerted and never suspended.** A lever that fires
 * without a human cannot be allowed to close the operator's own door; see
 * UserSuspender::suspendAutomatically().
 *
 * The auth.log line `Account auto-suspended` is written once per address the
 * strikes came from, and the finuoso-abuse jail bans on it. It is a new string
 * rather than a reuse of any of the three finuoso-auth matches on, since
 * changing one of those disables that jail silently.
 */
class ThrottleStrikes
{
    /** Addresses kept per struck minute — enough to name a rotating pool, not to hold it. */
    private const IPS_PER_MINUTE = 20;

    public function __construct(private UserSuspender $suspender) {}

    public function record(User $user, ?string $ip): void
    {
        if (! config('finuoso.limits.abuse.enabled') || $user->suspended_at !== null) {
            return;
        }

        $window = max(1, (int) config('finuoso.limits.abuse.window_minutes'));
        $needed = max(1, (int) config('finuoso.limits.abuse.strike_minutes'));
        $minute = now()->startOfMinute()->getTimestamp();
        $ttl = now()->addMinutes($window + 1);
        $key = $this->minuteKey($user, $minute);

        if (! Cache::add($key, array_filter([$ip]), $ttl)) {
            // Already struck this minute: just remember the address, if new.
            $ips = Cache::get($key, []);
            if ($ip !== null && ! in_array($ip, $ips, true) && count($ips) < self::IPS_PER_MINUTE) {
                Cache::put($key, [...$ips, $ip], $ttl);
            }

            return;
        }

        $struck = collect(Cache::many(array_map(
            fn (int $i) => $this->minuteKey($user, $minute - $i * 60),
            range(0, $window - 1),
        )))->filter(fn ($value) => $value !== null);

        if ($struck->count() < $needed) {
            return;
        }

        // One trip per window, however many requests race to cross the line.
        if (! Cache::add("throttle-strike-tripped:{$user->id}", true, $ttl)) {
            return;
        }

        $ips = $struck->flatten()->unique()->values()->all();
        $this->trip($user, $ips, $struck->count(), $window);
    }

    /**
     * @param  list<string>  $ips
     */
    private function trip(User $user, array $ips, int $strikes, int $window): void
    {
        $reason = "Rate-limited in {$strikes} of the last {$window} minutes";
        $suspended = ! $user->is_admin;

        if ($suspended) {
            $this->suspender->suspendAutomatically($user, $reason);

            // One line per address, for the finuoso-abuse jail. Not written for an
            // administrator: banning the operator's own address is the lockout
            // the no-suspension exemption exists to avoid.
            foreach ($ips as $address) {
                Log::channel('auth')->warning('Account auto-suspended', [
                    'user_id' => $user->id,
                    'ip' => $address,
                ]);
            }
        } else {
            Log::channel('auth')->warning('Administrator rate-limited persistently', [
                'user_id' => $user->id,
                'ips' => $ips,
            ]);
        }

        $this->alert($user, $ips, $reason, $suspended);
    }

    /**
     * @param  list<string>  $ips
     */
    private function alert(User $user, array $ips, string $reason, bool $suspended): void
    {
        $to = config('finuoso.alerts.email');

        if (blank($to)) {
            return;
        }

        try {
            Mail::to($to)->send(new AbuseSuspensionMail(
                appName: config('app.name'),
                userId: $user->id,
                email: $user->email,
                reason: $reason,
                ips: $ips,
                suspended: $suspended,
                occurredAt: now()->toDayDateTimeString(),
            ));
        } catch (Throwable $e) {
            // Never rethrow: the suspension has already happened, and this runs
            // inside the very request that tripped it.
            Log::error('Could not send the abuse suspension alert', [
                'user_id' => $user->id,
                'exception' => $e::class,
                'message' => $e->getMessage(),
            ]);
        }
    }

    private function minuteKey(User $user, int $minute): string
    {
        return "throttle-strike:{$user->id}:{$minute}";
    }
}
