<?php

namespace App\Mcp\Figures;

/**
 * A budget report's CSV export, read back as titled sections of rows: how the
 * budget tools hand an assistant a report.
 *
 * **The export is the restatement.** BudgetReportCsvService already turns
 * every report into plain cells from the same service calls, with the same
 * arguments, the report page makes — Money::plain() on every figure, blank for
 * untracked, never a model. Writing a second field list per report for the
 * assistant would be eight more chances to disagree with the file a person
 * downloads from the same page, so the tools read the file instead.
 *
 * The file's shape is a title row, a few label/value rows, then blocks
 * separated by a blank row, each opening with a one-cell heading and then its
 * own column row. A block is read as {heading, rows}; the label/value rows
 * under the title become the first section with no heading.
 *
 * `$drop` names headings to leave out. Category Detail's "Top payees" is the
 * case: a payee is text a stranger wrote into a bank file, and only
 * `find_transactions` may hand one over (docs/mcp-rules.md).
 */
final class ReportSections
{
    /**
     * @param  iterable<list<string>>  $rows
     * @param  list<string>  $drop
     * @return array{title: string, sections: list<array{heading: ?string, rows: list<list<string>>}>}
     */
    public static function from(iterable $rows, array $drop = []): array
    {
        $chunks = [[]];
        foreach ($rows as $row) {
            if ($row === []) {
                $chunks[] = [];

                continue;
            }
            $chunks[array_key_last($chunks)][] = array_map('strval', $row);
        }

        $first = array_shift($chunks);
        $title = $first[0][0] ?? '';
        $sections = [];

        if (count($first) > 1) {
            $sections[] = ['heading' => null, 'rows' => array_slice($first, 1)];
        }

        foreach ($chunks as $chunk) {
            if ($chunk === []) {
                continue;
            }
            $headed = count($chunk) > 1 && count($chunk[0]) === 1;
            $heading = $headed ? $chunk[0][0] : null;

            if ($heading !== null && in_array($heading, $drop, true)) {
                continue;
            }

            $sections[] = ['heading' => $heading, 'rows' => $headed ? array_slice($chunk, 1) : $chunk];
        }

        return ['title' => $title, 'sections' => $sections];
    }
}
