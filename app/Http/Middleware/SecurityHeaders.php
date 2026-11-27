<?php

namespace App\Http\Middleware;

use App\Support\ContentSecurityPolicy;
use App\Support\CspAllowances;
use App\Support\CspNonce;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Baseline response hardening for every web request. These are cheap headers
 * with no downside for this app (it never frames itself or loads cross-origin
 * documents), plus the Content-Security-Policy, which App\Support\ContentSecurityPolicy
 * builds in two halves — enforced for the directives nothing here uses, report-only
 * for the rest while the last two blockers are cleared.
 */
class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $response->headers->set('X-Frame-Options', 'DENY');
        $response->headers->set('X-Content-Type-Options', 'nosniff');
        $response->headers->set('Referrer-Policy', 'strict-origin-when-cross-origin');

        // The app asks for none of these, so deny them outright rather than
        // leaving the browser's own default in place. An injected iframe or a
        // future third-party script therefore cannot reach the camera, the
        // microphone or a location fix on the strength of this origin's
        // permissions. `interest-cohort` is the one entry that is not a device:
        // it opts the site out of topic-based ad profiling, which an app holding
        // financial histories should never be a signal for.
        $response->headers->set(
            'Permissions-Policy',
            'accelerometer=(), camera=(), geolocation=(), gyroscope=(), magnetometer=(), '
            .'microphone=(), payment=(), usb=(), interest-cohort=()'
        );

        // Severs the window-opener relationship, so a page this app opens — or
        // one that opened it — cannot reach back through `window.opener`. Named
        // here rather than left to `rel="noopener"` on individual links, which
        // is a thing every future link has to remember.
        $response->headers->set('Cross-Origin-Opener-Policy', 'same-origin');

        // Adobe's crossdomain.xml convention. Nothing serves one, but stating
        // `none` stops a future file dropped into public/ from silently granting
        // a Flash/PDF reader cross-origin read access to authenticated pages.
        $response->headers->set('X-Permitted-Cross-Domain-Policies', 'none');

        // Enforced, not report-only. script-src admits 'self' and this request's
        // nonce and nothing else, which is the property the whole exercise was
        // for: an injected <script> carries no nonce and an injected `onerror=`
        // is an attribute, so neither runs. Read after $next() so the one page
        // hosting a provider widget can have admitted its origins
        // (App\Support\CspAllowances) — that page's policy alone.
        $response->headers->set(
            'Content-Security-Policy',
            ContentSecurityPolicy::for(app(CspNonce::class)->value(), app(CspAllowances::class)->pull())
        );

        // Only advertise HSTS once the request actually arrived over TLS, so we
        // never pin browsers to HTTPS during plain-HTTP local development.
        if ($request->secure()) {
            $response->headers->set(
                'Strict-Transport-Security',
                'max-age=31536000; includeSubDomains'
            );
        }

        return $response;
    }
}
