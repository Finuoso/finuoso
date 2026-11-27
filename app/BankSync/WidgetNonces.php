<?php

namespace App\BankSync;

use Illuminate\Contracts\Session\Session;

/**
 * The nonces a provider widget is opened with, issued by the page that draws
 * it and spent by the endpoint its answer posts to. A widget's answer travels
 * through the browser, so the provider's signature over *our* nonce is what
 * proves the access token is one it issued for this session — rather than one
 * pasted into a hand-made POST (the provider's verifyConnect() checks the
 * signature; this checks the nonce is ours and unspent).
 *
 * In the session, not a table: a nonce means nothing outside the session that
 * rendered it, and dies with it. Several are kept, newest last, so two open
 * tabs do not refuse each other's answer; each is spent exactly once.
 */
class WidgetNonces
{
    private const KEY = 'bank_sync.widget_nonces';

    /** A page load issues one; more than this many unspent means tabs long closed. */
    private const KEEP = 5;

    public function __construct(private Session $session) {}

    public function issue(): string
    {
        // 128 bits, URL-safe: it is concatenated into the signed message
        // verbatim, so a value with a dot in it would be ambiguous there.
        $nonce = rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '=');
        $issued = [...$this->session->get(self::KEY, []), $nonce];
        $this->session->put(self::KEY, array_slice($issued, -self::KEEP));

        return $nonce;
    }

    /** Whether this session issued the nonce and had not spent it — spending it either way. */
    public function consume(mixed $nonce): bool
    {
        $issued = $this->session->get(self::KEY, []);
        if (! is_string($nonce) || $nonce === '' || ! in_array($nonce, $issued, true)) {
            return false;
        }
        $this->session->put(self::KEY, array_values(array_filter($issued, fn ($n) => $n !== $nonce)));

        return true;
    }
}
