<?php

namespace App\Support;

/**
 * Turns a database id into the ref the export uses for that record.
 *
 * A ref is `<prefix>-<n>`, where n counts from 1 within its section in id
 * order. It says nothing the section's own length does not already say, and it
 * stays the same from one export to the next while the records do. It is the
 * same ordering the export writes rows in, so a row's own ref and every
 * reference to it agree.
 *
 * Built per section on first use, one `pluck('id')`: the only large one is the
 * ledger, and a list of integers is small next to the rows themselves.
 */
final class UserDataRefs
{
    /** @var array<string, array<int, string>> */
    private array $maps = [];

    /**
     * @param  array<string, UserDataSection>  $sections
     */
    public function __construct(private readonly array $sections) {}

    public function for(string $section, mixed $id): ?string
    {
        if ($id === null || $id === '' || ! is_numeric($id)) {
            return null;
        }

        return $this->map($section)[(int) $id] ?? null;
    }

    public static function make(string $prefix, int $ordinal): string
    {
        return "{$prefix}-{$ordinal}";
    }

    /**
     * @return array<int, string>
     */
    private function map(string $section): array
    {
        if (! isset($this->maps[$section])) {
            $spec = $this->sections[$section]
                ?? throw new \LogicException("No export section named {$section}.");

            $map = [];
            $ordinal = 0;

            foreach ((clone $spec->query)->reorder()->orderBy('id')->pluck('id') as $id) {
                $map[(int) $id] = self::make($spec->prefix, ++$ordinal);
            }

            $this->maps[$section] = $map;
        }

        return $this->maps[$section];
    }
}
