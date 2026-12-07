<?php

namespace App\Support;

use Illuminate\Http\Request;

/**
 * The client address a rate limiter keys on.
 *
 * IPv4 as it is. IPv6 cut to its /64: one subscriber is routinely handed a
 * whole /64 and may use any address in it, so a limiter keyed on the full
 * address gave an attacker on one connection 2^64 fresh buckets. A /64 is the
 * smallest block one household is expected to hold, which is what an IPv4
 * address stands for here.
 */
class ThrottleKey
{
    public static function ip(Request $request): string
    {
        return self::forAddress((string) $request->ip());
    }

    public static function forAddress(string $address): string
    {
        if (! str_contains($address, ':')) {
            return $address;
        }

        $packed = @inet_pton($address);
        if ($packed === false || strlen($packed) !== 16) {
            return $address;
        }

        // An IPv4 client seen through a dual-stack socket (::ffff:a.b.c.d) is
        // that IPv4 address; its /64 would be every such client at once.
        if (str_starts_with($packed, str_repeat("\0", 10)."\xff\xff")) {
            return (string) inet_ntop(substr($packed, 12));
        }

        return inet_ntop(substr($packed, 0, 8).str_repeat("\0", 8)).'/64';
    }
}
