<?php

namespace App\Enums;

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
}
