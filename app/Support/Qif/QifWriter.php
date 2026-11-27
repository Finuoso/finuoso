<?php

namespace App\Support\Qif;

use Illuminate\Support\Carbon;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Streams a QIF download — the sibling of App\Support\Csv\CsvWriter, and the
 * app's second export format.
 *
 * QIF is chosen over OFX/QFX because it carries what Finuoso actually holds: a
 * category (including the group, via QIF's own `Group:Name` subcategory syntax),
 * a memo, a cleared flag, native split lines, and transfers as `L[Account]`. A
 * bank-statement OFX has no category field and no split representation, so it
 * would export *less* than the CSV does, and a self-generated QFX is rejected by
 * Quicken without an Intuit-issued FID. See docs/csv-import-rules.md.
 *
 * Two ways this differs from CsvWriter, both deliberate:
 *
 *  - **No BOM.** Excel needs one to read a headerless CSV as UTF-8; a QIF reader
 *    has no such convention and treats the bytes as part of the first record.
 *  - **No escaping, so values are flattened.** QIF is line-oriented and defines
 *    no quoting at all: a newline inside a memo does not produce a wrapped field,
 *    it produces a garbage record. Newlines are replaced with a space on the way
 *    out, which is lossy and is the honest option — the alternative is a file
 *    that fails to parse.
 */
class QifWriter
{
    /**
     * @param  string  $type  the `!Type:` header, from AccountType::qifType()
     * @param  iterable<QifRecord>  $records
     */
    public static function download(string $filename, string $type, iterable $records): StreamedResponse
    {
        return response()->streamDownload(function () use ($type, $records) {
            $handle = fopen('php://output', 'w');

            self::line($handle, '!Type:'.$type);

            foreach ($records as $record) {
                foreach (self::fields($record) as $field) {
                    self::line($handle, $field);
                }
                self::line($handle, '^');
            }

            fclose($handle);
        }, $filename, [
            'Content-Type' => 'application/qif',
        ]);
    }

    /**
     * One record's lines, in the order readers expect them.
     *
     * @return list<string>
     */
    public static function fields(QifRecord $record): array
    {
        $fields = [
            'D'.Carbon::parse($record->date)->format('m/d/Y'),
            'T'.$record->amount,
        ];

        if ($record->payee !== '') {
            $fields[] = 'P'.$record->payee;
        }
        if ($record->memo !== null && $record->memo !== '') {
            $fields[] = 'M'.$record->memo;
        }
        // C* is "cleared"; CX is "reconciled", which the app has no concept of.
        // Pending and Uncleared both write no C line at all, which is how QIF
        // spells an uncleared row — there is no explicit marker for one.
        if ($record->cleared) {
            $fields[] = 'C*';
        }

        // A transfer's peer account, in QIF's square brackets, takes the L line
        // that a category would otherwise hold — they are the same field, and a
        // transfer leg has no category to lose (TransferService nulls the inflow
        // leg's, and the outflow leg's is the one thing a transfer *may* carry).
        if ($record->transfer !== null) {
            $fields[] = 'L['.$record->transfer.']';
        } elseif ($record->category !== null && $record->splits === []) {
            $fields[] = 'L'.$record->category;
        }

        // Split lines carry their own categories, so the L line above is skipped
        // for a split record rather than being given the parent's stale one.
        foreach ($record->splits as $split) {
            $fields[] = 'S'.($split->category ?? '');
            if ($split->memo !== null && $split->memo !== '') {
                $fields[] = 'E'.$split->memo;
            }
            $fields[] = '$'.$split->amount;
        }

        return $fields;
    }

    /**
     * CRLF because QIF predates the convention that either ending will do, and
     * the flattening happens here so no caller can forget it.
     *
     * @param  resource  $handle
     */
    private static function line($handle, string $value): void
    {
        fwrite($handle, self::flatten($value)."\r\n");
    }

    /** Any newline or tab becomes a space; runs collapse. */
    public static function flatten(string $value): string
    {
        return trim(preg_replace('/\s+/u', ' ', $value) ?? $value);
    }
}
