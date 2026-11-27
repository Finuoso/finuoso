<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use PDOException;
use Tests\TestCase;

class HealthCheckTest extends TestCase
{
    public function test_up_reports_healthy_when_the_database_is_reachable(): void
    {
        $this->get('/up')->assertOk();
    }

    public function test_up_fails_when_the_database_is_unreachable(): void
    {
        // The whole point of VerifyDatabaseHealth: a booted framework with a dead
        // database must not answer 200, or deploy.sh green-lights a broken stack.
        DB::shouldReceive('connection')
            ->andThrow(new PDOException('SQLSTATE[HY000] [2002] Connection refused'));
        $this->allowTeardownDisconnect();

        $this->get('/up')->assertStatus(500);
    }

    public function test_the_database_is_probed_once_per_healthcheck(): void
    {
        // Listener discovery already wires VerifyDatabaseHealth off its
        // DiagnosingHealth type-hint, so an explicit Event::listen in
        // AppServiceProvider would double-register it and probe twice per request.
        // nginx polls /up every 15s on both app containers; this is the guard
        // against re-adding one.
        DB::shouldReceive('connection->getPdo')->once();
        $this->allowTeardownDisconnect();

        $this->get('/up')->assertOk();
    }

    /**
     * Laravel's test lifecycle (new between 13.38 and 13.43) disconnects every resolved
     * connection on teardown, asking the (here mocked) manager for them.
     */
    private function allowTeardownDisconnect(): void
    {
        DB::shouldReceive('getConnections')->andReturn([]);
    }
}
