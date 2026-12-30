<?php

use App\Http\Controllers\Api\AccountController;
use App\Http\Controllers\Api\BankConnectionController;
use App\Http\Controllers\Api\BankReviewController;
use App\Http\Controllers\Api\BudgetController;
use App\Http\Controllers\Api\CategoryController;
use App\Http\Controllers\Api\ConnectionController;
use App\Http\Controllers\Api\CountsController;
use App\Http\Controllers\Api\GlanceController;
use App\Http\Controllers\Api\GuidanceController as ApiGuidanceController;
use App\Http\Controllers\Api\MeController;
use App\Http\Controllers\Api\ServerController;
use App\Http\Controllers\Api\TransactionController as ApiTransactionController;
use App\Http\Controllers\GuidanceController;
use App\Http\Controllers\TransactionController;
use App\Http\Middleware\EnsureSupportedAppVersion;
use App\Http\Middleware\EnsureTokenAudience;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| The client API — /api/v1
|--------------------------------------------------------------------------
|
| Every route here runs the `api` group (bootstrap/app.php): the gate, a
| bearer token, suspension, the strike recorder and the per-token limiter.
| **Every route but /me, /server and DELETE /connection names the scope it needs** with
| `scope:`, and a new route without one is a route any token can reach — ApiTest
| walks this file's routes and fails on one. Shaped for the mobile app alone: the MCP server
| ROADMAP plans calls services in-process rather than these. See
| docs/api-rules.md.
|
| Where the web app already has a JSON endpoint for the same act, the route
| points at that controller method rather than a copy of it — one
| implementation of "set this row's category", reached two ways.
|
*/

Route::get('/me', MeController::class)->name('api.me');

// Read before anyone has signed in, so no bearer token: the limiter then keys by address.
Route::get('/server', ServerController::class)
    ->withoutMiddleware(['auth:api', EnsureTokenAudience::class.':api'])->name('api.server');

// Signing out of the app ends its connection. Open to a build too old for the
// rest of the API, which has to be able to leave as well.
Route::delete('/connection', [ConnectionController::class, 'destroy'])
    ->withoutMiddleware(EnsureSupportedAppVersion::class)->name('api.connection.destroy');

Route::get('/glance', GlanceController::class)->middleware('scope:read:dashboard')->name('api.glance');

Route::get('/budget/{year}', [BudgetController::class, 'show'])
    ->whereNumber('year')->middleware('scope:read:budget')->name('api.budget');

Route::get('/categories', [CategoryController::class, 'index'])->middleware('scope:read:ledger')->name('api.categories');

Route::get('/guidance', [ApiGuidanceController::class, 'index'])->middleware('scope:read:guidance')->name('api.guidance');
Route::put('/guidance/{key}', [GuidanceController::class, 'update'])
    ->where('key', '[a-z0-9-]+')->middleware('scope:write:guidance')->name('api.guidance.update');

// The ledger, behind the same accounts-off 404 as every web ledger route.
Route::middleware('accounts-enabled')->group(function () {
    Route::get('/counts', CountsController::class)->middleware('scope:read:ledger')->name('api.counts');
    // A POST that writes nothing: a payee in a URL is a payee in every access log.
    Route::post('/categories/suggestion', [CategoryController::class, 'suggestion'])
        ->middleware('scope:read:ledger')->name('api.categories.suggestion');
    Route::get('/accounts', [AccountController::class, 'index'])->middleware('scope:read:ledger')->name('api.accounts');
    Route::get('/transactions', [ApiTransactionController::class, 'all'])->middleware('scope:read:ledger')->name('api.transactions.all');
    Route::get('/transactions/{transaction}', [ApiTransactionController::class, 'show'])
        ->middleware('scope:read:ledger')->name('api.transactions.show');
    Route::get('/accounts/{account}/transactions', [ApiTransactionController::class, 'index'])
        ->middleware('scope:read:ledger')->name('api.transactions');
    Route::post('/accounts/{account}/transactions', [ApiTransactionController::class, 'store'])
        ->middleware('scope:write:transactions')->name('api.transactions.store');

    Route::middleware('scope:write:transactions')->group(function () {
        Route::put('/transactions/{transaction}/category', [TransactionController::class, 'category'])->name('api.transactions.category');
        Route::put('/transactions/{transaction}/memo', [TransactionController::class, 'memo'])->name('api.transactions.memo');
        Route::put('/transactions/{transaction}/status', [TransactionController::class, 'status'])->name('api.transactions.status');
    });

    // Both 404 while bank sync is off (/me.bank_sync_enabled).
    Route::get('/bank-review', [BankReviewController::class, 'index'])->middleware('scope:read:ledger')->name('api.bank-review');
    Route::get('/bank-connections', [BankConnectionController::class, 'index'])->middleware('scope:read:ledger')->name('api.bank-connections');
    Route::middleware('scope:write:bank')->group(function () {
        Route::post('/bank-review/{remoteTransaction}', [BankReviewController::class, 'decide'])
            ->whereNumber('remoteTransaction')->name('api.bank-review.decide');
        Route::post('/bank-connections/{bankConnection}/sync', [BankConnectionController::class, 'sync'])
            ->middleware('throttle:bank-sync-now')->name('api.bank-connections.sync');
    });

    Route::middleware('scope:edit:transactions')->group(function () {
        Route::put('/transactions/{transaction}', [ApiTransactionController::class, 'update'])->name('api.transactions.update');
        Route::delete('/transactions/{transaction}', [ApiTransactionController::class, 'destroy'])->name('api.transactions.destroy');
    });
});
