<?php

namespace App\Services;

use App\BankSync\OpeningBalance;
use App\Enums\TransactionSource;
use App\Enums\TransactionStatus;
use App\Import\DuplicateDetector;
use App\Import\ImportCategoryResolver;
use App\Import\LedgerWriter;
use App\Models\Account;
use App\Models\CategoryAlias;
use App\Models\Transaction;
use App\Support\CategoryMatcher;
use App\Support\Csv\CsvReader;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;

/**
 * CSV import for a ledger account: parse an uploaded bank export, map its
 * columns onto transaction fields, flag likely duplicates by fingerprint
 * (against both the account's existing rows and earlier rows in the same
 * file), and commit the rows the user approved. Rows import as Cleared —
 * a bank export only contains settled activity.
 */
class CsvImportService
{
    public const MAX_ROWS = CsvReader::MAX_ROWS;

    private const DATE_FORMATS = ['Y-m-d', 'm/d/Y', 'm/d/y', 'n/j/Y', 'n/j/y'];

    public function __construct(private readonly LedgerWriter $writer = new LedgerWriter) {}

    /**
     * @return array{headers: list<string>, rows: list<list<string>>}
     */
    public function parse(string $path): array
    {
        return CsvReader::read($path);
    }

    /**
     * The header row alone, for a caller that wants to identify the file's
     * shape rather than read it — a `maxRows` of 0 stops the walk before the
     * first data row, so remembering a layout on commit costs a header read
     * rather than a second pass over two thousand rows.
     *
     * @return list<string>
     */
    public function headersOf(string $path): array
    {
        return CsvReader::read($path, 0)['headers'];
    }

    /**
     * Best-effort column guesses from header names; the user can correct
     * every guess on the preview screen.
     *
     * @param  list<string>  $headers
     * @return array<string, int>
     */
    public function guessMapping(array $headers): array
    {
        $patterns = [
            'date' => ['date', 'posted'],
            'payee' => ['payee', 'description', 'merchant', 'name'],
            'memo' => ['memo', 'note'],
            'category' => ['category'],
            'amount' => ['amount'],
            // Outflow / Inflow are YNAB's register export's names for the pair.
            'debit' => ['debit', 'withdrawal', 'outflow'],
            'credit' => ['credit', 'deposit', 'inflow'],
        ];

        $mapping = [];
        foreach ($headers as $index => $header) {
            $header = mb_strtolower($header);

            // A "Debit/Credit Indicator" column names both sides and holds
            // neither amount: its DR/CR values parse to null, so guessing it
            // errors *every* row as "Unrecognized amount" — a whole file that
            // reads as "this app cannot open my export". A wrong guess is
            // normally correctable on the preview; this is the one that leaves
            // no correct row to correct it from.
            if (str_contains($header, 'debit') && str_contains($header, 'credit')) {
                continue;
            }

            foreach ($patterns as $field => $needles) {
                if (isset($mapping[$field])) {
                    continue;
                }
                foreach ($needles as $needle) {
                    if (str_contains($header, $needle)) {
                        $mapping[$field] = $index;

                        continue 3;
                    }
                }
            }
        }

        // A column named exactly "Category" beats one that merely contains the
        // word. YNAB's register export carries "Category Group/Category" before
        // its bare "Category", and the combined one ("Bills: Rent") never
        // matches a name the user actually has, so the first-containing guess
        // was the wrong column on every row. Scoped to this field: elsewhere
        // the needles' order is the preference and an exact match is not.
        foreach ($headers as $index => $header) {
            if (mb_strtolower(trim($header)) === 'category') {
                $mapping['category'] = $index;
                break;
            }
        }

        // A lone "amount" column wins over debit/credit guesses hitting the same column
        if (isset($mapping['amount'])) {
            foreach (['debit', 'credit'] as $field) {
                if (($mapping[$field] ?? null) === $mapping['amount']) {
                    unset($mapping[$field]);
                }
            }
        }

        return $mapping;
    }

    /**
     * @param  array{date?: int, payee?: int, memo?: int, category?: int, amount?: int, debit?: int, credit?: int, flip?: bool}  $mapping
     * @return list<array{row: int, date: ?string, payee: string, memo: ?string, amount: ?float, category_name: ?string, category_id: ?int, resolved_via: ?string, resolved_rule_id: ?int, suggested_id: ?int, suggested_via: ?string, suggested_label: ?string, fingerprint: ?string, duplicate: bool, possible_duplicate: bool, duplicate_of: ?array{date: string, payee: string}, error: ?string}>
     */
    public function preview(Account $account, string $path, array $mapping): array
    {
        ['rows' => $rows] = $this->parse($path);

        $categories = ImportCategoryResolver::forUser($account->user_id, isset($mapping['category']));
        $duplicates = new DuplicateDetector($account);
        $preview = [];

        foreach ($rows as $index => $row) {
            $date = $this->parseDate($row[$mapping['date'] ?? -1] ?? '');
            // Guarded *before* the cut: the formula guard prepends a character,
            // so cutting first handed a full-length value back one character
            // over its column — which MySQL's strict mode refuses.
            $payee = mb_substr($this->neutralizeFormula(trim($row[$mapping['payee'] ?? -1] ?? '')), 0, 120);
            $memo = isset($mapping['memo']) ? mb_substr($this->neutralizeFormula(trim($row[$mapping['memo']] ?? '')), 0, 255) : null;
            $categoryName = isset($mapping['category']) ? mb_substr($this->neutralizeFormula(trim($row[$mapping['category']] ?? '')), 0, 100) : '';
            $amount = $this->parseAmount($row, $mapping);

            $error = match (true) {
                $date === null => 'Unrecognized date',
                $payee === '' => 'Missing payee',
                $amount === null => 'Unrecognized amount',
                default => null,
            };

            $fingerprint = $error === null ? Transaction::fingerprintFor($date, $amount, $payee) : null;

            $preview[] = [
                'row' => $index,
                'date' => $date,
                'payee' => $payee,
                'memo' => $memo === '' ? null : $memo,
                'amount' => $amount,
                'category_name' => $categoryName === '' ? null : $categoryName,
                ...$categories->resolve($payee, $memo, $categoryName, $amount),
                'fingerprint' => $fingerprint,
                'duplicate' => $duplicates->isExactDuplicate($fingerprint),
                'possible_duplicate' => false,
                'duplicate_of' => null,
                'error' => $error,
            ];
        }

        return $duplicates->flagNearMatches($preview);
    }

    /**
     * @param  array<int|string, array{import?: mixed, category_id?: mixed}>  $decisions  keyed by preview row index
     * @param  array<string, mixed>  $once  normalized names the user asked not to remember
     */
    public function commit(Account $account, string $path, array $mapping, array $decisions, array $once = []): int
    {
        $preview = $this->preview($account, $path, $mapping);

        $chosen = [];
        $byRow = [];
        foreach ($preview as $row) {
            $decision = $decisions[$row['row']] ?? null;
            if ($row['error'] !== null || empty($decision['import'])) {
                continue;
            }

            $byRow[$row['row']] = $row;
            $chosen[$row['row']] = [
                'date' => $row['date'],
                'payee' => $row['payee'],
                'memo' => $row['memo'],
                'amount' => $row['amount'],
                'category_id' => $decision['category_id'] ?? null,
            ];
        }

        // The opening-balance rule, in the same transaction as the write: rows
        // dated inside the ledger's starting balance lower it rather than
        // moving today's balance (docs/bank-sync-rules.md).
        return DB::transaction(function () use ($account, $chosen, $byRow, $decisions, $once) {
            $written = $this->writer->write(
                $account,
                $chosen,
                TransactionSource::Import,
                TransactionStatus::Cleared,
                fn (Transaction $written, int $row) => $this->rememberChoice(
                    $byRow[$row], $decisions[$row]['category_id'] ?? null, $account->user_id, $once,
                ),
            );
            OpeningBalance::absorb($account, $written);

            return count($written);
        });
    }

    /**
     * Remember "this bank's category name means that category of mine", so the
     * next statement resolves it without asking.
     *
     * Only for names the matcher could not already place: a name that matched a
     * category outright needs no alias, and recording one would just be noise
     * that later masks a rename.
     *
     * @param  array{category_name: ?string, category_id: ?int}  $row
     * @param  array<string, mixed>  $once
     */
    private function rememberChoice(array $row, mixed $chosenId, int $userId, array $once): void
    {
        $name = $row['category_name'];

        if ($name === null || $row['category_id'] !== null || empty($chosenId)) {
            return;
        }

        if (! empty($once[CategoryMatcher::normalize($name)])) {
            return;
        }

        CategoryAlias::remember($name, (int) $chosenId, $userId);
    }

    private function neutralizeFormula(string $value): string
    {
        return CsvReader::neutralizeFormula($value);
    }

    private function parseDate(string $value): ?string
    {
        $value = trim($value);
        if ($value === '') {
            return null;
        }

        foreach (self::DATE_FORMATS as $format) {
            $date = DateTimeImmutable::createFromFormat('!'.$format, $value);
            if ($date !== false && $date->format($format) === $value) {
                return $date->format('Y-m-d');
            }
        }

        return null;
    }

    /**
     * Single amount column (optionally flipped for banks that report money
     * out as positive) or separate debit/credit columns, where a debit is
     * money out. Parentheses mean negative; currency symbols and thousands
     * separators are tolerated.
     *
     * A column decides the *default* direction; a sign written in the cell
     * overrides it. That is what makes a refund survive: banks routinely report
     * one as a negative in the Debit/Withdrawal column, and forcing the column's
     * direction onto it (the old -abs()/abs()) imported it as a second charge,
     * leaving the month wrong by twice the refund. -$debit and +$credit carry
     * both cases with no special-casing.
     */
    private function parseAmount(array $row, array $mapping): ?float
    {
        if (isset($mapping['amount'])) {
            $amount = $this->parseNumber($row[$mapping['amount']] ?? '');
            if ($amount === null) {
                return null;
            }

            return empty($mapping['flip']) ? $amount : -$amount;
        }

        $debit = isset($mapping['debit']) ? $this->parseNumber($row[$mapping['debit']] ?? '') : null;
        $credit = isset($mapping['credit']) ? $this->parseNumber($row[$mapping['credit']] ?? '') : null;

        if ($debit === null && $credit === null) {
            return null;
        }

        // Summed rather than branched on which column is filled, which carries
        // all three real shapes at once: one column filled and the other blank,
        // one filled and the other an explicit 0.00 (plenty of banks write that
        // rather than leaving it empty), and both filled on a net-settlement
        // line. It also makes a genuine 0.00 debit beside a blank credit a real
        // $0 row — it used to fall through to "Unrecognized amount".
        //
        // No `flip` here, deliberately: in a debit/credit pair the direction is
        // what the *columns* are for, so a flip has nothing left to mean. A file
        // whose columns are labeled from the bank's side is remapped by swapping
        // the two selects, which the mapping form already allows.
        return round(-($debit ?? 0.0) + ($credit ?? 0.0), 2);
    }

    private function parseNumber(string $value): ?float
    {
        return CsvReader::parseNumber($value);
    }
}
