<?php

namespace App\Support;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

/**
 * One kind of record in the data export, and what happens to each of its
 * columns on the way out.
 *
 * Every column has to be accounted for: kept as it is, turned into a ref,
 * remapped (a JSON value with ids inside it), derived (several columns merged
 * into one field) or omitted with a reason. A column that is none of these is
 * left out, because leaving it out is the failure that cannot leak anything.
 * `UserDataExportTest` then fails until somebody decides what it is.
 */
final class UserDataSection
{
    /**
     * Omitted from every table. The id is a database fact rather than the
     * user's (it is a global counter, so it tells the reader how much the whole
     * platform holds). `user_id` is the same person on every row. The two
     * timestamps are bookkeeping; the dates that mean something (`started_on`,
     * `applied_at`, `closed_at`) are ordinary columns and are kept.
     */
    public const ALWAYS_OMITTED = ['id', 'user_id', 'created_at', 'updated_at'];

    /** @var list<string>|null */
    private ?array $fields = null;

    /**
     * @param  list<string>  $keep  exported under their own names
     * @param  array<string, string>  $refs  foreign key column => the section it points into
     * @param  array<string, array<string, string>>  $json  JSON column => [embedded id key => section]
     * @param  array<string, array{columns: list<string>, using: Closure(Model, UserDataRefs): mixed}>  $derived  output field => the columns it replaces and how it is built
     * @param  array<string, string>  $omit  column => why it is not exported
     */
    public function __construct(
        public readonly string $name,
        public readonly string $prefix,
        public readonly Builder $query,
        public readonly array $keep = [],
        public readonly array $refs = [],
        public readonly array $json = [],
        public readonly array $derived = [],
        public readonly array $omit = [],
    ) {}

    public function table(): string
    {
        return $this->query->getModel()->getTable();
    }

    /**
     * Every column this section says something about.
     *
     * @return list<string>
     */
    public function classified(): array
    {
        return array_values(array_unique([
            ...self::ALWAYS_OMITTED,
            ...$this->keep,
            ...array_keys($this->refs),
            ...array_keys($this->json),
            ...array_merge([], ...array_column($this->derived, 'columns')),
            ...array_keys($this->omit),
        ]));
    }

    /**
     * The fields a row carries, in the table's own column order, with `ref`
     * first. A foreign key is named for what it points at (`category_id`
     * becomes `category`), since the value is no longer an id.
     *
     * @return list<string>
     */
    public function fields(): array
    {
        if ($this->fields !== null) {
            return $this->fields;
        }

        $fields = ['ref'];

        foreach (Schema::getColumnListing($this->table()) as $column) {
            if (in_array($column, $this->keep, true) || isset($this->json[$column])) {
                $fields[] = $column;
            } elseif (isset($this->refs[$column])) {
                $fields[] = self::refName($column);
            } else {
                foreach ($this->derived as $field => $spec) {
                    if (($spec['columns'][0] ?? null) === $column) {
                        $fields[] = $field;
                    }
                }
            }
        }

        return $this->fields = $fields;
    }

    /**
     * One model as an export row. `toArray()` applies the casts, so a date
     * reads as a date and an enum as its stored value.
     *
     * @return array<string, mixed>
     */
    public function row(Model $model, string $ref, UserDataRefs $refs): array
    {
        $values = $model->toArray();
        $row = [];

        foreach ($this->fields() as $field) {
            $row[$field] = null;
        }

        $row['ref'] = $ref;

        foreach ($this->keep as $column) {
            $row[$column] = $values[$column] ?? null;
        }

        foreach ($this->refs as $column => $section) {
            $row[self::refName($column)] = $refs->for($section, $model->getAttribute($column));
        }

        foreach ($this->json as $column => $keys) {
            $row[$column] = self::remap($values[$column] ?? null, $keys, $refs);
        }

        foreach ($this->derived as $field => $spec) {
            $row[$field] = ($spec['using'])($model, $refs);
        }

        return $row;
    }

    /**
     * `category_id` → `category`, `debt_ids` → `debts`.
     */
    public static function refName(string $key): string
    {
        return preg_replace(['/_id$/', '/_ids$/'], ['', 's'], $key);
    }

    /**
     * Walks a JSON value and swaps every id it names for a ref, renaming the
     * key to match. Recursive because some shapes nest their ids a level down
     * (a balance transfer's `sources[].debt_id`). An id that no longer matches
     * a record (a widget pinned to a deleted account) becomes null; its number
     * never reaches the file.
     */
    private static function remap(mixed $value, array $keys, UserDataRefs $refs): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        $out = [];

        foreach ($value as $key => $item) {
            if (is_string($key) && isset($keys[$key])) {
                $out[self::refName($key)] = is_array($item)
                    ? array_values(array_map(fn ($id) => $refs->for($keys[$key], $id), $item))
                    : $refs->for($keys[$key], $item);
            } else {
                $out[$key] = self::remap($item, $keys, $refs);
            }
        }

        return $out;
    }
}
