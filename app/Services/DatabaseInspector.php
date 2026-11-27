<?php

namespace App\Services;

use App\Support\Bytes;
use App\Support\DatabaseHealth;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Reads the database's own account of itself: how big it is, which tables carry
 * that size, and — on MySQL — how the engine is coping. See
 * docs/status-reporting.md.
 *
 * **Driver-switched, and the two paths are not peers.** MySQL is what
 * production runs and is the path that answers the question the status page
 * exists for. SQLite is dev and the entire test suite, and its path is here so
 * that local work and CI are possible at all — not to be comprehensive.
 * DatabaseHealth::hasEngineDetail() is how a caller tells them apart, and the
 * page says which it is looking at rather than rendering empty cards that read
 * as a broken feature.
 *
 * Every MySQL query here works with **performance_schema off**, which is how
 * production runs (it buys back ~200 MB on a 2 GB host). information_schema,
 * SHOW GLOBAL STATUS and SHOW VARIABLES are all unaffected by that setting.
 * Adding a P_S-dependent figure would reopen a trade that was made deliberately.
 */
class DatabaseInspector
{
    public function inspect(): DatabaseHealth
    {
        $driver = DB::connection()->getDriverName();

        return match ($driver) {
            'mysql', 'mariadb' => $this->inspectMysql($driver),
            default => $this->inspectGeneric($driver),
        };
    }

    private function inspectMysql(string $driver): DatabaseHealth
    {
        $schema = DB::connection()->getDatabaseName();

        // TABLE_ROWS is InnoDB's estimate, not a count. That is the right trade
        // here: an exact count means a full scan of every table on a shared
        // vCPU, to answer a question ("is this table growing") that an estimate
        // answers just as well.
        $rows = DB::select(
            'select TABLE_NAME as name,
                    coalesce(DATA_LENGTH, 0) + coalesce(INDEX_LENGTH, 0) as bytes,
                    coalesce(TABLE_ROWS, 0) as row_count
               from information_schema.TABLES
              where TABLE_SCHEMA = ?
                and TABLE_TYPE = \'BASE TABLE\'
              order by bytes desc',
            [$schema],
        );

        $tables = array_map(fn ($row) => [
            'name' => (string) $row->name,
            'bytes' => (float) $row->bytes,
            'rows' => (int) $row->row_count,
        ], $rows);

        $status = $this->keyedPairs('show global status');
        $variables = $this->keyedPairs('show variables');

        return DatabaseHealth::make(
            driver: $driver,
            version: $variables['version'] ?? '',
            bytes: array_sum(array_column($tables, 'bytes')),
            tables: $tables,
            bufferPoolBytes: isset($variables['innodb_buffer_pool_size'])
                ? Bytes::parse($variables['innodb_buffer_pool_size'])
                : null,
            bufferPoolHitRate: $this->hitRate($status),
            connectionsPeak: isset($status['Max_used_connections'])
                ? (int) $status['Max_used_connections']
                : null,
            connectionsMax: isset($variables['max_connections'])
                ? (int) $variables['max_connections']
                : null,
            slowQueries: isset($status['Slow_queries']) ? (int) $status['Slow_queries'] : null,
            uptimeSeconds: isset($status['Uptime']) ? (int) $status['Uptime'] : null,
            // Only the handful worth keeping. The full SHOW GLOBAL STATUS is
            // ~500 rows, and storing all of it in every daily snapshot would
            // make the receipt larger than the thing it is a receipt for.
            status: array_intersect_key($status, array_flip([
                'Uptime', 'Threads_connected', 'Max_used_connections', 'Aborted_connects',
                'Slow_queries', 'Innodb_buffer_pool_reads', 'Innodb_buffer_pool_read_requests',
            ])),
        );
    }

    /**
     * The SQLite reading, and anything else that is not MySQL.
     *
     * Size comes from the page count rather than from the file, because the
     * connection may be `:memory:` — which is exactly what the test suite uses,
     * and what a filesize() would report as nothing at all.
     */
    private function inspectGeneric(string $driver): DatabaseHealth
    {
        $tables = [];
        $bytes = 0.0;
        $version = '';

        try {
            if ($driver === 'sqlite') {
                $pageCount = (int) (DB::selectOne('pragma page_count')->page_count ?? 0);
                $pageSize = (int) (DB::selectOne('pragma page_size')->page_size ?? 0);
                $bytes = (float) ($pageCount * $pageSize);
                $version = (string) (DB::selectOne('select sqlite_version() as v')->v ?? '');

                $names = array_map(
                    fn ($row) => (string) $row->name,
                    DB::select("select name from sqlite_master where type = 'table' and name not like 'sqlite_%' order by name"),
                );

                foreach ($names as $name) {
                    // Exact counts, affordable here only because this path runs
                    // against dev and test databases. It is one of the reasons
                    // this path is not offered as the production answer.
                    $count = (int) (DB::selectOne('select count(*) as c from "'.$name.'"')->c ?? 0);
                    $tables[] = ['name' => $name, 'bytes' => 0.0, 'rows' => $count];
                }

                usort($tables, fn (array $a, array $b) => $b['rows'] <=> $a['rows']);
            }
        } catch (Throwable $e) {
            // A status page that 500s because it could not measure itself is
            // worse than one reporting nothing. Every caller already handles an
            // empty reading, because that is also what a fresh install looks like.
            report($e);
        }

        return DatabaseHealth::make(
            driver: $driver,
            version: $version,
            bytes: $bytes,
            tables: $tables,
        );
    }

    /**
     * SHOW GLOBAL STATUS / SHOW VARIABLES as an associative array. Both return
     * two columns whose names differ by case across MySQL versions and by name
     * between the two statements, so read them positionally.
     *
     * @return array<string, string>
     */
    private function keyedPairs(string $statement): array
    {
        try {
            $out = [];

            foreach (DB::select($statement) as $row) {
                $values = array_values((array) $row);

                if (count($values) >= 2) {
                    $out[(string) $values[0]] = (string) $values[1];
                }
            }

            return $out;
        } catch (Throwable $e) {
            // A restricted grant can read information_schema without being
            // allowed SHOW GLOBAL STATUS. Losing the engine detail is a
            // degraded page; throwing is no page.
            report($e);

            return [];
        }
    }

    /**
     * How often InnoDB answered a read from the buffer pool rather than from
     * disk. **Cumulative since the server started**, not a rate over the last
     * minute — so it is a slow-moving average that a brief stall barely dents,
     * and the page prints uptime beside it so that is legible.
     */
    private function hitRate(array $status): ?float
    {
        $requests = (float) ($status['Innodb_buffer_pool_read_requests'] ?? 0);
        $reads = (float) ($status['Innodb_buffer_pool_reads'] ?? 0);

        if ($requests <= 0) {
            return null;
        }

        return round((1 - ($reads / $requests)) * 100, 3);
    }
}
