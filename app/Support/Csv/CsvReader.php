<?php

namespace App\Support\Csv;

/**
 * The domain-agnostic half of CSV import: read a delimited file into headers +
 * rows, and turn a spreadsheet's idea of a number into a float. Lifted out of
 * CsvImportService when the tracking worksheet became the second importer —
 * everything here is about the *file format*, nothing about what the rows mean.
 */
class CsvReader
{
    public const MAX_ROWS = 2000;

    /**
     * @return array{headers: list<string>, rows: list<list<string>>}
     */
    public static function read(string $path, int $maxRows = self::MAX_ROWS): array
    {
        $handle = fopen($path, 'r');
        if ($handle === false) {
            return ['headers' => [], 'rows' => []];
        }

        $headers = fgetcsv($handle, null, ',', '"', '');
        if ($headers === false) {
            fclose($handle);

            return ['headers' => [], 'rows' => []];
        }
        // Strip a UTF-8 BOM some banks prepend to the first header
        $headers[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $headers[0]);
        $headers = array_map(fn ($h) => trim((string) $h), $headers);

        $rows = [];
        while (count($rows) < $maxRows && ($row = fgetcsv($handle, null, ',', '"', '')) !== false) {
            if ($row === [null] || implode('', array_map('trim', array_map('strval', $row))) === '') {
                continue;
            }
            $rows[] = array_map(fn ($v) => (string) $v, $row);
        }
        fclose($handle);

        return ['headers' => $headers, 'rows' => $rows];
    }

    /**
     * Defuse CSV/spreadsheet formula injection: a cell that begins with a
     * formula trigger (=, +, -, @, tab, CR) becomes an executable formula if the
     * value is ever opened in Excel/Sheets. Prefix a single quote so the text
     * stays inert. Applied on the way in (bank payees) and on the way out
     * (user-supplied category names), since either side can carry a payload.
     */
    public static function neutralizeFormula(string $value): string
    {
        if ($value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'".$value;
        }

        return $value;
    }

    /**
     * Parentheses mean negative, so does a trailing minus; currency symbols and
     * thousands separators are tolerated. Returns null for anything that isn't
     * recognisably a number — including things it could guess at but shouldn't,
     * which is the point of the two guards below.
     */
    public static function parseNumber(string $value): ?float
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }

        $open = str_starts_with($value, '(');
        $close = str_ends_with($value, ')');

        // An unbalanced paren is a truncated cell, not a positive number. It used
        // to strip to +40.0, silently inverting the sign of the one notation that
        // exists to carry a sign.
        if ($open !== $close) {
            return null;
        }

        // A trailing minus is a common bank/mainframe convention and was an
        // unrecognized null until now.
        $trailingMinus = str_ends_with($value, '-');
        if ($trailingMinus) {
            $value = rtrim(substr($value, 0, -1));
        }

        $negative = $open && $close;

        // Two negative markers on one value is a contradiction, not a double
        // negative to resolve.
        if ($negative && ($trailingMinus || str_starts_with($value, '-'))) {
            return null;
        }

        $value = str_replace(['(', ')', '$', ' '], '', $value);

        // A comma is a thousands separator or it is nothing we are willing to
        // guess at. Stripping every comma turned "1 234,56" into 123456.0 — a
        // silent ~100x corruption in a file the user had no reason to doubt.
        // Refusing it surfaces as the "Not a number" the preview already draws,
        // which the user can act on. Decimal-comma locales are a per-import
        // option rather than something to infer from one cell (see ROADMAP), and
        // the accepted cost is that Indian-style grouping ("12,34,567") now reads
        // as unparseable instead of as a number.
        if (str_contains($value, ',')) {
            if (! preg_match('/^-?\d{1,3}(,\d{3})+(\.\d+)?$/', $value)) {
                return null;
            }
            $value = str_replace(',', '', $value);
        }

        if ($value === '' || ! is_numeric($value)) {
            return null;
        }

        $number = (float) $value;

        return ($negative || $trailingMinus) ? -abs($number) : $number;
    }
}
