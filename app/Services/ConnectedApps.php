<?php

namespace App\Services;

use App\Enums\ClientAudience;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Events\AccessTokenCreated;
use Laravel\Passport\Passport;

/**
 * The apps and devices signed in to an account through the client API, and the
 * one place their tokens are revoked or deleted.
 *
 * One place because Passport's tables hang off nothing: no `user_id` carries a
 * foreign key, and a refresh token reaches its access token by a bare id (the
 * oauth migration says so). So nothing cascades from `users`, and every path
 * that ends an account's access has to come here — UserSuspender (suspend,
 * sign out everywhere), UserAccountDeleter, and the Security card's Disconnect.
 *
 * **A connection is a live access token row**, not a client: refreshing issues a
 * new access token and revokes the old one, so a phone in daily use is one row
 * that keeps being replaced, and two phones are two rows of the same client. A
 * row whose access token has expired is still connected while its refresh token
 * lives — that is a phone left untouched for an afternoon, and it must still
 * appear in the list it can be disconnected from.
 */
class ConnectedApps
{
    /**
     * @return Collection<int, object{id: string, client: string, scopes: list<string>, active_at: Carbon}>
     */
    public function forUser(User $user): Collection
    {
        $now = now();

        return self::live(DB::table('oauth_access_tokens as t'), $now)
            ->join('oauth_clients as c', 'c.id', '=', 't.client_id')
            ->where('t.user_id', $user->id)
            ->orderByDesc('t.created_at')
            ->get(['t.id', 'c.name as client', 't.scopes', 't.created_at'])
            ->map(fn ($row) => (object) [
                'id' => $row->id,
                'client' => $row->client,
                'scopes' => array_map(
                    fn ($scope) => $scope->description,
                    Passport::scopesFor(json_decode($row->scopes ?? '[]', true) ?: []),
                ),
                // Issued on sign-in and again on every refresh, so this is how
                // recently the app last checked in — near enough to "last used"
                // without a write on every request.
                'active_at' => Carbon::parse($row->created_at),
            ]);
    }

    /** Disconnect one app or device. False when the id is not this user's. */
    public function revoke(User $user, string $tokenId): bool
    {
        $ids = DB::table('oauth_access_tokens')
            ->where('user_id', $user->id)
            ->where('id', $tokenId)
            ->pluck('id');

        return $this->revokeTokens($ids) > 0;
    }

    /**
     * Disconnect every token one client holds for this user — an assistant the
     * automated-client policy has cut off (ThrottleStrikes::recordAssistant).
     * Its unspent codes go too, so nothing already in flight can mint a fresh
     * token; reconnecting means signing in and approving the consent screen.
     */
    public function revokeClient(User $user, string $clientId): int
    {
        DB::table('oauth_auth_codes')->where('user_id', $user->id)->where('client_id', $clientId)->update(['revoked' => true]);

        return $this->revokeTokens(
            DB::table('oauth_access_tokens')
                ->where('user_id', $user->id)
                ->where('client_id', $clientId)
                ->where('revoked', false)
                ->pluck('id')
        );
    }

    /** Disconnect everything — the token half of signing an account out everywhere. */
    public function revokeAll(User $user): int
    {
        DB::table('oauth_auth_codes')->where('user_id', $user->id)->update(['revoked' => true]);

        return $this->revokeTokens(
            DB::table('oauth_access_tokens')->where('user_id', $user->id)->where('revoked', false)->pluck('id')
        );
    }

    /** Remove every row, for an account being deleted. */
    public function purge(User $user): void
    {
        $ids = DB::table('oauth_access_tokens')->where('user_id', $user->id)->pluck('id');

        DB::table('oauth_refresh_retries')->whereIn('access_token_id', $ids)->delete();
        DB::table('oauth_refresh_tokens')->whereIn('access_token_id', $ids)->delete();
        DB::table('oauth_access_tokens')->whereIn('id', $ids)->delete();
        DB::table('oauth_auth_codes')->where('user_id', $user->id)->delete();
    }

    /**
     * Narrow a query over `users` to those no phone app has checked in for since
     * `$cutoff`. A phone in use is issued a new token about every hour, so its
     * rows already say when it was last used, near enough for a span of days and
     * with no write per request. Only `api` clients count: an assistant
     * refreshes on its own schedule, which says nothing about its owner.
     *
     * Read from every row, revoked or not, but passport:purge drops revoked ones
     * daily. So a phone signed out of stops counting, and what is left is the
     * web sign-in that connected it.
     *
     * @param  EloquentBuilder<User>  $users
     * @return EloquentBuilder<User>
     */
    public static function withoutAppUseSince(EloquentBuilder $users, Carbon $cutoff): EloquentBuilder
    {
        return $users->whereNotExists(fn (Builder $q) => $q->from('oauth_access_tokens as t')
            ->join('oauth_clients as c', 'c.id', '=', 't.client_id')
            ->whereColumn('t.user_id', 'users.id')
            ->where('c.audience', ClientAudience::Api->value)
            ->where('t.created_at', '>=', $cutoff));
    }

    /**
     * Whether a token is the first of a connection rather than a refresh of
     * one. Passport fires AccessTokenCreated for both, and a phone refreshes
     * hourly, so the audit log and the status count read only the first —
     * otherwise auth.log gains a line per phone per hour and "apps connected"
     * counts hours.
     */
    public static function isNewConnection(AccessTokenCreated $event): bool
    {
        return request()?->input('grant_type') === 'authorization_code';
    }

    /**
     * Delete the self-registered assistant clients that hold no connection:
     * registered before `$before`, with no live token (by the list's own test
     * above, so nothing that card shows is touched) and no code still waiting
     * to be exchanged. Returns how many went.
     *
     * Needed because dynamic registration makes a client per *sign-in attempt*,
     * not per assistant: Claude Code registers again whenever it starts a new
     * sign-in, so an abandoned or timed-out attempt leaves a row nobody can
     * reach and nothing else ever removes. Only `mcp` clients are touched; an
     * `api` client is made by the operator with finuoso:api-client and stays
     * until they remove it. Each client's dead token and code rows go with it,
     * since none of Passport's tables cascades.
     */
    public function pruneAbandonedAssistants(Carbon $before): int
    {
        $ids = self::unclaimedAssistants(now())
            ->where('c.created_at', '<', $before)
            ->pluck('c.id');

        if ($ids->isEmpty()) {
            return 0;
        }

        $tokens = DB::table('oauth_access_tokens')->whereIn('client_id', $ids)->pluck('id');
        DB::table('oauth_refresh_tokens')->whereIn('access_token_id', $tokens)->delete();
        DB::table('oauth_access_tokens')->whereIn('id', $tokens)->delete();
        DB::table('oauth_auth_codes')->whereIn('client_id', $ids)->delete();

        return DB::table('oauth_clients')->whereIn('id', $ids)->delete();
    }

    /**
     * How many self-registered assistant clients hold no connection right now,
     * of any age: the rows the prune will take once they are old enough, and
     * the sign-ins still in progress. Registration is refused while this
     * reaches `finuoso.mcp.unclaimed_clients` (ClientRegistrationController),
     * which is the bound on what an anonymous script can add to oauth_clients.
     * A completed connection holds a live token and so never counts.
     */
    public function unclaimedAssistantCount(): int
    {
        return self::unclaimedAssistants(now())->count();
    }

    /**
     * `mcp` clients with no live token and no code still waiting to be
     * exchanged. The one statement of "unclaimed", shared by the prune and the
     * registration ceiling so the two can never disagree about which rows a
     * stranger's registrations are.
     */
    private static function unclaimedAssistants(Carbon $now): Builder
    {
        return DB::table('oauth_clients as c')
            ->where('c.audience', ClientAudience::Mcp->value)
            ->whereNotExists(fn ($q) => self::live($q->from('oauth_access_tokens as t'), $now)
                ->whereColumn('t.client_id', 'c.id'))
            ->whereNotExists(fn ($q) => $q->from('oauth_auth_codes as a')
                ->whereColumn('a.client_id', 'c.id')
                ->where('a.revoked', false)
                ->where('a.expires_at', '>', $now));
    }

    /**
     * Narrow a query over `oauth_access_tokens as t` to the connections that
     * still work: not revoked, and either unexpired or holding a live refresh
     * token. The one statement of it, shared by the list and the prune.
     */
    private static function live(Builder $tokens, Carbon $now): Builder
    {
        return $tokens
            ->where('t.revoked', false)
            ->where(fn ($q) => $q->where('t.expires_at', '>', $now)->orWhereExists(
                fn ($r) => $r->from('oauth_refresh_tokens as r')
                    ->whereColumn('r.access_token_id', 't.id')
                    ->where('r.revoked', false)
                    ->where('r.expires_at', '>', $now)
            ));
    }

    /** @param  Collection<int, string>  $ids */
    private function revokeTokens(Collection $ids): int
    {
        if ($ids->isEmpty()) {
            return 0;
        }

        DB::table('oauth_refresh_tokens')->whereIn('access_token_id', $ids)->update(['revoked' => true]);

        return DB::table('oauth_access_tokens')->whereIn('id', $ids)->update(['revoked' => true]);
    }
}
