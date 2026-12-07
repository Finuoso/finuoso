<?php

namespace App\Support;

use Illuminate\Http\Request;

/**
 * Which forwarded headers Laravel believes, read from TRUSTED_PROXIES.
 *
 * `*` means "the hop in front of php-fpm is this stack's own nginx", and that
 * nginx already decides who the client is: its real_ip block takes
 * X-Forwarded-For only from a private-network peer (docker/nginx/internal.conf)
 * and hands the answer over as REMOTE_ADDR. So under `*` Laravel trusts every
 * forwarded header *except* X-Forwarded-For. Believing it as well let anyone who
 * reached nginx directly — a self-hosted install publishes HTTP_PORT on every
 * interface even behind the tls profile's Caddy — send a fresh address with
 * each request and walk around every throttle keyed on the IP, and choose the
 * address auth.log and fail2ban act on.
 *
 * Proto, host and port stay trusted: they are how the app learns the request
 * was HTTPS behind the proxy (secure cookies, HSTS, Google's redirect_uri), and
 * a client forging them only misleads its own response — every mailed link is
 * built in a queue worker, from APP_URL.
 *
 * An explicit list is a proxy somewhere nginx's private ranges do not cover —
 * another machine with a public address — and keeps the framework's full set,
 * X-Forwarded-For included, from exactly those addresses.
 */
class ProxyTrust
{
    /** The header bitmask for trustProxies(), given TRUSTED_PROXIES' value. */
    public static function headers(string $proxies): int
    {
        $all = Request::HEADER_X_FORWARDED_FOR
            | Request::HEADER_X_FORWARDED_HOST
            | Request::HEADER_X_FORWARDED_PORT
            | Request::HEADER_X_FORWARDED_PROTO
            | Request::HEADER_X_FORWARDED_PREFIX
            | Request::HEADER_X_FORWARDED_AWS_ELB;

        return self::isWildcard($proxies) ? $all & ~Request::HEADER_X_FORWARDED_FOR : $all;
    }

    /** @return string|list<string> what trustProxies(at:) takes */
    public static function at(string $proxies): string|array
    {
        return self::isWildcard($proxies)
            ? '*'
            : array_values(array_filter(array_map('trim', explode(',', $proxies))));
    }

    private static function isWildcard(string $proxies): bool
    {
        return trim($proxies) === '*';
    }
}
