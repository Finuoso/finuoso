<?php

namespace App\Support;

/**
 * One nonce per request, shared by every script tag on the page and by the
 * Content-Security-Policy header that admits them.
 *
 * It is its own object, bound `scoped` in AppServiceProvider, rather than being
 * read back off the Vite instance — which is where Laravel normally keeps it.
 * The reason is the test suite: TestCase::setUp() calls withoutVite(), which
 * swaps that instance for a fake whose __call returns an empty string, so a
 * header built from Vite::cspNonce() would silently say `'nonce-'` in every
 * feature test while the views rendered `nonce=""`. Both halves would agree,
 * both would be wrong, and nothing would fail. Owning the value here means the
 * header and the markup are pinned to the same real nonce in tests too.
 *
 * Vite is still *told* the nonce (see AppServiceProvider::boot) so the tags
 *
 * @vite renders carry it as well.
 */
final class CspNonce
{
    private readonly string $value;

    public function __construct()
    {
        // 128 bits, which is the minimum the CSP specification asks for.
        $this->value = base64_encode(random_bytes(16));
    }

    public function value(): string
    {
        return $this->value;
    }
}
