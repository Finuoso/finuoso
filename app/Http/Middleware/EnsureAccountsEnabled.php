<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Guards the account/ledger/transaction/import routes for users who have turned the
 * Accounts feature off in Settings → General. 404 rather than 403: to that user the
 * ledger does not exist, and a "forbidden" would imply it is someone else's.
 */
class EnsureAccountsEnabled
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless($request->user()?->settings->accounts_enabled, 404);

        return $next($request);
    }
}
