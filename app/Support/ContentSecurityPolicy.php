<?php

namespace App\Support;

/**
 * The policy SecurityHeaders emits, in two halves.
 *
 * One policy, enforced. It shipped in two halves a few hours apart: four free
 * directives first, then the whole thing once the last two things needing
 * `'unsafe-inline'` and `'unsafe-eval'` were gone — the thirteen inline
 * `onsubmit` handlers (now `resources/js/confirm-submit.js`) and Alpine's
 * standard build (now its CSP build). The report-only header that carried the
 * full policy in between has served its purpose and is gone.
 *
 * **script-src admits nothing but `'self'` and this request's nonce.** That is
 * the property worth protecting: an injected `<script>` has no nonce and an
 * injected `onerror=` is an attribute, so neither runs. Re-adding either unsafe
 * keyword gives that back, so a change that seems to need one is a change to
 * think about rather than to make.
 *
 * What the policy does allow, and why neither is an oversight:
 *
 * - `'unsafe-inline'` in **style-src**, for ~38 inline `style="…"` attributes. A
 *   nonce admits a `<style>` *element*, never a style attribute, so this is the
 *   price of those attributes rather than something the script work could remove.
 *   It is also much the smaller concession: injected CSS can restyle a page, but
 *   it cannot execute. The app has no inline `<style>` blocks at all.
 * - `data:` in **img-src**, which is Bootstrap's own doing: its form controls,
 *   accordion and close button all draw their glyphs from `url("data:image/svg+xml,…")`
 *   inside the compiled stylesheet. Dropping it removes the select chevron and
 *   the checkbox tick app-wide.
 */
final class ContentSecurityPolicy
{
    /**
     * `frame-ancestors` restates X-Frame-Options in the modern header and is the
     * one browsers still act on; `base-uri` stops an injected `<base>` from
     * re-pointing every relative URL on the page; `form-action` stops an injected
     * form posting a session's data off-site; `object-src` closes the plugin
     * surface outright.
     *
     * `$extra` is one page's widening (App\Support\CspAllowances, already
     * validated as https origins on a fixed set of directives). A directive
     * this policy does not state — `frame-src` — starts from what it falls back
     * to, `default-src 'self'`, so admitting a frame never loses the page's own.
     *
     * @param  array<string, list<string>>  $extra
     */
    public static function for(string $nonce, array $extra = []): string
    {
        $dev = self::devServerOrigin();
        $http = $dev === null ? [] : [$dev];
        $socket = $dev === null ? [] : [self::asWebSocket($dev)];

        $sources = [
            // 'report-sample' grants nothing: it asks the browser to put the
            // first 40 characters of a blocked inline script into its report,
            // which is how a violation names the script it was about.
            'script-src' => ["'self'", "'nonce-{$nonce}'", "'report-sample'", ...$http],
            'style-src' => ["'self'", "'unsafe-inline'", ...$http],
            'img-src' => ["'self'", 'data:'],
            'font-src' => ["'self'"],
            'connect-src' => ["'self'", ...$http, ...$socket],
        ];
        // Pulled out of the loop below so it keeps its place after base-uri:
        // only the OAuth consent screen ever widens it (CspAllowances::
        // allowFormRedirects), and every other page's header is unchanged.
        $formAction = array_values(array_unique(["'self'", ...($extra['form-action'] ?? [])]));
        unset($extra['form-action']);

        foreach ($extra as $directive => $list) {
            $sources[$directive] = array_values(array_unique([...($sources[$directive] ?? ["'self'"]), ...$list]));
        }

        return self::join([
            "default-src 'self'",
            ...array_map(fn (string $directive, array $list) => $directive.' '.implode(' ', $list), array_keys($sources), $sources),
            "base-uri 'self'",
            'form-action '.implode(' ', $formAction),
            "frame-ancestors 'none'",
            "object-src 'none'",
            // Enforced *and* reported. A blocked script does not throw — it
            // simply never runs — so without this a violation in the field is a
            // control that quietly does nothing and nobody hears about it. The
            // pages were walked in a real browser before enforcement, but a beta
            // is the first time this policy meets extensions and browsers nobody
            // here has. report-uri is deprecated and is what actually works
            // across browsers today; report-to needs a Reporting-Endpoints
            // header and is not worth a second moving part yet.
            'report-uri '.route('csp.report'),
        ]);
    }

    /**
     * In dev the page loads its CSS and JS from the Vite dev server rather than
     * from public/build, at whatever host VITE_HMR_HOST names — so a policy that
     * only allows 'self' leaves a remote browser with unstyled, script-free HTML,
     * which is the same failure the VITE_HMR_HOST note in docs/architecture.md describes and
     * is just as confusing to diagnose. Reading public/hot is how Laravel itself
     * decides the same question.
     *
     * The double gate is deliberate. `vite build` removes public/hot, and the
     * production image builds its assets, so the file should never exist there —
     * but a stray copy of it would otherwise quietly widen the live policy to
     * trust an arbitrary origin, and that is not a failure anyone would notice.
     */
    private static function devServerOrigin(): ?string
    {
        if (app()->isProduction()) {
            return null;
        }

        $path = public_path('hot');

        if (! is_file($path)) {
            return null;
        }

        $url = trim((string) file_get_contents($path));

        return $url === '' ? null : rtrim($url, '/');
    }

    /**
     * HMR opens a websocket back to the same host and port, and ws:// is a
     * different scheme as far as connect-src is concerned.
     */
    private static function asWebSocket(string $origin): string
    {
        return str_starts_with($origin, 'https://')
            ? 'wss://'.substr($origin, 8)
            : 'ws://'.substr($origin, 7);
    }

    /** @param  list<string>  $directives */
    private static function join(array $directives): string
    {
        return implode('; ', $directives);
    }
}
