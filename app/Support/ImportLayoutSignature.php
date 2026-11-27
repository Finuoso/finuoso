<?php

namespace App\Support;

/**
 * Identifies a CSV *shape* by its header row, so a remembered column layout can
 * be looked up for the next file from the same source.
 *
 * Deliberately strict about what counts as the same file. Case and stray
 * whitespace fold, because those are how the same export renders differently
 * between a bank's own download and a round trip through a spreadsheet. Column
 * **order** and column **count** do not fold: a stored layout is column
 * indices, so a reordered or inserted column makes every one of those indices
 * point somewhere else. That is the whole reason this class exists — a miss
 * here sends the user back to the mapping step, where a looser signature would
 * silently import a column of nulls.
 *
 * The UTF-8 BOM some banks prepend is already stripped by CsvReader::read(),
 * which also trims each cell, so nothing here has to repeat that.
 */
final class ImportLayoutSignature
{
    /**
     * @param  list<string>  $headers
     */
    public static function of(array $headers): string
    {
        $normalized = array_map(
            // \s+ over a trimmed cell collapses runs of interior whitespace,
            // including the non-breaking spaces an export from a spreadsheet
            // can carry where the bank's own file has an ordinary one.
            fn ($header) => preg_replace('/\s+/u', ' ', trim(mb_strtolower((string) $header))),
            $headers,
        );

        // \x1f (unit separator) rather than a printable delimiter: a header cell
        // containing the joiner would otherwise let two different header rows
        // hash the same, and no CSV export writes a control character into one.
        return hash('sha256', implode("\x1f", $normalized));
    }
}
