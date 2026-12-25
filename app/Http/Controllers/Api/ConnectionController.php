<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\ConnectedApps;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * An app ending its own connection when its user signs out of it — the
 * Security card's Disconnect, asked for from the other end.
 *
 * It ends the connection of the token it is called with and takes no id, so
 * a stolen token can disconnect only itself. That is also why it names no
 * scope: it gives nothing and takes away only what the caller holds. See the
 * disconnect rule in docs/api-rules.md.
 */
class ConnectionController extends Controller
{
    public function destroy(Request $request, ConnectedApps $connectedApps): JsonResponse
    {
        $user = $request->user();
        $connectedApps->revoke($user, $user->token()->oauth_access_token_id);

        return response()->json(['data' => ['disconnected' => true]]);
    }
}
