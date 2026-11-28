<?php

namespace App\Support;

use InvalidArgumentException;

/**
 * Sources one response's Content-Security-Policy admits on top of the
 * app-wide policy — the per-page extension point a provider widget needs
 * (Teller Connect's script and frame), and nothing else uses.
 *
 * Bound `scoped` like CspNonce, so an allowance lives for one request: the
 * controller that renders the widget asks for it, SecurityHeaders reads it
 * after `$next()`, and no other page's policy is ever widened. Asked for by
 * the page that draws the widget rather than declared globally, because the
 * property worth keeping is that every other page still admits only `'self'`
 * and the nonce.
 *
 * Only a fixed set of directives, and only plain https origins: a keyword
 * (`'unsafe-inline'`, `'unsafe-eval'`, `*`, a `data:` scheme) is refused
 * outright, since one of those would undo the whole policy on that page.
 */
final class CspAllowances
{
    public const DIRECTIVES = ['script-src', 'frame-src', 'connect-src', 'img-src', 'style-src', 'font-src'];

    /** @var array<string, list<string>> */
    private array $sources = [];

    /**
     * @param  array<string, list<string>>  $sources  directive => sources
     *
     * @throws InvalidArgumentException for a directive outside DIRECTIVES or a source that is not an https origin
     */
    public function allow(array $sources): void
    {
        foreach ($sources as $directive => $list) {
            if (! in_array($directive, self::DIRECTIVES, true)) {
                throw new InvalidArgumentException("A page may not widen [{$directive}].");
            }
            foreach ($list as $source) {
                if (! self::isOrigin($source)) {
                    throw new InvalidArgumentException("[{$source}] is not an https origin a page may admit.");
                }
                if (! in_array($source, $this->sources[$directive] ?? [], true)) {
                    $this->sources[$directive][] = $source;
                }
            }
        }
    }

    /**
     * Admit the places an OAuth client's redirect may send the browser, into
     * `form-action` — the OAuth consent screen's widening, and the only one.
     *
     * Its own method rather than another entry in DIRECTIVES because the source
     * it takes is not an https origin: the mobile app's redirect is a
     * private-use scheme (`finuoso://auth`), and browsers enforce `form-action`
     * on the *redirect* that answers a form post as well as on the post — so
     * the Allow button would otherwise post, get its redirect back, and go
     * nowhere, silently. The URIs are the client's registered ones, which an
     * operator wrote; a scheme that could run or embed content is refused even
     * so, since admitting one would undo the directive.
     *
     * @param  list<string>  $redirectUris
     *
     * @throws InvalidArgumentException for a URI that is neither an https origin nor a private-use scheme
     */
    public function allowFormRedirects(array $redirectUris): void
    {
        foreach ($redirectUris as $uri) {
            $scheme = strtolower((string) parse_url($uri, PHP_URL_SCHEME));

            $source = match (true) {
                $scheme === 'https' => self::originOf($uri),
                $scheme === 'http' => self::loopbackOriginOf($uri),
                preg_match('/^[a-z][a-z0-9+.-]*$/', $scheme) === 1
                    && ! in_array($scheme, self::UNSAFE_SCHEMES, true) => $scheme.':',
                default => null,
            };

            if ($source === null) {
                throw new InvalidArgumentException("[{$uri}] is not a redirect a page may admit.");
            }

            if (! in_array($source, $this->sources['form-action'] ?? [], true)) {
                $this->sources['form-action'][] = $source;
            }
        }
    }

    /** Schemes that load, run or embed content, rather than hand a URL to an app. */
    private const UNSAFE_SCHEMES = ['http', 'javascript', 'data', 'blob', 'filesystem', 'file', 'about', 'vbscript', 'ws', 'wss'];

    /**
     * A loopback redirect — `http://localhost:PORT` or `http://127.0.0.1:PORT` —
     * which is how a native client on the user's own machine (a coding agent
     * connecting to the MCP server) receives its code (RFC 8252 §7.3). Plain
     * http, but it never leaves the machine the browser is on, so admitting it
     * loads nothing from anywhere; every other http URI is still refused.
     */
    private static function loopbackOriginOf(string $uri): ?string
    {
        $host = parse_url($uri, PHP_URL_HOST);
        $port = parse_url($uri, PHP_URL_PORT);

        if (! in_array($host, ['localhost', '127.0.0.1', '[::1]'], true)
            || parse_url($uri, PHP_URL_USER) !== null) {
            return null;
        }

        return 'http://'.$host.($port ? ':'.$port : '');
    }

    private static function originOf(string $uri): ?string
    {
        $host = parse_url($uri, PHP_URL_HOST);
        $port = parse_url($uri, PHP_URL_PORT);
        $origin = 'https://'.$host.($port ? ':'.$port : '');

        return is_string($host) && self::isOrigin($origin) ? $origin : null;
    }

    /**
     * The allowances, spent: whichever response reads them is the only one
     * they widen. Scoped binding alone does not promise that — a process
     * serving several requests (the test client, a long-lived worker) keeps
     * a scoped instance until something forgets it.
     *
     * @return array<string, list<string>>
     */
    public function pull(): array
    {
        [$sources, $this->sources] = [$this->sources, []];

        return $sources;
    }

    /**
     * `https://host`, `https://*.host`, an optional port and an optional path —
     * nothing that could close the directive (`;`, `,`), quote a keyword or
     * carry whitespace.
     */
    private static function isOrigin(mixed $source): bool
    {
        return is_string($source)
            && preg_match('#^https://(\*\.)?[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+(:\d{1,5})?(/[A-Za-z0-9._~/-]*)?$#', $source) === 1;
    }
}
