<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\AccountResource;
use App\Models\Account;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

/**
 * The ledger accounts, open ones only — what the navbar's Accounts menu lists,
 * less its show_in_menu decluttering, which is a web-page choice. Behind
 * `accounts-enabled` like every ledger route.
 */
class AccountController extends Controller
{
    public function index(): AnonymousResourceCollection
    {
        return AccountResource::collection(
            Account::visible()->where('active', true)->orderBy('name')
                ->when(config('finuoso.bank_sync.enabled'), fn ($query) => $query->with('bankFeed.connection'))->get()
        );
    }
}
