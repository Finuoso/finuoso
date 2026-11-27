<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Guards the MySQL CI job against a false pass.
 *
 * phpunit.xml pins DB_CONNECTION=sqlite / DB_DATABASE=:memory: for local runs.
 * The MySQL job overrides those with real environment variables, which works
 * only because PHPUnit leaves an already-set environment variable alone unless
 * the <env> element carries force="true". If that ever changes, the MySQL job
 * would silently run the entire suite on SQLite and report green — which is
 * exactly the outcome the job exists to rule out.
 *
 * Each CI job therefore declares which driver it believes it is exercising via
 * EXPECT_DB_DRIVER, and this asserts the belief was correct. Unset locally,
 * where the test is a no-op.
 */
class DatabaseDriverTest extends TestCase
{
    public function test_the_suite_runs_on_the_driver_ci_expects(): void
    {
        $expected = env('EXPECT_DB_DRIVER');

        if ($expected === null || $expected === '') {
            $this->markTestSkipped('EXPECT_DB_DRIVER is not set; only CI pins the driver.');
        }

        $this->assertSame($expected, DB::connection()->getDriverName());
    }
}
