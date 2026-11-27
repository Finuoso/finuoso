<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Both halves of the idle-session warning's "are you still there?" flow —
 * resources/js/idle-session.js — call this same endpoint: it counts as "the
 * user is still here" (a session write, so last_activity actually advances
 * under SESSION_DRIVER=database) and, since it requires auth, its 401 is how
 * the client tells a session that already died from one that is still good.
 * Auth is enough of a gate on its own — an unauthenticated hit never reaches
 * here, so there is nothing else for this controller to check.
 */
class SessionKeepAliveController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $request->session()->put('idle_touch', now());

        return response()->json([]);
    }
}
