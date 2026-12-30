<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Support\AppSignIn;
use Illuminate\Http\JsonResponse;

/**
 * What an app needs before anybody has signed in: the client id to sign in
 * with, and the scopes this server knows, since asking for one it does not
 * know refuses the whole sign-in. Public, so it says nothing about who uses
 * the instance (the server-lookup rule in docs/api-rules.md).
 */
class ServerController extends Controller
{
    public function __invoke(): JsonResponse
    {
        return response()->json(['data' => [
            'client_id' => AppSignIn::clientId(),
            'scopes' => array_keys(config('finuoso.api.scopes')),
            'api' => [
                'version' => '1',
                'min_app_version' => config('finuoso.api.min_app_version'),
            ],
        ]]);
    }
}
