<?php

namespace App\Http\Middleware;

use App\Exceptions\CodedHttpException;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The one lever the server has over app builds already installed on phones:
 * a client that sends `X-Finuoso-App-Version` below
 * `finuoso.api.min_app_version` is answered 426 `upgrade_required`, and the
 * app shows an update screen instead of failing against a contract it no
 * longer matches.
 *
 * Opt-in on both sides, deliberately. With no minimum configured nothing is
 * refused, and a request with no header (or one that is not a dotted version)
 * passes — a script with a token, or a later MCP client, is not an app build
 * and has no version to be too old. Sits ahead of `auth:api` so that an
 * outdated build is told to update rather than to sign in again.
 *
 * The compatibility rule in docs/api-rules.md says when to raise the minimum.
 */
class EnsureSupportedAppVersion
{
    public const HEADER = 'X-Finuoso-App-Version';

    public function handle(Request $request, Closure $next): Response
    {
        $minimum = config('finuoso.api.min_app_version');
        $version = (string) $request->header(self::HEADER, '');

        if ($minimum && preg_match('/^\d+(\.\d+){0,3}$/', $version) && version_compare($version, (string) $minimum, '<')) {
            throw new CodedHttpException(426, 'upgrade_required', 'This version of the app is no longer supported. Update it to continue.');
        }

        return $next($request);
    }
}
