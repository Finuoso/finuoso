<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

/**
 * Lets an app whose refresh answer never arrived ask again with the token it
 * still holds. The phone app only, never an assistant (RefreshTokenRepository
 * remembers no other). The lost-answer rule in docs/api-rules.md.
 *
 * Passport kills a refresh token as it hands out the next pair, so an app cut
 * off in between (a tunnel, a phone suspending it) is left holding only a dead
 * token, and its user signs in again. Here the spent token stays good until the
 * pair it bought is **used**, which is the proof that the answer arrived. Asked
 * again, the pair nobody received is revoked and a new one is issued, so there
 * is never more than one live pair per connection.
 *
 * Whether a retry is allowed is read from the unused access token's own row, so
 * everything that revokes a connection (ConnectedApps) ends its retry too, with
 * nothing here to remember to call.
 */
class RefreshRetries
{
    /** Whether a spent refresh token may be used again: what it bought is live, and unused. */
    public function allows(string $refreshTokenId): bool
    {
        return $this->unusedPair($refreshTokenId) !== null;
    }

    /** The access token a spent refresh token bought, while nobody has used it. */
    public function unusedPair(string $refreshTokenId): ?string
    {
        return DB::table('oauth_refresh_retries as x')
            ->join('oauth_access_tokens as t', 't.id', '=', 'x.access_token_id')
            ->where('x.refresh_token_id', $refreshTokenId)
            ->where('t.revoked', false)
            ->value('t.id');
    }

    /** A refresh token was exchanged for this access token, which nobody has used yet. */
    public function remember(string $refreshTokenId, string $accessTokenId): void
    {
        // One statement, so the same refresh sent twice at once cannot collide.
        DB::table('oauth_refresh_retries')->upsert(
            [['refresh_token_id' => $refreshTokenId, 'access_token_id' => $accessTokenId]],
            ['refresh_token_id'],
            ['access_token_id'],
        );
    }

    /**
     * An access token was used, so its app has it: the refresh token that bought
     * it is spent for good. Runs on every request to either door, so the read
     * comes first and a write happens only once per refresh.
     */
    public function confirm(string $accessTokenId): void
    {
        $rows = DB::table('oauth_refresh_retries')->where('access_token_id', $accessTokenId);

        if ($rows->exists()) {
            $rows->delete();
        }
    }

    /** Drop the rows that allow nothing: what they name was revoked, or purged. */
    public function prune(): int
    {
        return DB::table('oauth_refresh_retries')
            ->whereNotExists(fn ($q) => $q->from('oauth_access_tokens as t')
                ->whereColumn('t.id', 'oauth_refresh_retries.access_token_id')
                ->where('t.revoked', false))
            ->delete();
    }
}
