<?php

namespace App\Services;

use App\Enums\CashFlow;
use App\Enums\TrackingSource;
use App\Models\Category;
use App\Models\CategoryAlias;
use App\Models\TrackingEntry;
use App\Support\CategoryMatcher;
use App\Support\Csv\CsvReader;
use App\Support\CurrentUser;
use App\Support\Money;
use App\Support\TrackingSignCensus;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * CSV round-trip for the tracking worksheet, in exactly the layout the page
 * shows: a category column plus Jan..Dec, with the cash-flow section headings
 * written as label-only rows for readability.
 *
 * Import is a *merge*: a blank cell means "no value supplied", so a partial
 * file can never wipe a year. Clearing an amount stays a deliberate act on the
 * worksheet itself (see the tracking rule in docs/tracking-worksheet-rules.md) — but an explicit 0 in
 * the file is a real 0, same as typing it into a cell.
 *
 * The one blank that can write is the one the user *asks* to: a vacated cell
 * (see resolveStates()) can be zeroed from the preview, which writes a real 0
 * rather than deleting the row. See the vacated-cell rule in
 * docs/csv-import-rules.md — the file still never decides this on its own.
 *
 * Several rows may land on one category, and their amounts are *added
 * together*. That is what lets a user whose other tool tracks finer categories
 * than this app does — Groceries, Restaurants and Coffee against one Food —
 * bring a year in at all. It used to be an error, which left them no route.
 */
class TrackingCsvService
{
    public const MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];

    private const MAX_AMOUNT = 999999999;

    /**
     * @return array{header: list<string>, rows: list<list<string>>}
     */
    public function export(int $year): array
    {
        $categories = Category::forUser()->ordered()->get()->groupBy(fn (Category $c) => $c->cash_flow->value);
        $entries = $this->entriesFor($year);

        $rows = [];
        foreach ([CashFlow::Income, CashFlow::Expense, CashFlow::Transfer] as $flow) {
            if (! isset($categories[$flow->value])) {
                continue;
            }

            $rows[] = array_merge([$flow->sectionHeading()], array_fill(0, 12, ''));

            foreach ($categories[$flow->value] as $category) {
                $row = [$category->name];
                for ($month = 1; $month <= 12; $month++) {
                    $entry = $entries[$category->id.'_'.$month] ?? null;
                    // A blank stays blank rather than becoming 0.00 — that is
                    // what makes a re-import leave untracked months alone.
                    $row[] = $entry ? $this->money($entry->amount) : '';
                }
                $rows[] = $row;
            }
        }

        return ['header' => array_merge(['Category'], self::MONTHS), 'rows' => $rows];
    }

    /**
     * @param  array<string, array{category_id:int, remember:bool}>  $mappings  keyed by CategoryMatcher::normalize()
     * @param  ?bool  $flipSigns  true/false to say so outright for Cash Out/Transfer;
     *                            **null to let that section's own sign convention
     *                            decide**, which is what the first preview after an
     *                            upload asks for. The answer comes back as
     *                            `flipSigns` in the payload, and commit() only ever
     *                            takes a concrete bool — the figures written must be
     *                            the figures the preview drew, never a decision
     *                            re-made over a file the user has already been shown.
     * @param  ?bool  $flipIncome  the same, independently, for Cash In — a file can
     *                             have one section inverted and not the other.
     * @return array{
     *     rows: list<array{row:int, category_name:string, match_key:string, category_id:?int, suggested_id:?int, resolved_by:?string, error:?string, duplicate_names:bool, sources:list<array{row:int, name:string, match_key:string, resolved_by:?string, months:array<int, array{value:?float, current:?string, state:string, error:?string, notable:bool}>}>, months:array<int, array{value:?float, current:?string, state:string, error:?string, notable:bool}>}>,
     *     headerError: ?string,
     *     totals: array{new:int, changed:int, unchanged:int, errors:int, summed:int, kept:int},
     *     signCensus: TrackingSignCensus,
     *     flipSigns: bool,
     *     flipIncome: bool
     * }
     */
    public function preview(int $year, string $path, ?bool $flipSigns = false, ?bool $flipIncome = false, array $mappings = []): array
    {
        ['headers' => $headers, 'rows' => $rawRows] = CsvReader::read($path);

        // ->ordered() because the same collection feeds <x-category-options>,
        // which relies on collection order for its section/group headings.
        $categories = Category::forUser()->ordered()->get()->keyBy('id');
        $matcher = new CategoryMatcher($categories, CategoryAlias::lookupForUser());
        $entries = $this->entriesFor($year);

        [$parsed, $covered] = $this->parseRows($rawRows, $categories, $matcher, $mappings);

        // Taken from pass one, whose months are still the file's own figures and
        // whose categories are already resolved — the only point that has both.
        // Reading it here also means deciding the flip costs no second parse.
        $census = $this->censusOf($parsed);
        $flipSigns ??= $census->readsAsMoneyOutNegative();
        $flipIncome ??= $census->readsAsIncomeNegative();

        $rows = [];
        $totals = ['new' => 0, 'changed' => 0, 'unchanged' => 0, 'errors' => 0, 'summed' => 0, 'kept' => 0];

        foreach ($this->bucketByDestination($parsed) as $bucket) {
            $first = $bucket[0];
            $category = $first['category'];
            $sources = [];

            foreach ($bucket as $record) {
                // Flip per source rather than once on the total. The two are
                // arithmetically identical — a flip is linear, and every source
                // in a bucket shares the destination's cash flow — but doing it
                // here is what makes the parts the preview prints add up to the
                // total it prints beneath them.
                $sources[] = [
                    'row' => $record['row'],
                    'name' => $record['name'],
                    'match_key' => $record['match_key'],
                    'resolved_by' => $record['error'] === null ? $record['resolved_by'] : null,
                    'months' => $category !== null
                        ? $this->applyFlip($record['months'], $category->cash_flow, $flipSigns, $flipIncome)
                        : $record['months'],
                ];
            }

            $months = count($sources) === 1
                ? $sources[0]['months']
                : $this->sumMonths(array_column($sources, 'months'));

            if ($first['error'] === null) {
                // After the flip, which has to have happened by now or an
                // already-correct file would read as a page of changes.
                $months = $this->resolveStates($months, $category, $entries, $covered);
                foreach ($months as $cell) {
                    match (true) {
                        $cell['state'] === 'error' => $totals['errors']++,
                        // Only the notable ones: see resolveStates().
                        $cell['state'] === 'kept' => $cell['notable'] ? $totals['kept']++ : null,
                        $cell['state'] === 'skip' => null,
                        default => $totals[$cell['state']]++,
                    };
                }
            } else {
                $totals['errors']++;
            }

            if (count($sources) > 1) {
                $totals['summed']++;
            }

            $keys = array_column($sources, 'match_key');

            $rows[] = [
                // The first contributing row, which is both where the group is
                // drawn and the key the commit form's checkbox carries. Stable
                // because commit() re-derives from the same file and mappings.
                'row' => $first['row'],
                'category_name' => $first['name'],
                'match_key' => $first['match_key'],
                'category_id' => $first['error'] === null ? $category->id : null,
                // Only offered when nothing resolved — a suggestion is a question,
                // and it must never be mistaken for a match.
                'suggested_id' => $category === null ? $matcher->suggest($first['name'])?->id : null,
                'resolved_by' => $first['error'] === null ? $first['resolved_by'] : null,
                'error' => $first['error'],
                // Merging names the user mapped themselves is the feature; the
                // same name arriving twice is not something they asked for — a
                // repeated line, or an export writing a subtotal above its own
                // detail rows, which double-counts. Worth saying louder.
                'duplicate_names' => count(array_unique($keys)) < count($keys),
                'sources' => $sources,
                'months' => $months,
            ];
        }

        return [
            'rows' => $rows,
            'headerError' => $this->headerError($headers),
            'totals' => $totals,
            'signCensus' => $census,
            'flipSigns' => $flipSigns,
            'flipIncome' => $flipIncome,
        ];
    }

    /**
     * How the file signs its money, counted before anything is flipped.
     *
     * Cash Out/Transfer and Cash In are tallied independently, because each
     * drives its own, independent flip decision in applyFlip() — a file can
     * have one section inverted and not the other.
     *
     * @param  list<array{months:array<int, array{value:?float, state:string}>, category:?Category}>  $parsed
     */
    private function censusOf(array $parsed): TrackingSignCensus
    {
        $outflowSigned = $outflowNegative = $incomeSigned = $incomeNegative = 0;

        foreach ($parsed as $record) {
            $category = $record['category'];
            if ($category === null) {
                continue;
            }

            $isIncome = $category->cash_flow === CashFlow::Income;

            foreach ($record['months'] as $cell) {
                // A zero carries no sign, and an unparseable cell carries no
                // figure. Neither says anything about the convention.
                if ($cell['state'] !== 'new' || $cell['value'] === null || $cell['value'] == 0.0) {
                    continue;
                }

                if ($isIncome) {
                    $incomeSigned++;
                    $incomeNegative += $cell['value'] < 0 ? 1 : 0;
                } else {
                    $outflowSigned++;
                    $outflowNegative += $cell['value'] < 0 ? 1 : 0;
                }
            }
        }

        return new TrackingSignCensus($outflowSigned, $outflowNegative, $incomeSigned, $incomeNegative);
    }

    /**
     * Pass one: parse and resolve every data row, independently of every other.
     *
     * Also reports which months the file covers *anywhere* — the second return
     * value, a set keyed by month. resolveStates() needs it to tell a blank
     * that is merely outside the file's range from one the file skipped while
     * filling that month in on other rows.
     *
     * @param  list<list<string>>  $rawRows
     * @param  Collection<int, Category>  $categories
     * @param  array<string, array{category_id:int, remember:bool}>  $mappings
     * @return array{0: list<array{row:int, name:string, match_key:string, resolved_by:?string, months:array<int, mixed>, category:?Category, error:?string}>, 1: array<int, true>}
     */
    private function parseRows(array $rawRows, $categories, CategoryMatcher $matcher, array $mappings): array
    {
        $parsed = [];
        $covered = [];

        foreach ($rawRows as $index => $raw) {
            $months = $this->parseMonths($raw);

            // Every month blank means the row asks for nothing. That is true of
            // the section-heading rows the export writes, of spacer rows, and of
            // a category the user simply left alone — none need special-casing.
            if (! $this->hasValues($months)) {
                continue;
            }

            foreach ($months as $month => $cell) {
                if ($cell['state'] !== 'skip') {
                    $covered[$month] = true;
                }
            }

            // Guarded before the cut, as in CsvImportService: the guard adds a character.
            $name = mb_substr(CsvReader::neutralizeFormula(trim($raw[0] ?? '')), 0, 100);
            $key = CategoryMatcher::normalize($name);

            // A mapping the user just made outranks anything we can infer,
            // including an alias they set on some earlier import.
            $mapped = isset($mappings[$key]) ? ($categories[$mappings[$key]['category_id']] ?? null) : null;
            $category = $mapped ?? $matcher->resolve($name);

            $parsed[] = [
                'row' => $index,
                'name' => $name,
                'match_key' => $key,
                'resolved_by' => $mapped !== null ? 'mapping' : $matcher->tierFor($name),
                'months' => $months,
                'category' => $category,
                'error' => match (true) {
                    $name === '' => 'Missing category name',
                    $category === null => 'No category named this',
                    default => null,
                },
            ];
        }

        return [$parsed, $covered];
    }

    /**
     * Pass two: gather rows by the category they will be written to, in order
     * of first appearance so the preview still reads like the file.
     *
     * An errored row gets a bucket to itself — it has no destination to merge
     * into, and two rows failing the same way are two problems to fix.
     *
     * @param  list<array{row:int, category:?Category, error:?string}>  $parsed
     * @return list<list<array{row:int, category:?Category, error:?string}>>
     */
    private function bucketByDestination(array $parsed): array
    {
        $buckets = [];

        foreach ($parsed as $record) {
            $key = $record['error'] === null
                ? 'cat:'.$record['category']->id
                : 'err:'.$record['row'];

            $buckets[$key][] = $record;
        }

        return array_values($buckets);
    }

    /**
     * Pass three: add several rows' months together, cell by cell.
     *
     * @param  list<array<int, array{value:?float, current:?string, state:string, error:?string, notable:bool}>>  $sets
     * @return array<int, array{value:?float, current:?string, state:string, error:?string, notable:bool}>
     */
    private function sumMonths(array $sets): array
    {
        $months = [];

        for ($month = 1; $month <= 12; $month++) {
            $sum = null;
            $error = null;

            foreach ($sets as $set) {
                $cell = $set[$month];

                if ($cell['state'] === 'error') {
                    // Never sum a partial. One unreadable figure makes the whole
                    // total unknowable, and a plausible wrong number is worse
                    // than a cell the user is sent to go and look at.
                    $error = $cell['error'];
                    break;
                }

                if ($cell['state'] === 'skip') {
                    continue;
                }

                $sum = ($sum ?? 0.0) + $cell['value'];
            }

            if ($error === null && $sum !== null) {
                $sum = round($sum, 2);
                // Every part can sit inside the bound while the total does not.
                $error = abs($sum) > self::MAX_AMOUNT ? 'Too large' : null;
            }

            $months[$month] = match (true) {
                $error !== null => ['value' => null, 'current' => null, 'state' => 'error', 'error' => $error, 'notable' => false],
                // Blank in every contributing row is still blank, which is what
                // keeps a merge from writing anything the file did not supply.
                $sum === null => ['value' => null, 'current' => null, 'state' => 'skip', 'error' => null, 'notable' => false],
                default => ['value' => $sum, 'current' => null, 'state' => 'new', 'error' => null, 'notable' => false],
            };
        }

        return $months;
    }

    /**
     * @param  array<int|string, array{import?: mixed, zero?: list<int|string>}>  $decisions
     *                                                                                        keyed by preview row index. `zero` is the months the user
     *                                                                                        asked to vacate — an *approval*, not an amount, which is
     *                                                                                        what keeps the re-derivation below the only source of
     *                                                                                        figures.
     * @param  bool  $flipSigns  concrete on purpose, never nullable, for Cash Out/Transfer:
     *                           the form carries the flip the preview actually rendered
     *                           with, so the amounts written are the amounts the user was
     *                           shown. Letting the census answer again here would let a
     *                           mapping applied on the preview quietly move the verdict
     *                           between the last look and the write.
     * @param  bool  $flipIncome  the same, independently, for Cash In.
     * @param  array<string, array{category_id:int, remember:bool}>  $mappings  keyed by CategoryMatcher::normalize()
     * @return array{written:int, zeroed:int} cells written, and how many of them were
     *                                        vacated cells rather than file figures
     */
    public function commit(int $year, string $path, bool $flipSigns, bool $flipIncome, array $decisions, array $mappings = []): array
    {
        // Re-derive from the file rather than trusting posted amounts: the CSV
        // is the source of truth, the form carries only per-row approvals and
        // the name→category decisions preview() could not make on its own.
        $preview = $this->preview($year, $path, $flipSigns, $flipIncome, $mappings);

        return DB::transaction(function () use ($year, $preview, $decisions, $mappings) {
            $written = 0;
            $zeroed = 0;

            foreach ($preview['rows'] as $row) {
                if ($row['error'] !== null || empty($decisions[$row['row']]['import'])) {
                    continue;
                }

                // Only remember a mapping that was actually used. A mapping for a
                // row the user then declined to import is not a decision worth
                // carrying into every future import.
                //
                // Every source, not just the first: three names summed into one
                // category is three mappings the user made, and remembering only
                // one of them would leave the other two to be re-answered on the
                // next import of the same file.
                foreach ($row['sources'] as $source) {
                    $mapping = $mappings[$source['match_key']] ?? null;
                    if ($mapping !== null && $mapping['remember']) {
                        CategoryAlias::remember($source['name'], $mapping['category_id'], CurrentUser::id());
                    }
                }

                // The months this row asked to vacate, as a set. Posted as a list
                // of month numbers, so it is normalized here rather than trusted:
                // whether a month may be zeroed is decided against the freshly
                // derived cell below, never against what was posted.
                $asked = array_flip(array_map('intval', $decisions[$row['row']]['zero'] ?? []));

                foreach ($row['months'] as $month => $cell) {
                    // A vacated cell writes a firm 0 rather than deleting the row:
                    // an empty cell is where the ledger ghost re-offers the figure
                    // that is probably how the stale amount arrived. Only a *notable*
                    // kept cell qualifies — a file carrying Jan–Mar leaves nine
                    // blanks on every row and none of them is an amount that moved.
                    $zero = $cell['state'] === 'kept'
                        && $cell['notable']
                        && isset($asked[$month]);

                    if (! $zero && ! in_array($cell['state'], ['new', 'changed'], true)) {
                        continue;
                    }

                    TrackingEntry::query()->updateOrCreate(
                        ['category_id' => $row['category_id'], 'year' => $year, 'month' => $month],
                        [
                            'amount' => $zero ? 0 : $cell['value'],
                            // Written on update as well as create: re-importing over
                            // an estimated cell makes it an imported one.
                            'source' => TrackingSource::Import,
                        ],
                    );
                    $written++;
                    $zero and $zeroed++;
                }
            }

            return ['written' => $written, 'zeroed' => $zeroed];
        });
    }

    /**
     * @return Collection<string, TrackingEntry>
     */
    private function entriesFor(int $year)
    {
        return TrackingEntry::forUser()->where('year', $year)->get()
            ->keyBy(fn (TrackingEntry $e) => $e->category_id.'_'.$e->month);
    }

    /**
     * Column 1..12 of a data row, parsed but not yet compared against what is
     * already stored.
     *
     * Signs are kept exactly as written. A negative is a credit, which the
     * worksheet stores (see the tracking rule), so this is a straight read — the
     * bounds are symmetric for the same reason TrackingController::upsertCell's
     * are. Any reinterpretation of the file's sign convention is applyFlip()'s
     * job, and it happens later, once the row's category is known.
     *
     * @param  list<string>  $raw
     * @return array<int, array{value:?float, current:?string, state:string, error:?string, notable:bool}>
     */
    private function parseMonths(array $raw): array
    {
        $months = [];

        for ($month = 1; $month <= 12; $month++) {
            $text = trim($raw[$month] ?? '');
            $value = CsvReader::parseNumber($text);

            if ($text === '') {
                $months[$month] = ['value' => null, 'current' => null, 'state' => 'skip', 'error' => null, 'notable' => false];

                continue;
            }

            $error = match (true) {
                $value === null => 'Not a number',
                abs($value) > self::MAX_AMOUNT => 'Too large',
                default => null,
            };

            $months[$month] = [
                'value' => $error === null ? round($value, 2) : null,
                'current' => null,
                'state' => $error === null ? 'new' : 'error',
                'error' => $error,
                // Set by resolveStates() on a 'kept' cell, and never elsewhere;
                // carried on every cell so the shape stays uniform for Blade.
                'notable' => false,
            ];
        }

        return $months;
    }

    /**
     * "My export signs this section's amounts the other way around."
     *
     * Cash-flow-aware, and independently so: Cash Out and Transfer share one
     * flip decision, Cash In carries its own. A file from a tool that signs
     * money out as negative and income positive only needs the first; a tool
     * that inverts the other way, or both, is handled the same way in whatever
     * section it affects. It runs after the category resolves, because until
     * then there is no cash flow to be aware of, which is why it cannot live
     * in parseMonths().
     *
     * Note it is a *flip*, not an abs(): inside such an export a genuine credit
     * is written the opposite of everything else in its section and becomes
     * the negative the worksheet now stores. abs() — the old, unconditional
     * behavior this replaced — folded the two together and there was no way
     * back from it.
     *
     * @param  array<int, array{value:?float, current:?string, state:string, error:?string, notable:bool}>  $months
     * @return array<int, array{value:?float, current:?string, state:string, error:?string, notable:bool}>
     */
    private function applyFlip(array $months, CashFlow $flow, bool $flipOutflow, bool $flipIncome): array
    {
        $flip = $flow === CashFlow::Income ? $flipIncome : $flipOutflow;

        if (! $flip) {
            return $months;
        }

        foreach ($months as $month => $cell) {
            if ($cell['state'] === 'new' && $cell['value'] !== null) {
                $months[$month]['value'] = -$cell['value'];
            }
        }

        return $months;
    }

    /**
     * Compare the figures against what the worksheet already holds.
     *
     * A blank cell over a stored value becomes 'kept' rather than staying
     * 'skip', so the preview can print the figure that survives the import. An
     * em dash there reads as "nothing now, nothing coming", and the case that
     * matters is an amount *moved* to another row in the file: the vacated cell
     * keeps the old value while the new row imports it, and the year quietly
     * counts the same money twice.
     *
     * 'notable' narrows that to the blanks worth reading. A file carrying only
     * Jan–Mar leaves nine blank months on every row, and flagging all of them
     * would train the user to ignore the mark — the same reason ROADMAP.md
     * gives for keeping the account-number guard off the import path. A month
     * the file fills in on some *other* row but left blank here is the
     * suspicious one, and that is exactly the moved-amount case.
     *
     * @param  array<int, array{value:?float, current:?string, state:string, error:?string, notable:bool}>  $months
     * @param  Collection<string, TrackingEntry>  $entries
     * @param  array<int, true>  $covered  months the file supplies on any row
     * @return array<int, array{value:?float, current:?string, state:string, error:?string, notable:bool}>
     */
    private function resolveStates(array $months, Category $category, $entries, array $covered): array
    {
        foreach ($months as $month => $cell) {
            if (! in_array($cell['state'], ['new', 'skip'], true)) {
                continue;
            }

            $existing = $entries[$category->id.'_'.$month] ?? null;
            if ($existing === null) {
                continue;
            }

            $months[$month]['current'] = $this->money($existing->amount);

            if ($cell['state'] === 'skip') {
                $months[$month]['state'] = 'kept';
                $months[$month]['notable'] = isset($covered[$month]);

                continue;
            }

            $months[$month]['state'] = $this->money($cell['value']) === $months[$month]['current']
                ? 'unchanged'
                : 'changed';
        }

        return $months;
    }

    /**
     * @param  array<int, array{state:string}>  $months
     */
    private function hasValues(array $months): bool
    {
        foreach ($months as $cell) {
            if ($cell['state'] !== 'skip') {
                return true;
            }
        }

        return false;
    }

    /**
     * A file whose month columns are missing or out of order would import every
     * amount into the wrong month, silently. Say so instead.
     *
     * @param  list<string>  $headers
     */
    private function headerError(array $headers): ?string
    {
        foreach (self::MONTHS as $offset => $label) {
            $header = mb_strtolower(trim($headers[$offset + 1] ?? ''));
            if (! str_starts_with($header, mb_strtolower($label))) {
                return 'Expected the first row to be column headers: Category, '
                    .implode(', ', self::MONTHS).'.';
            }
        }

        return null;
    }

    private function money(float|string|null $amount): string
    {
        return Money::plain($amount);
    }
}
