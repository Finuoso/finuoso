<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * One row of /settings/users, and the written-down bound on what that page may
 * know about a person.
 *
 * **This class is the rule, not a convenience.** Until it existed, `is_admin`
 * read no other user's row anywhere: /settings/status is counts, sums and maxes,
 * and both docs/status-reporting.md and the hosting operator's hardening checklist state that as a
 * property of the application rather than as an implementation detail. An
 * operator lever over an account cannot be built without naming the account, so
 * the property had to be narrowed — and a narrowing that lives only in whichever
 * columns a Blade template happens to print is a narrowing that will not hold.
 *
 * What may be here: identity, and the state of the account as an account.
 *
 * What may never be here, and the reason is one sentence — *being able to see
 * that a user exists is the point, being able to see what they have is the thing
 * this app has never allowed*:
 *
 *  - any column of the 28 domain tables, directly or joined;
 *  - any aggregate of one, **including a bare count**. "12 accounts" is still a
 *    fact about a person's finances, and the slope from a count to a sum to a
 *    balance is short and has no natural stopping place;
 *  - any forUser() scope called with an id that is not the signed-in admin's.
 *
 * The two session figures are the judgement call, and they are allowed on a
 * narrow argument: both are already rendered to that user on their own Security
 * page, so no new fact about them is created, and "revoke sessions" is not an
 * actionable button without knowing whether there is anything to revoke.
 *
 * AdminSurfaceTest reads COLUMNS literally and renders the page against a
 * fixture of another user's financial records, so widening this by accident
 * fails a test rather than shipping.
 */
class AdminUserRow
{
    /**
     * The allowlist, stated once so a test can read it.
     *
     * @var list<string>
     */
    public const COLUMNS = [
        'id',
        'name',
        'email',
        'is_admin',
        'two_factor_confirmed',
        'created_at',
        'suspended_at',
        'session_count',
        'last_active_at',
    ];

    private function __construct(
        public int $id,
        public string $name,
        public string $email,
        public bool $isAdmin,
        public bool $twoFactorConfirmed,
        public ?Carbon $createdAt,
        public ?Carbon $suspendedAt,
        public int $sessionCount,
        public ?Carbon $lastActiveAt,
        public ?string $blockedBecause,
    ) {}

    /**
     * Every account, with its session figures, in two queries rather than N.
     *
     * @return Collection<int, self>
     */
    public static function all(callable $blockedBecause): Collection
    {
        /** @var Collection<int, \stdClass> $sessions */
        $sessions = DB::table('sessions')
            ->selectRaw('user_id, COUNT(*) as session_count, MAX(last_activity) as last_activity')
            ->whereNotNull('user_id')
            ->groupBy('user_id')
            ->get()
            ->keyBy('user_id');

        return User::query()
            ->orderBy('name')
            ->get()
            ->map(function (User $user) use ($sessions, $blockedBecause) {
                $row = $sessions->get($user->id);

                return new self(
                    id: $user->id,
                    name: $user->name,
                    email: $user->email,
                    isAdmin: (bool) $user->is_admin,
                    // Fortify's own definition — config/fortify.php sets
                    // 'confirm' => true, so this is "confirmed", never "started".
                    twoFactorConfirmed: $user->hasEnabledTwoFactorAuthentication(),
                    createdAt: $user->created_at,
                    suspendedAt: $user->suspended_at,
                    sessionCount: (int) ($row->session_count ?? 0),
                    lastActiveAt: isset($row->last_activity)
                        ? Carbon::createFromTimestamp((int) $row->last_activity)
                        : null,
                    blockedBecause: $blockedBecause($user),
                );
            });
    }

    public function isSuspended(): bool
    {
        return $this->suspendedAt !== null;
    }
}
