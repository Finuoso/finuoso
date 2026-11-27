<?php

namespace App\Support\Csv;

use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Streams a CSV download. Rows are written as they are produced rather than
 * buffered, so an export stays flat in memory however large the grid gets.
 */
class CsvWriter
{
    /**
     * A grid with one header row over uniform rows — the tracking worksheet.
     *
     * @param  list<string>  $header
     * @param  iterable<list<string|int|float|null>>  $rows
     */
    public static function download(string $filename, array $header, iterable $rows): StreamedResponse
    {
        return self::downloadRows($filename, (function () use ($header, $rows) {
            yield $header;
            yield from $rows;
        })());
    }

    /**
     * The same stream with no header of its own, for a file whose shape is not one
     * grid: the budget report export is several blocks, each with its *own* heading
     * and column row, so a single leading header would have nothing to describe.
     * Both forms share this body, and so share the BOM, the fputcsv arguments and
     * the formula-injection guard — the reason download() delegates rather than
     * keeping a second copy of the loop.
     *
     * @param  iterable<list<string|int|float|null>>  $rows
     */
    public static function downloadRows(string $filename, iterable $rows): StreamedResponse
    {
        return response()->streamDownload(function () use ($rows) {
            $handle = fopen('php://output', 'w');

            // Excel reads a headerless CSV as the system's legacy codepage and
            // mangles non-ASCII category names; a BOM makes it pick UTF-8.
            fwrite($handle, "\xEF\xBB\xBF");

            foreach ($rows as $row) {
                fputcsv($handle, self::sanitize($row), ',', '"', '');
            }

            fclose($handle);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    /**
     * User-supplied text (a category name) must not come back as a live formula
     * when the file is opened in Excel. Numbers are exempt so a negative amount
     * still round-trips as a number rather than as the string "'-40.00".
     *
     * Public because the account-data export writes CSVs into a zip rather than
     * to the response stream — a zip cannot be streamed the way downloadRows()
     * streams — so it needs this guard without the surrounding download. It is
     * the *only* other caller, and the alternative was a second copy of a rule
     * that exists to stop a payee named `=cmd|…` executing on someone's machine.
     *
     * @param  list<string|int|float|null>  $row
     * @return list<string>
     */
    public static function sanitize(array $row): array
    {
        return array_map(function ($value) {
            $value = (string) ($value ?? '');

            return is_numeric($value) ? $value : CsvReader::neutralizeFormula($value);
        }, $row);
    }
}
