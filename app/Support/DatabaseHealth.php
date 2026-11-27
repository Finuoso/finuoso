<?php

namespace App\Support;

/**
 * What the database looks like from the outside right now — see
 * App\Services\DatabaseInspector and docs/status-reporting.md.
 *
 * A reading, never a commitment: nothing here is stored by the object itself.
 * The daily snapshot copies a few figures out of it; everything else is
 * recomputed each time the page is opened.
 *
 * **Every figure is available with performance_schema switched off**, which is
 * how production runs it the hosting operator's production env template to save ~200 MB on a 2 GB
 * host. information_schema, SHOW GLOBAL STATUS and SHOW VARIABLES are all
 * unaffected by that setting. Nothing here may come to depend on P_S without
 * that trade being reopened.
 */
final class DatabaseHealth
{
    /**
     * @param  list<array{name: string, bytes: float, rows: int}>  $tables  largest first
     * @param  array<string, string>  $status  raw SHOW GLOBAL STATUS values kept for the snapshot receipt
     */
    private function __construct(
        public readonly string $driver,
        public readonly string $version,
        public readonly float $bytes,
        public readonly array $tables,
        public readonly ?float $bufferPoolBytes,
        public readonly ?float $bufferPoolHitRate,
        public readonly ?int $connectionsPeak,
        public readonly ?int $connectionsMax,
        public readonly ?int $slowQueries,
        public readonly ?int $uptimeSeconds,
        public readonly array $status,
    ) {}

    /** @param list<array{name: string, bytes: float, rows: int}> $tables */
    public static function make(
        string $driver,
        string $version,
        float $bytes,
        array $tables,
        ?float $bufferPoolBytes = null,
        ?float $bufferPoolHitRate = null,
        ?int $connectionsPeak = null,
        ?int $connectionsMax = null,
        ?int $slowQueries = null,
        ?int $uptimeSeconds = null,
        array $status = [],
    ): self {
        return new self(
            $driver,
            $version,
            $bytes,
            array_values($tables),
            $bufferPoolBytes,
            $bufferPoolHitRate,
            $connectionsPeak,
            $connectionsMax,
            $slowQueries,
            $uptimeSeconds,
            $status,
        );
    }

    /**
     * Whether this reading carries the engine internals, or only a size.
     *
     * False on SQLite, which is dev and the whole test suite. The page reads
     * this and says so, rather than rendering empty cards that look like a
     * broken feature — the SQLite path exists so local work is possible, not
     * to be comprehensive.
     */
    public function hasEngineDetail(): bool
    {
        return $this->bufferPoolBytes !== null;
    }

    public function rowCountFor(string $table): ?int
    {
        foreach ($this->tables as $row) {
            if ($row['name'] === $table) {
                return $row['rows'];
            }
        }

        return null;
    }

    /** @return list<array{name: string, bytes: float, rows: int}> */
    public function largestTables(int $limit = 10): array
    {
        return array_slice($this->tables, 0, $limit);
    }

    /**
     * The receipt stored in status_snapshots.payload — enough to read one day
     * closely later without having kept a column per metric.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'driver' => $this->driver,
            'version' => $this->version,
            'bytes' => $this->bytes,
            'tables' => $this->tables,
            'buffer_pool_bytes' => $this->bufferPoolBytes,
            'buffer_pool_hit_rate' => $this->bufferPoolHitRate,
            'connections_peak' => $this->connectionsPeak,
            'connections_max' => $this->connectionsMax,
            'slow_queries' => $this->slowQueries,
            'uptime_seconds' => $this->uptimeSeconds,
        ];
    }
}
