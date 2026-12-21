<?php

namespace App\Support;

/**
 * The other half of `UserDataRefs`: turns a ref from an export back into the
 * id of the record a restore just wrote for it.
 *
 * A ref the file does not resolve refuses the restore rather than becoming
 * null. A missing join is not a gap a reader can see, it is a different
 * account: a transaction quietly uncategorized, a widget pinned to nothing.
 * Null in the file is still null, because the export writes null for a
 * pointer that was already empty or dangling.
 */
final class UserDataRestoreRefs
{
    /** @var array<string, array<string, int>> section => ref => id */
    private array $ids = [];

    /**
     * A resolver that answers for every ref the file holds, with a stand-in
     * id. The preview uses it to walk every row through the same code a
     * restore does, so a broken join or a bad value is found before anything
     * is written, not halfway through.
     *
     * @param  array<string, list<array<string, mixed>>>  $data
     */
    public static function checking(array $data): self
    {
        $refs = new self;

        foreach ($data as $section => $rows) {
            foreach ($rows as $n => $row) {
                $refs->register($section, $row['ref'], $n + 1);
            }
        }

        return $refs;
    }

    public function register(string $section, string $ref, int $id): void
    {
        $this->ids[$section][$ref] = $id;
    }

    public function id(string $section, mixed $ref): ?int
    {
        if ($ref === null) {
            return null;
        }

        if (! is_string($ref)) {
            throw new UserDataRestoreRefused("A record points into {$section} with something that is not a ref.");
        }

        return $this->ids[$section][$ref]
            ?? throw new UserDataRestoreRefused("A record points at {$ref}, which is not in this file's {$section}.");
    }
}
