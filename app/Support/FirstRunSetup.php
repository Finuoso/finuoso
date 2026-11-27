<?php

namespace App\Support;

/**
 * The first-run setup rule: a fresh install creates its administrator at /setup,
 * not from the console, and only somebody who can read the install's own logs can
 * do it.
 *
 * Open while the deployment has no administrator who can sign in
 * (AdminRoster::hasActiveAdmin()), closed for good once it has one — the delete
 * and suspend guards both refuse the last administrator, so an install that has
 * been claimed never reopens by any route a signed-in user can take.
 *
 * Open is not the same as unguarded. An install on the `tls` profile is on the
 * Internet within minutes of `docker compose up`, and new certificates are watched,
 * so "whoever arrives first becomes the administrator" would hand a scanner the
 * install. The page therefore asks for a setup code that the `release` container
 * prints (`finuoso:setup-code`). The code is **derived** from APP_KEY rather than
 * stored: nothing to migrate, nothing to clean up, and it stops mattering the
 * moment an administrator exists because the page stops answering.
 */
final class FirstRunSetup
{
    /** Crockford base32: no I, L, O or U, so a code read off a terminal is unambiguous. */
    private const ALPHABET = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';

    public static function isOpen(): bool
    {
        return ! AdminRoster::hasActiveAdmin();
    }

    /** Twelve characters in three groups (60 bits), e.g. `7KQ4-M9XD-2RTA`. */
    public static function code(): string
    {
        $mac = hash_hmac('sha256', 'finuoso:first-run-setup', (string) config('app.key'), true);

        $bits = '';
        foreach (str_split(substr($mac, 0, 8)) as $byte) {
            $bits .= str_pad(decbin(ord($byte)), 8, '0', STR_PAD_LEFT);
        }

        $code = '';
        for ($i = 0; $i < 60; $i += 5) {
            $code .= self::ALPHABET[bindec(substr($bits, $i, 5))];
        }

        return implode('-', str_split($code, 4));
    }

    /**
     * Whether a typed code is this install's. Forgiving about how it was typed —
     * case, dashes, spaces, and the letters Crockford reads as digits — and
     * constant-time about the comparison.
     */
    public static function matches(?string $input): bool
    {
        return hash_equals(self::normalize(self::code()), self::normalize((string) $input));
    }

    private static function normalize(string $code): string
    {
        return strtr(strtoupper((string) preg_replace('/[^0-9A-Za-z]/', '', $code)), 'OIL', '011');
    }
}
