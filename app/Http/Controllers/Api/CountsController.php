<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Account;
use Illuminate\Http\JsonResponse;

/**
 * How much is waiting for the user, for a badge: one request rather than a walk
 * through every ledger. The accounts are the ones GET /accounts lists, and each
 * figure is the length of that account's `review=1` listing, so a badge never
 * counts a row the phone cannot reach.
 */
class CountsController extends Controller
{
    public function __invoke(): JsonResponse
    {
        $accounts = Account::visible()->where('active', true)->orderBy('name')
            ->withCount(['transactions as needs_category' => fn ($query) => $query->needsCategory()])
            ->get();

        return response()->json(['data' => [
            'needs_category' => (int) $accounts->sum('needs_category'),
            'accounts' => $accounts->map(fn (Account $account) => [
                'id' => $account->id,
                'needs_category' => (int) $account->needs_category,
            ])->values(),
        ]]);
    }
}
