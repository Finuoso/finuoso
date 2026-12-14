<?php

namespace App\Http\Controllers;

use App\Enums\TrackingSource;
use App\Models\Budget;
use App\Models\Category;
use App\Models\TrackingEntry;
use App\Models\Transaction;
use App\Services\BackfillEstimator;
use App\Services\BudgetReportService;
use App\Services\GuidanceEvaluator;
use App\Services\HistoryPlausibilityService;
use App\Services\TransactionSummaryService;
use App\Support\CurrentUser;
use App\Support\MonthKeys;
use App\Support\MonthParam;
use App\Support\TrackingCoverage;
use App\Support\YearParam;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\View\View;

/**
 * Filling in the years before the user arrived.
 *
 * The app is built to compare years — Biggest Movers needs two consecutive
 * tracked ones before it says anything at all, and the report's gray ramp is
 * dimensioned for six — and a new account has none. This is the surface that
 * closes that gap, and it deliberately holds *three* ways in rather than one:
 * estimate a year from memory, upload a worksheet CSV, or adopt the totals of a
 * ledger already holding that year's transactions. A future importer for the
 * Quicken-shaped formats becomes a fourth door here and reshapes nothing.
 *
 * Every method clamps its year and none resolves it: the remembered-year rule
 * says only an explicit navigation may move the year the planner, worksheet and
 * report open on, and backfilling 2019 must not strand the user there.
 */
class BackfillController extends Controller
{
    public function __construct(
        private readonly BackfillEstimator $estimator,
        private readonly BudgetReportService $report,
    ) {}

    /** The hub: every year in the horizon that isn't already sufficiently tracked. */
    public function index(): View
    {
        $current = (int) now()->year;
        $horizon = (int) config('finuoso.backfill.horizon', 5);
        $years = range($current - 1, $current - $horizon);

        $categoryCount = Category::forUser()->count();
        $fullyEntered = TrackingCoverage::fullyEnteredCounts();
        $sufficientRatio = (float) config('finuoso.backfill.sufficient_ratio', 0.5);

        // Omit a year once enough of it is already there — the hub exists to
        // close gaps, and offering to "fill in" a year that's basically done is
        // noise. $categoryCount === 0 keeps every year rather than dividing by
        // zero; that branch is defensive, since a no-categories user is sent to
        // the planner before this list ever renders.
        $years = array_values(array_filter($years, function (int $year) use ($fullyEntered, $categoryCount, $sufficientRatio) {
            return $categoryCount === 0 || ($fullyEntered[$year] ?? 0) / $categoryCount < $sufficientRatio;
        }));

        return view('backfill.index', [
            'years' => $years,
            'coverage' => TrackingCoverage::byYear(),
            'categoryCount' => $categoryCount,
            'accountsEnabled' => CurrentUser::accountsEnabled(),
            'ledgerYears' => $this->yearsWithTransactions($years),
        ]);
    }

    /**
     * The entry grid: one row per category, seeded so it is an edit rather than
     * a form.
     *
     * Serves both the fresh GET and the review's Back POST. On the way back the
     * posted figures win over the seeds — going back has to return what the user
     * typed, not re-derive the grid and quietly discard it.
     */
    public function estimate(Request $request, int $year): View
    {
        $year = YearParam::clamp($year);
        $categories = Category::forUser()->ordered()->get();

        abort_if($categories->isEmpty(), 404);

        return view('backfill.estimate', [
            'year' => $year,
            'sections' => $this->sections($categories),
            'seeds' => $this->estimator->seeds(
                $year,
                $this->report->actualsByCategoryYear(),
                $this->currentBudgets(),
                $this->existingMonths($year),
            ),
            'entered' => $request->isMethod('post') ? $this->validatedRows($request) : [],
            'coverage' => TrackingCoverage::forYear($year),
        ]);
    }

    /**
     * The coherence step. Nothing is written here — it is the one moment the
     * user is looking at every figure at once, which is what makes it the place
     * to say "you entered $200 and every other year runs about $1,200".
     */
    public function review(Request $request, HistoryPlausibilityService $plausibility, int $year): View
    {
        $year = YearParam::clamp($year);
        $rows = $this->validatedRows($request);

        $categories = Category::forUser()->ordered()->get();
        $annual = $this->estimator->annualTotals($rows);

        // One fetch of each matrix, shared by the flags below and by the seeds
        // the estimate screen rendered — the reason both services take them as
        // arguments rather than querying for themselves.
        $actuals = $this->report->actualsByCategoryYear();
        $existingMonths = $this->existingMonths($year);
        $stored = collect($existingMonths)->map(fn (array $months) => round(array_sum($months), 2))->all();

        // Categories the user entered a figure for that already hold a stored
        // month — what committing would overwrite unless the user opts in.
        $conflicts = array_intersect_key($existingMonths, $annual);

        return view('backfill.review', [
            'year' => $year,
            'rows' => $rows,
            'sections' => $this->sections($categories->whereIn('id', array_keys($annual))),
            'annual' => $annual,
            'months' => $this->estimator->months($annual),
            'flags' => $plausibility->check($year, $annual, $actuals, $this->currentBudgets()),
            'stored' => $stored,
            'categoryCount' => $categories->count(),
            'hasConflicts' => $conflicts !== [],
            'conflictCount' => count($conflicts),
        ]);
    }

    /**
     * Write the estimate.
     *
     * A merge, matching the tracking CSV rule: a skipped row writes nothing and
     * leaves whatever is stored alone, so running the wizard can never wipe a
     * year. Unlike the CSV importers this cannot re-derive from a file — there
     * is none — so the posted figures are validated directly, against the same
     * bounds TrackingController::upsertCell enforces.
     *
     * The same protection now extends to non-skipped rows: a month that already
     * holds an entry is left alone unless the review page's `overwrite_existing`
     * box was checked, so re-running the wizard over real data does not silently
     * replace it with a flat-spread guess.
     */
    public function commit(Request $request, GuidanceEvaluator $guidance, int $year): RedirectResponse
    {
        $year = YearParam::clamp($year);
        $rows = $this->validatedRows($request);
        $overwrite = $request->boolean('overwrite_existing');

        $categories = Category::forUser()->pluck('id')->flip();
        $months = $this->estimator->months($this->estimator->annualTotals($rows));
        $existingMonths = $this->existingMonths($year);

        [$written, $skipped] = DB::transaction(function () use ($categories, $months, $existingMonths, $overwrite, $year) {
            $written = 0;
            $skipped = 0;

            foreach ($months as $categoryId => $byMonth) {
                // A category id posted for someone else's row, or one deleted
                // between the review and the commit.
                if (! $categories->has($categoryId)) {
                    continue;
                }

                foreach ($byMonth as $month => $amount) {
                    if (! $overwrite && isset($existingMonths[$categoryId][$month])) {
                        $skipped++;

                        continue;
                    }

                    TrackingEntry::query()->updateOrCreate(
                        ['category_id' => $categoryId, 'year' => $year, 'month' => $month],
                        [
                            'amount' => $amount,
                            'source' => TrackingSource::Estimate,
                        ],
                    );
                    $written++;
                }
            }

            return [$written, $skipped];
        });

        // Guidance reads the worksheet (TrackingController::upsertCell() says why).
        $guidance->forget($request->user());

        $categoryCount = count(array_intersect_key($months, $categories->all()));

        return redirect()->route('tracking.index', ['year' => $year])->with(
            'status',
            "Estimated {$categoryCount} ".Str::plural('category', $categoryCount)." across {$year}"
                .' ('.$written.' '.Str::plural('month', $written).' filled in'
                .($skipped > 0 ? ", {$skipped} left as already recorded" : '').').',
        );
    }

    /**
     * What adopting this year's ledger totals would fill in, counted on demand.
     *
     * The confirm modal quotes this rather than a figure rendered onto the page —
     * BudgetYearDeletionImpact's rule, and for its reason: a count baked in at
     * render goes stale, and a confirmation that guesses is worse than none.
     *
     * Optionally scoped to a set of months, which is how the tracking
     * worksheet's month actions reach this — see requestedMonths() below.
     */
    public function ledgerImpact(Request $request, TransactionSummaryService $summary, int $year): JsonResponse
    {
        $year = YearParam::clamp($year);
        $months = $this->requestedMonths($request);
        $totals = MonthKeys::only($summary->totalsForYear($year), $months);
        $fillable = $this->withoutOccupiedCells($totals, $year);

        return response()->json([
            'year' => $year,
            'months' => $months,
            'cells' => count($fillable),
            'categories' => count(array_unique(array_map(
                fn (string $key) => explode('_', $key)[0],
                array_keys($fillable),
            ))),
            // Named out loud in the confirmation: a cell the user already filled
            // in is left exactly as it is, and that is the whole safety story.
            'occupied' => count($totals) - count($fillable),
        ]);
    }

    /**
     * Adopt a year of ledger totals into the worksheet.
     *
     * Fills **only empty cells**. That is not a safety bolt-on, it is the ghost's
     * own semantics applied to a whole year at once: the worksheet already offers
     * a ledger total as a placeholder in an empty cell and as a variance hint
     * against a stored one, because the worksheet is the source of truth and a
     * figure the user typed outranks a figure we summed.
     *
     * A whole year from the backfill hub, or the months the worksheet's month
     * actions ticked. The scoping happens *before* withoutOccupiedCells(), and
     * on the same line ledgerImpact() applies it, so the preview and the write
     * stay one computation — which is the property this pair has always had and
     * the one most easily lost by teaching a second caller the same filter.
     */
    public function adoptLedger(
        Request $request,
        TransactionSummaryService $summary,
        GuidanceEvaluator $guidance,
        int $year,
    ): RedirectResponse {
        $year = YearParam::clamp($year);
        $months = $this->requestedMonths($request);
        $fillable = $this->withoutOccupiedCells(
            MonthKeys::only($summary->totalsForYear($year), $months),
            $year,
        );

        DB::transaction(function () use ($fillable, $year) {
            foreach ($fillable as $key => $amount) {
                [$categoryId, $month] = explode('_', $key);

                TrackingEntry::query()->create([
                    'category_id' => (int) $categoryId,
                    'year' => $year,
                    'month' => (int) $month,
                    'amount' => $amount,
                    'source' => TrackingSource::Ledger,
                ]);
            }
        });

        $guidance->forget($request->user());

        $count = count($fillable);
        // The unscoped sentences are unchanged, deliberately — the hub's flow is
        // untouched by any of this. A scoped call names the months instead of
        // the year, since "every 2026 cell" would be a claim about eleven months
        // nobody asked about.
        $where = $months === null ? "{$year}" : MonthParam::list($months)." {$year}";

        return redirect()->route('tracking.index', ['year' => $year])->with(
            'status',
            $count === 0
                ? "Nothing to adopt — every {$where} cell your ledger covers already has a figure."
                : "Filled in {$count} ".Str::plural('cell', $count)." for {$where} from your ledger.",
        );
    }

    /**
     * The months a caller scoped this to, or null for the whole year.
     *
     * `sometimes` rather than `required`: the backfill hub sends nothing at all
     * and means the year, which is what keeps its call byte-for-byte what it
     * was. The bounds mirror TrackingController::MONTH_RULES, so a selection the
     * worksheet would let you make is one this will accept.
     *
     * @return array<int, int>|null
     */
    private function requestedMonths(Request $request): ?array
    {
        $validated = $request->validate([
            'months' => ['sometimes', 'array', 'min:1', 'max:12'],
            'months.*' => ['integer', 'between:1,12'],
        ]);

        return isset($validated['months'])
            ? array_map('intval', $validated['months'])
            : null;
    }

    /**
     * The ledger totals with no worksheet entry behind them. Both arrays are
     * keyed "{categoryId}_{month}", the grain the worksheet keys its own cells
     * at, so the filter is one array_diff_key.
     *
     * @param  array<string, string>  $totals
     * @return array<string, string>
     */
    private function withoutOccupiedCells(array $totals, int $year): array
    {
        $occupied = TrackingEntry::forUser()->where('year', $year)
            ->get(['category_id', 'month'])
            ->mapWithKeys(fn (TrackingEntry $entry) => [$entry->category_id.'_'.$entry->month => true])
            ->all();

        return array_diff_key($totals, $occupied);
    }

    /**
     * The posted grid.
     *
     * `mode` carries the meaning and `amount` is only a number, so a row whose
     * mode is skip is dropped by the estimator without its amount ever being
     * read — which is what lets the form post every row unconditionally and keeps
     * the review's hidden fields a straight round trip of what was entered.
     *
     * @return array<int, array{mode: string, amount: mixed}>
     */
    private function validatedRows(Request $request): array
    {
        $validated = $request->validate([
            'rows' => ['array'],
            'rows.*.mode' => ['nullable', 'in:'.implode(',', BackfillEstimator::modes())],
            // The same bounds TrackingController::upsertCell enforces, since this
            // writes the same column. Negatives are allowed here not because a
            // user estimates a credit year from memory, but because
            // BackfillEstimator::seeds() reads *stored* tracking — so a seed off
            // a year holding a credit has to be able to round-trip rather than
            // jamming against a floor it can never satisfy.
            'rows.*.amount' => ['nullable', 'numeric', 'min:-999999999', 'max:999999999'],
        ]);

        $rows = [];

        foreach ($validated['rows'] ?? [] as $categoryId => $row) {
            $rows[(int) $categoryId] = [
                'mode' => $row['mode'] ?? BackfillEstimator::MODE_SKIP,
                'amount' => $row['amount'] ?? null,
            ];
        }

        return $rows;
    }

    /**
     * Categories grouped the way the worksheet groups them — by cash flow, then
     * by group name. Category::ordered() already clusters them, so this only
     * decides where the heading rows fall.
     *
     * @param  Collection<int, Category>  $categories
     */
    private function sections($categories)
    {
        return $categories->groupBy(fn (Category $category) => $category->cash_flow->value)
            ->map(fn ($byFlow) => $byFlow->groupBy('group_name'));
    }

    /** @return array<int, float> current-year annual budget by category id */
    private function currentBudgets(): array
    {
        return Budget::forUser()->where('year', now()->year)
            ->pluck('amount', 'category_id')
            ->map(fn ($amount) => (float) $amount)
            ->all();
    }

    /**
     * What one year already holds, by category id and month — the shape the
     * estimate wizard's default/tag, the review's conflict count, and the
     * commit's overwrite protection all read.
     *
     * @return array<int, array<int, float>> categoryId => [month => amount]
     */
    private function existingMonths(int $year): array
    {
        return TrackingEntry::forUser()->where('year', $year)
            ->get(['category_id', 'month', 'amount'])
            ->groupBy('category_id')
            ->map(fn ($rows) => $rows->pluck('amount', 'month')->map(fn ($amount) => (float) $amount)->all())
            ->all();
    }

    /**
     * Which of the offered years hold ledger transactions at all — the hub only
     * offers the adopt door where there is something behind it.
     *
     * @param  list<int>  $years
     * @return list<int>
     */
    private function yearsWithTransactions(array $years): array
    {
        if (! CurrentUser::accountsEnabled() || $years === []) {
            return [];
        }

        $from = min($years).'-01-01';
        $to = max($years).'-12-31';

        return Transaction::forUser()
            ->whereNotNull('category_id')
            ->whereBetween('date', [$from, $to])
            ->selectRaw('DISTINCT '.$this->yearExpression().' as tx_year')
            ->pluck('tx_year')
            ->map(fn ($year) => (int) $year)
            ->all();
    }

    /** YEAR() on MySQL, strftime on SQLite — the suite runs against both. */
    private function yearExpression(): string
    {
        return DB::connection()->getDriverName() === 'sqlite'
            ? "CAST(strftime('%Y', date) AS INTEGER)"
            : 'YEAR(date)';
    }
}
