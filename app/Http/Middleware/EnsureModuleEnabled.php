<?php

namespace App\Http\Middleware;

use App\Modules\ModuleRegistry;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Guards an optional tool's routes (`module:<key>`). 404 rather than 403, for
 * EnsureAccountsEnabled's reason: to a user who has not turned the tool on, or on
 * an instance that does not offer it, the page does not exist. Settings → Tools is
 * where it is turned on, and that page is outside every module group.
 */
class EnsureModuleEnabled
{
    public function __construct(private ModuleRegistry $modules) {}

    public function handle(Request $request, Closure $next, string $module): Response
    {
        abort_unless($this->modules->isEnabled($module, $request->user()), 404);

        return $next($request);
    }
}
