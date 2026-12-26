<?php

namespace Tests\Feature;

use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * An install that serves from SQLite has several processes writing one file. A
 * transaction that reads before it writes, as the rate limiter's counter does on
 * every API request, must take the write lock when it opens: if another process
 * writes in between, SQLite refuses the later write at once, whatever the busy
 * timeout. In memory there is only one connection, so this uses a file.
 */
class SqliteWriteLockTest extends TestCase
{
    private string $file;

    protected function setUp(): void
    {
        parent::setUp();

        $this->file = tempnam(sys_get_temp_dir(), 'lock');

        foreach (['first', 'second'] as $name) {
            config(["database.connections.{$name}" => [
                ...config('database.connections.sqlite'),
                'url' => null,
                'database' => $this->file,
                'journal_mode' => 'wal',
                'busy_timeout' => 0,
            ]]);
        }

        DB::connection('first')->statement('create table counters (hits integer)');
        DB::connection('first')->table('counters')->insert(['hits' => 1]);
    }

    protected function tearDown(): void
    {
        DB::purge('first');
        DB::purge('second');
        array_map(unlink(...), glob($this->file.'*'));

        parent::tearDown();
    }

    public function test_a_transaction_that_reads_first_can_still_write(): void
    {
        $refused = false;

        DB::connection('first')->transaction(function (Connection $first) use (&$refused): void {
            $hits = $first->table('counters')->value('hits');

            try {
                DB::connection('second')->table('counters')->update(['hits' => 10]);
            } catch (QueryException) {
                // Its turn comes after this one; with a busy timeout it would wait.
                $refused = true;
            }

            $first->table('counters')->update(['hits' => $hits + 1]);
        });

        $this->assertTrue($refused);
        $this->assertSame(2, (int) DB::connection('second')->table('counters')->value('hits'));
    }
}
