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
     * @param  array<string, array{columns: list<string>, using: Closure(Model, UserDataRefs): mixed, restore?: Closure(mixed, UserDataRestoreRefs): array<string, mixed>, points_at?: list<string>}>  $derived  output field => the columns it replaces, how it is built, and how a restore turns it back into those columns (and which sections it names)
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
     * One export row back as the columns to write: the inverse of `row()`, so
     * the declaration that wrote a section is the one that reads it back.
     *
     * Only the fields the row carries are returned. A field missing from the
     * file (one an older export did not have yet) is left to the column's
     * default, which is what the migration that added the column gave every
     * row that existed then, so an older file restores as the account was.
     * A self-reference (a transfer's other leg) is left out here, since the row
     * it names may not exist yet: see `selfRefs()`.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    public function attributes(array $row, UserDataRestoreRefs $refs): array
    {
        $attributes = [];

        foreach ($this->keep as $column) {
            if (array_key_exists($column, $row)) {
                $attributes[$column] = $row[$column];
            }
        }

        $attributes = array_merge($attributes, $this->foreignKeys($row, $refs));

        foreach ($this->json as $column => $keys) {
            if (array_key_exists($column, $row)) {
                $attributes[$column] = self::unmap($row[$column], $keys, $refs);
            }
        }

        foreach ($this->derived as $field => $spec) {
            if (isset($spec['restore']) && array_key_exists($field, $row)) {
                $attributes = array_merge($attributes, ($spec['restore'])($row[$field], $refs));
            }
        }

        return $attributes;
    }

    /**
     * One row's foreign keys into other sections, as column => id. Apart from
     * `attributes()` so a restore can build a row before the records it points
     * at exist, and fill these in once they do.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, int|null>
     */
    public function foreignKeys(array $row, UserDataRestoreRefs $refs): array
    {
        $ids = [];

        foreach ($this->refs as $column => $section) {
            $field = self::refName($column);

            if ($section !== $this->name && array_key_exists($field, $row)) {
                $ids[$column] = $refs->id($section, $row[$field]);
            }
        }

        return $ids;
    }

    /**
     * Foreign keys into this same section (a transfer's two legs), as column =>
     * row field. A restore writes them in a second pass, once every row of the
     * section exists, because each leg names the other.
     *
     * @return array<string, string>
     */
    public function selfRefs(): array
    {
        $self = [];

        foreach ($this->refs as $column => $section) {
            if ($section === $this->name) {
                $self[$column] = self::refName($column);
            }
        }

        return $self;
    }

    /**
     * Every other section a row of this one can name, through a foreign key,
     * an id inside JSON or a derived field. A restore writes those first.
     *
     * @return list<string>
     */
    public function pointsAt(): array
    {
        $sections = [
            ...array_values($this->refs),
            ...array_merge([], ...array_map('array_values', array_values($this->json))),
            ...array_merge([], ...array_map(fn (array $spec) => $spec['points_at'] ?? [], array_values($this->derived))),
        ];

        return array_values(array_diff(array_unique($sections), [$this->name]));
    }

    /**
     * `category_id` → `category`, `debt_ids` → `debts`.
     */
    public static function refName(string $key): string
    {
        // Kept, since a restore asks for the same few names once per row.
        static $names = [];

        return $names[$key] ??= preg_replace(['/_id$/', '/_ids$/'], ['', 's'], $key);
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

    /**
     * The inverse of `remap()`: every key `remap()` renamed is renamed back and
     * its ref swapped for the new record's id, at any depth. Only the keys the
     * section declares are touched, so a file cannot turn some other value in
     * the JSON into an id. Nor can it carry one ready made: `remap()` never
     * leaves a declared key under its own name, so a file that has one was
     * edited, and the number would name whatever record holds it here.
     */
    private static function unmap(mixed $value, array $keys, UserDataRestoreRefs $refs): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        $renamed = [];

        foreach ($keys as $key => $section) {
            $renamed[self::refName($key)] = [$key, $section];
        }

        $out = [];

        foreach ($value as $key => $item) {
            if (is_string($key) && isset($keys[$key])) {
                throw new UserDataRestoreRefused("A record in this file's {$keys[$key]} is named by number ({$key}) instead of by its ref, so nothing was restored.");
            }

            if (is_string($key) && isset($renamed[$key])) {
                [$original, $section] = $renamed[$key];
                $out[$original] = is_array($item)
                    ? array_values(array_map(fn ($ref) => $refs->id($section, $ref), $item))
                    : $refs->id($section, $item);
            } else {
                $out[$key] = self::unmap($item, $keys, $refs);
            }
        }

        return $out;
    }
}
