<?php

namespace App\Enums;

use Illuminate\Contracts\Auth\Authenticatable;
use Laravel\Passport\Passport;

/**
 * Which door an OAuth client's tokens open (`oauth_clients.audience`).
 *
 * The MCP half of the RFC 8707 rule — a server accepts only tokens issued for
 * it — enforced per client rather than per token: Passport puts the client id
 * in a token's `aud`, not the resource, so the client row is where "issued
 * for" is recorded. EnsureTokenAudience reads it on both doors.
 */
enum ClientAudience: string
{
    /** Registered by the operator (`finuoso:api-client`); reaches `/api/v1`. */
    case Api = 'api';

    /** Registered itself through `/oauth/register`; reaches `/mcp` only. */
    case Mcp = 'mcp';

    /**
     * The audience of the client behind the bearer token this request was
     * authenticated with, or null for a browser session (no token at all) and
     * for a token whose client is gone.
     */
    public static function ofBearer(?Authenticatable $user): ?self
    {
        $clientId = self::bearerClientId($user);

        return $clientId === null ? null : self::ofClient($clientId);
    }

    /** The audience of one client, or null when the client is gone. */
    public static function ofClient(string $clientId): ?self
    {
        $audience = Passport::client()->newQuery()->whereKey($clientId)->value('audience');

        return $audience === null ? null : self::tryFrom($audience);
    }

    /**
     * The same for a client id a caller sent or an operator typed: null when it
     * is revoked too, and never an exception for a string that is not an id.
     */
    public static function ofLiveClient(string $clientId): ?self
    {
        $audience = Passport::client()->newQuery()->whereKey($clientId)->where('revoked', false)->value('audience');

        return $audience === null ? null : self::tryFrom($audience);
    }

    /** The client id of the bearer token behind this user, or null for a session. */
    public static function bearerClientId(?Authenticatable $user): ?string
    {
        $token = $user !== null && method_exists($user, 'token') ? $user->token() : null;

        return $token?->oauth_client_id;
    }
}
