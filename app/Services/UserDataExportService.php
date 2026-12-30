<?php

namespace App\Services;

use App\Models\User;
use App\Support\Csv\CsvWriter;
use App\Support\UserClock;
use App\Support\UserDataManifest;
use App\Support\UserDataRefs;
use App\Support\UserDataSection;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\StreamedResponse;
use ZipArchive;

/**
 * "Give me everything you hold about me", in the two shapes people actually want
 * it in: a folder of spreadsheets to read, and one document that is complete.
 *
 * Both are driven entirely by `UserDataManifest`, so neither can be more or less
 * complete than the other — see that class for why records point at each other
 * by ref rather than by database id.
 *
 * Both run **synchronously**, and that is a decision rather than an oversight: a
 * household's whole financial history is a few megabytes, and a queued export
 * would need somewhere to park the file, a signed link to fetch it by, an
 * expiry, and a cleanup job — machinery whose failure modes are worse than the
 * request being slow. Revisit it if a real account ever makes this uncomfortable.
 */
class UserDataExportService
{
    /**
     * Chunked rather than `get()`: a long-running ledger is the one table here
     * that can be large, and the whole point of streaming is not to hold it.
     */
    private const CHUNK = 500;

    /**
     * Bumped when the shape changes in a way a reader of an older file would
     * misread — what an importer checks before it trusts anything else here.
     * Adding a section or a field does not bump it. A rename, a removal, a
     * changed enum value or a migration that rewrites existing rows does, with
     * a shim in `UserDataRestorer::upgrade()` (the restore rule in
     * docs/user-accounts.md).
     *
     * 2 (0.6.0): a giving plan's budget line moved to `giving-plan-lines`, and
     * the `worship` kind of cause became `charity`.
     */
    public const FORMAT_VERSION = 2;

    public function json(User $user): StreamedResponse
    {
        $sections = UserDataManifest::sections($user);
        $refs = new UserDataRefs($sections);

        return response()->streamDownload(function () use ($sections, $refs) {
            // Hand-assembled rather than json_encode()'d in one go, so the whole
            // archive is never resident at once. The shape is still ordinary
            // JSON: an object of arrays of row objects.
            echo '{'.PHP_EOL;
            echo '  "format": "finuoso-export",'.PHP_EOL;
            echo '  "format_version": '.self::FORMAT_VERSION.','.PHP_EOL;
            echo '  "exported_at": '.json_encode(now()->toIso8601String()).','.PHP_EOL;
            echo '  "application": '.json_encode(config('app.name')).','.PHP_EOL;
            echo '  "version": '.json_encode(config('finuoso.about.version')).','.PHP_EOL;
            echo '  "data": {'.PHP_EOL;

            $first = true;

            foreach ($sections as $name => $section) {
                echo $first ? '' : ','.PHP_EOL;
                $first = false;
                echo '    '.json_encode($name).': [';

                $firstRow = true;

                foreach ($this->rows($section, $refs) as $row) {
                    echo $firstRow ? '' : ',';
                    $firstRow = false;
                    echo PHP_EOL.'      '.json_encode($row, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
                }

                echo $firstRow ? ']' : PHP_EOL.'    ]';
            }

            echo PHP_EOL.'  }'.PHP_EOL.'}'.PHP_EOL;
        }, $this->filename($user, 'json'), [
            'Content-Type' => 'application/json; charset=UTF-8',
        ]);
    }

    /**
     * One CSV per section, in a zip.
     *
     * A zip has a central directory at its *end* listing every entry's size and
     * offset, so unlike a CSV it cannot be produced as a stream — it is built to
     * a temporary file and sent with `deleteFileAfterSend`.
     */
    public function csvArchive(User $user): BinaryFileResponse
    {
        $path = tempnam(sys_get_temp_dir(), 'finuoso-export-');
        $zip = new ZipArchive;

        if ($zip->open($path, ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException('Could not open a temporary archive to write the export into.');
        }

        $sections = UserDataManifest::sections($user);
        $refs = new UserDataRefs($sections);

        foreach ($sections as $name => $section) {
            $zip->addFromString("{$name}.csv", $this->csv($section, $refs));
        }

        $zip->addFromString('README.txt', $this->readme($user));
        $zip->close();

        return response()->download($path, $this->filename($user, 'zip'), [
            'Content-Type' => 'application/zip',
        ])->deleteFileAfterSend();
    }

    /**
     * A section as one CSV string. Held in memory rather than streamed because a
     * zip entry is written whole anyway, so streaming would buy nothing.
     */
    private function csv(UserDataSection $section, UserDataRefs $refs): string
    {
        $columns = $section->fields();
        $handle = fopen('php://temp', 'r+');

        // The same BOM CsvWriter writes, for the same reason: without it Excel
        // reads the file as the system's legacy codepage and mangles any
        // non-ASCII category name.
        fwrite($handle, "\xEF\xBB\xBF");
        fputcsv($handle, $columns, ',', '"', '');

        foreach ($this->rows($section, $refs) as $row) {
            fputcsv($handle, CsvWriter::sanitize(array_map(
                fn ($column) => $this->scalar($row[$column] ?? null),
                $columns
            )), ',', '"', '');
        }

        rewind($handle);
        $contents = stream_get_contents($handle);
        fclose($handle);

        return $contents;
    }

    /**
     * Rows in id order, which is the order refs are numbered in, so a row's own
     * ref and every reference to it agree. What each column becomes is the
     * section's business; see `UserDataSection::row()`.
     *
     * @return \Generator<array<string, mixed>>
     */
    private function rows(UserDataSection $section, UserDataRefs $refs): \Generator
    {
        $ordinal = 0;

        foreach ((clone $section->query)->orderBy('id')->lazy(self::CHUNK) as $model) {
            yield $section->row($model, UserDataRefs::make($section->prefix, ++$ordinal), $refs);
        }
    }

    /**
     * A field may be an array — `view_preferences`, a milestone's params, an
     * allocation split, a line item's link. JSON keeps it as it is; a CSV cell
     * cannot, so it gets the JSON text rather than the word "Array".
     */
    private function scalar(mixed $value): mixed
    {
        return is_array($value) ? json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : $value;
    }

    private function readme(User $user): string
    {
        $sections = array_keys(UserDataManifest::sections($user));

        return implode(PHP_EOL, [
            config('app.name').' — your data',
            '',
            'Exported '.now()->toDayDateTimeString().' for '.$user->email.'.',
            '',
            'One CSV per kind of record, '.count($sections).' in all. Every file is UTF-8 with a',
            'byte-order mark, so opening one in Excel or Numbers should need no import step.',
            '',
            'A few columns hold JSON rather than a plain value — a saved view preference, a',
            'retirement milestone\'s settings, an investment split. Those are written as JSON',
            'text inside the cell, because a spreadsheet has nowhere else to put them.',
            '',
            'Every row has a ref, and files point at each other by it: a row in transactions.csv',
            'names its account as account-2, which is the ref of a row in accounts.csv. Refs are',
            'numbered within this export; they are not the ids Finuoso stores, and they stay the',
            'same from one export to the next while the records do.',
            '',
            'What is deliberately not here: your password, your two-factor secret and your',
            'recovery codes. Those are credentials rather than records about you, and this is',
            'a file that leaves the building.',
            '',
            ...array_map(fn ($s) => "  {$s}.csv", $sections),
            '',
        ]);
    }

    private function filename(User $user, string $extension): string
    {
        return 'finuoso-data-'.UserClock::today()->format('Y-m-d').'.'.$extension;
    }
}
