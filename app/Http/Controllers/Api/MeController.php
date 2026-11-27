<?php

namespace App\Http\Controllers\Api;

use App\Enums\CashFlow;
use App\Http\Controllers\Controller;
use App\Support\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Number;

/**
 * Who this token belongs to and how the app should talk to them — the one
 * /api/v1 route that names no scope, since a client that cannot ask whose
 * account it is holding cannot show anything at all.
 *
 * The cash-flow words come back already resolved, the cash-flow wording rule
 * applied to a second client: the phone must say "Income" where the web app
 * does, and a vocabulary re-derived from the setting's value is a copy of
 * CashFlowTerms that would drift from it.
 */
class MeController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $user = $request->user();
        $terms = CurrentUser::cashFlowTerms();

        return response()->json(['data' => [
            'name' => $user->name,
            'email' => $user->email,
            'accounts_enabled' => (bool) $user->settings->accounts_enabled,
            'cash_flow' => collect(CashFlow::cases())->mapWithKeys(fn (CashFlow $flow) => [
                strtolower($flow->name) => [
                    'heading' => $terms->heading($flow),
                    'noun' => $terms->noun($flow),
                    'total' => $terms->total($flow),
                ],
            ]),
            'scopes' => array_values($user->token()?->oauth_scopes ?? []),
            // What every money string is in: the one app-wide setting the web
            // app's own formatting reads (App\Support\Money), never per user.
            'currency' => Number::defaultCurrency(),
            // The contract version and the oldest app build still served, so
            // an app can warn before EnsureSupportedAppVersion starts refusing.
            'api' => [
                'version' => '1',
                'min_app_version' => config('finuoso.api.min_app_version'),
            ],
        ]]);
    }
}
