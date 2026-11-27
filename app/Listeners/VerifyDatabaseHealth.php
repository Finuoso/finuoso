<?php

namespace App\Listeners;

use Illuminate\Foundation\Events\DiagnosingHealth;
use Illuminate\Support\Facades\DB;

/**
 * Makes `/up` mean something. Laravel's health route returns 200 as soon as the
 * framework boots, which it does perfectly well with an unreachable database —
 * so an un-extended /up would report a healthy stack while every page 500s.
 * The deploy script and the nginx healthcheck both gate on this endpoint, so it
 * has to fail when the app cannot serve a request.
 *
 * Wired by Laravel's listener discovery off the DiagnosingHealth type-hint below,
 * NOT by AppServiceProvider like LogAuthEvent — an explicit listen() as well would
 * register it twice and open two connections per healthcheck.
 */
class VerifyDatabaseHealth
{
    public function handle(DiagnosingHealth $event): void
    {
        // Resolving the PDO instance opens the connection lazily; an unreachable
        // or misconfigured database throws here, which surfaces as a 500.
        DB::connection()->getPdo();
    }
}
