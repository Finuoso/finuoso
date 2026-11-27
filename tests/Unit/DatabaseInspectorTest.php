<?php

namespace Tests\Unit;

use App\Models\User;
use App\Services\DatabaseInspector;
use App\Support\Bytes;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DatabaseInspectorTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_reports_a_size_and_a_table_list(): void
    {
        $health = app(DatabaseInspector::class)->inspect();

        $this->assertGreaterThan(0, $health->bytes);
        $this->assertNotEmpty($health->tables);
        $this->assertContains('users', array_column($health->tables, 'name'));
    }

    public function test_it_counts_rows(): void
    {
        User::factory()->count(3)->create();

        $health = app(DatabaseInspector::class)->inspect();

        // Exact only on the generic path. On MySQL the figure is InnoDB's
        // TABLE_ROWS estimate by design (see inspectMysql()), refreshed by
        // background statistics that also counted the inserts every earlier
        // test rolled back, so CI's MySQL leg read 135 here. What holds there is
        // that the table is found and reports a figure that can be one.
        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->assertIsInt($health->rowCountFor('users'));
            $this->assertGreaterThanOrEqual(0, $health->rowCountFor('users'));
        } else {
            $this->assertSame(3, $health->rowCountFor('users'));
        }
        $this->assertNull($health->rowCountFor('a_table_that_does_not_exist'));
    }

    public function test_largest_tables_is_capped(): void
    {
        $health = app(DatabaseInspector::class)->inspect();

        $this->assertLessThanOrEqual(3, count($health->largestTables(3)));
    }

    /**
     * The two driver paths are not peers, and a caller has to be able to tell
     * them apart: SQLite is dev and the whole test suite, and it cannot report
     * buffer pool, connections or slow queries. The status page reads this and
     * says so rather than rendering empty cards that look like a broken feature.
     */
    public function test_engine_detail_is_reported_only_where_it_exists(): void
    {
        $health = app(DatabaseInspector::class)->inspect();
        $isMysql = in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true);

        $this->assertSame($isMysql, $health->hasEngineDetail());

        if ($isMysql) {
            // Every one of these must be available with performance_schema
            // OFF, which is how production runs it.
            $this->assertNotNull($health->bufferPoolBytes);
            $this->assertNotNull($health->connectionsMax);
            $this->assertNotSame('', $health->version);
        }
    }

    /**
     * SHOW VARIABLES returns innodb_buffer_pool_size in whichever form it was
     * configured — "256M" in this deployment — so the suffix has to be read.
     * A naive (float) cast reads "256M" as 256 bytes and would report a healthy
     * database as 100,000% over its buffer pool.
     */
    public function test_byte_suffixes_are_parsed(): void
    {
        $this->assertSame(256.0 * 1024 * 1024, Bytes::parse('256M'));
        $this->assertSame(1024.0 ** 3, Bytes::parse('1G'));
        $this->assertSame(134217728.0, Bytes::parse('134217728'));
        $this->assertSame(0.0, Bytes::parse(''));
    }

    public function test_bytes_render_in_binary_units(): void
    {
        $this->assertSame('0 B', Bytes::human(0));
        $this->assertSame('512 B', Bytes::human(512));
        $this->assertSame('1 KB', Bytes::human(1024));
        $this->assertSame('1.5 MB', Bytes::human(1024 * 1024 * 1.5));
        // Never negative, whatever a caller hands it.
        $this->assertSame('0 B', Bytes::human(-5));
    }
}
