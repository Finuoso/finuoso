<?php

namespace App\Http\Controllers;

use App\Enums\TrackingSource;
use App\Models\Budget;
use App\Models\Category;
use App\Models\TrackingEntry;
use App\Services\BudgetByMonth;
use App\Services\BudgetVarianceService;
use App\Services\GuidanceEvaluator;
use App\Services\TransactionSummaryService;
use App\Services\YearNavigationService;
use App\Support\CurrentUser;
use App\Support\Money;
use App\Support\MonthKeys;
use App\Support\MonthParam;
use App\Support\NumericInput;
use App\Support\TrackingClearImpact;
use App\Support\TrackingMonthStatus;
use App\Support\TrackingPayload;
use App\Support\TrackingProgress;
use App\Support\ViewPreference;
use App\Support\WorksheetFill;
use App\Support\YearParam;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Ports legacy tracking.php + api/update_tracking.php. The legacy page ran
 * one query per grid cell and its save endpoint rewrote every cell (deleting
 * rows whose amount loosely equalled 0); this loads the grid in one query
 * and saves a single cell at a time — an explicit zero is stored, only an
 * emptied field deletes.
 */
class TrackingController extends Controller
{
    /**
     * The month selection the month actions here are scoped by. Shared verbatim
     * between each impact preview and its write, so a preview can never be
     * asked about a selection the write would reject.
     */
    private const MONTH_RULES = [
        'months' => ['required', 'array', 'min:1', 'max:12'],
        'months.*' => ['integer', 'between:1,12'],
    ];

    public function index(
        Request $request,
        YearNavigationService $years,
        TransactionSummaryService $summary,
        BudgetVarianceService $variance,
        BudgetByMonth $byMonth,
        ?int $year = null,
    ): View {
        $year = YearParam::resolve($year);

        $categories = Category::forUser()->ordered()->get();

        $entries = TrackingEntry::forUser()->where('year', $year)->get()
            ->keyBy(fn (TrackingEntry $e) => $e->category_id.'_'.$e->month);

        $budgetMonths = $byMonth->forYear($year);

        // Monthly average, next to Budget/mo: this year's tracked entries only,
        // divided by the number of distinct months actually tracked — not a
        // fixed /12 like the budget figure, since a category three months into
        // the year has three months of pace to report, not a ninth of one.
        $categoryAvgPerMonth = $entries->groupBy('category_id')->map(
            fn ($group) => $group->sum('amount') / $group->pluck('month')->unique()->count()
        );
        $categoryFlow = $categories->mapWithKeys(fn (Category $c) => [$c->id => $c->cash_flow->value]);
        $flowAvgPerMonth = $entries->groupBy(fn (TrackingEntry $e) => $categoryFlow[$e->category_id] ?? null)->map(
            fn ($group) => $group->sum('amount') / $group->pluck('month')->unique()->count()
        );

        // Single-month mode is a *render-time narrowing*, nothing more: every
        // query above already loads the whole year, so the mode only decides how
        // many month columns come out the other end. That is what keeps one
        // route, one controller and one set of variance/ghost/CSV wiring.
        $monthMode = ViewPreference::get('tracking.month_mode');
        $month = MonthParam::resolve($request->has('month') ? $request->integer('month') : null);
        $months = $monthMode ? [$month] : range(1, 12);

        // Second level of grouping, optional: Category::ordered() already sorts by
        // group_name before sort_order, so the rows arrive clustered either way —
        // only the heading row is added or left out. Unlike the planner's
        // groups-off this is a rendered row rather than a CSS toggle, because the
        // per-section running totals are accumulated as the rows are emitted.
        $grouped = $categories->groupBy(fn (Category $c) => $c->cash_flow->value);
        if (ViewPreference::get('tracking.show_groups')) {
            $grouped = $grouped->map(fn ($byFlow) => $byFlow->groupBy('group_name'));
        } else {
            // With no group headings the group_name/sort_order clustering just
            // looks random; alphabetical is the order a flat list should read in.
            $grouped = $grouped->map(fn ($byFlow) => $byFlow->sortBy('name')->values());
        }

        $filledMonths = $entries->pluck('month')->unique()->sort()->values()->all();

        return view('tracking.index', [
            'year' => $year,
            'month' => $month,
            'monthMode' => $monthMode,
            'months' => $months,
            'showGroups' => ViewPreference::get('tracking.show_groups'),
            // Counted from what this page already loaded. TrackLastMonthRule asks
            // the same question of the database — one definition, two callers.
            'progress' => TrackingProgress::fromLoaded($categories, $entries, $month),
            // The months Copy a month can copy from: those holding a figure.
            'filledMonths' => $filledMonths,
            // Which months the reports count: the shading, and the words with it.
            'monthStatus' => TrackingMonthStatus::forYear($year, $filledMonths),
            'categories' => $grouped,
            'entries' => $entries,
            // The ledger ghosts are advisory hints, so a user who has turned
            // Accounts off simply gets none — every cell branch already treats a
            // missing actual as "nothing to compare against".
            'actuals' => CurrentUser::accountsEnabled() ? $summary->totalsForYear($year) : [],
            // The month actions' Fill half is the backfill hub's ledger adoption
            // scoped to a selection, so it lives behind the same gate: with
            // Accounts off neither the button nor its modal is rendered, and the
            // endpoint it would have posted to 404s anyway.
            'accountsEnabled' => CurrentUser::accountsEnabled(),
            'variance' => $variance->cellStates($categories, $entries, $budgetMonths),
            'budgetMonths' => $budgetMonths,
            'categoryAvgPerMonth' => $categoryAvgPerMonth,
            'flowAvgPerMonth' => $flowAvgPerMonth,
            'budgetExists' => $years->budgetExistsFor($year),
            'prevYear' => $years->previousYearWithData($year),
            'nextYear' => $years->nextYearWithData($year),
            'maxYear' => YearParam::max(),
            'navigableYears' => $years->navigableYears($year),
        ]);
    }

    public function upsertCell(
        Request $request,
        BudgetVarianceService $variance,
        GuidanceEvaluator $guidance,
        int $year,
        Category $category,
        int $month,
    ): JsonResponse {
        abort_unless($category->user_id === CurrentUser::id(), 404);
        abort_if($year < YearParam::MIN || $year > YearParam::max(), 404);
        abort_unless($month >= 1 && $month <= 12, 404);
        $request->merge(NumericInput::sanitizeFields($request->all(), ['amount']));

        $validated = $request->validate([
            // Symmetric bounds: a negative is a credit (see the tracking rule),
            // and a floor keeps the too-large guard working in both directions —
            // a bare `numeric` would let -9999999999 sail through.
            'amount' => ['sometimes', 'nullable', 'numeric', 'min:-999999999', 'max:999999999'],
            'note' => ['sometimes', 'nullable', 'string', 'max:255'],
        ]);

        $keys = ['category_id' => $category->id, 'year' => $year, 'month' => $month];

        // A note can only be attached to a cell that already holds a tracked
        // amount — clearing the amount deletes the row, note included, same as
        // it always has. A note-only save (the note modal, independent of the
        // autosaving amount field) therefore has nothing to attach to when no
        // row exists yet.
        if (! $request->has('amount')) {
            $entry = TrackingEntry::query()->where($keys)->first();
            abort_if($entry === null, 422, 'Add an amount before adding a note.');

            $entry->update(['note' => $validated['note'] ?? null]);

            return response()->json(TrackingPayload::make(
                $category,
                $year,
                Money::plain($entry->amount),
                $entry->note,
                $variance,
            ));
        }

        // An amount saved or cleared can change what guidance says (whether last
        // month is tracked, how the year is running), so each branch below drops
        // the cached snapshot once its write lands rather than leaving it to the
        // TTL — the dashboard read "Nothing is recorded for November" for five
        // minutes after November was filled in. After the write, not before, or
        // a dashboard load in between would cache the old answer again. A
        // note-only save above changes no figure any rule reads.
        if ($validated['amount'] === null || $validated['amount'] === '') {
            TrackingEntry::query()->where($keys)->delete();
            $guidance->forget($request->user());

            return response()->json(TrackingPayload::make($category, $year, null, null, $variance));
        }

        // source is written on every save, not only on create: typing over a cell
        // the backfill wizard estimated is what promotes it back to Manual, which
        // is the whole reason the column is worth carrying. note is set only when
        // the request actually carried one, so an amount-only autosave never
        // clobbers a note saved separately from the note modal.
        $entry = TrackingEntry::query()->updateOrCreate(
            $keys,
            [
                'amount' => $validated['amount'],
                'source' => TrackingSource::Manual,
                ...($request->has('note') ? ['note' => $validated['note']] : []),
            ],
        );
        $guidance->forget($request->user());

        return response()->json(TrackingPayload::make(
            $category,
            $year,
            Money::plain($entry->amount),
            $entry->note,
            $variance,
        ));
    }

    /**
     * The transactions behind one cell's ledger figure, for the grid's ledger
     * popover. Read-only and behind accounts-enabled; the same guards as
     * upsertCell(), so a guessed category, year or month is a 404.
     */
    public function cellTransactions(TransactionSummaryService $summary, int $year, Category $category, int $month): JsonResponse
    {
        abort_unless($category->user_id === CurrentUser::id(), 404);
        abort_if($year < YearParam::MIN || $year > YearParam::max(), 404);
        abort_unless($month >= 1 && $month <= 12, 404);

        return response()->json($summary->cellBreakdown($category, $year, $month));
    }

    /**
     * What clearing the selected months would destroy, counted on demand — see
     * TrackingClearImpact for what each figure is for.
     */
    public function clearImpact(Request $request, TransactionSummaryService $summary, int $year): JsonResponse
    {
        $this->guardYear($year);

        return response()->json(TrackingClearImpact::make(
            $year,
            $request->validate(self::MONTH_RULES)['months'],
            $summary,
        ));
    }

    /**
     * Clear whole months of the worksheet.
     *
     * It **deletes** rather than writing zeros, and the distinction is the
     * tracking rule's three states rather than an implementation detail: no row
     * means *not tracked yet* and is what makes the ledger offer a ghost, a row
     * holding 0 means *nothing happened* and suppresses it. Note that
     * TrackingCsvService::commit() writes a firm 0 for a vacated cell for
     * exactly the opposite reason — an import saying "this is genuinely empty"
     * must not have its figure re-offered. This says "forget it and show me the
     * ledger again", which is the whole point of the action, so it deletes.
     *
     * Notes go with their rows, as they always have on a single cleared cell;
     * the confirm counts them separately for that reason.
     *
     * One query, and it may safely be one: tracking_entries registers no
     * deleting hook and nothing cascades off it.
     */
    public function clearMonths(Request $request, GuidanceEvaluator $guidance, int $year): RedirectResponse
    {
        $this->guardYear($year);
        $months = $request->validate(self::MONTH_RULES)['months'];

        $deleted = TrackingEntry::forUser()->where('year', $year)
            ->whereIn('month', $months)
            ->delete();

        // The same reason upsertCell() gives: guidance reads these figures.
        $guidance->forget($request->user());

        return redirect()->route('tracking.index', ['year' => $year])->with(
            'status',
            $deleted === 0
                ? 'Nothing to clear — '.MonthParam::list($months).' held no figures.'
                : 'Cleared '.$deleted.' '.Str::plural('entry', $deleted)
                    .' from '.MonthParam::list($months).' '.$year.'.',
        );
    }

    /**
     * What filling the selected months from the budget would write, counted on
     * demand behind the confirm's disabled button, as Fill from ledger's is.
     */
    public function budgetImpact(Request $request, int $year): JsonResponse
    {
        $this->guardYear($year);
        $months = array_map('intval', $request->validate(self::MONTH_RULES)['months']);
        $cells = MonthKeys::only(WorksheetFill::budgetCells($year), $months);

        return response()->json(WorksheetFill::impact($year, $months, $cells, WorksheetFill::emptyOnly($cells, $year)));
    }

    /**
     * Fill the selected months' empty cells with each month's share of the
     * budget: a quick way to stand in for months the user cannot reconstruct,
     * so the year's reports have something in them.
     *
     * Fill from ledger's rule with another source (WorksheetFill), so it
     * writes **empty cells only**, scoped before the filter on the same line
     * budgetImpact() uses. Stored as `Estimate`, because a budget figure is a
     * guess at what happened, the backfill wizard's kind of figure: Plan
     * Accuracy and the planner already flag a year holding estimates, and
     * typing over the cell promotes it to Manual (upsertCell writes the source
     * on every save). Not behind accounts-enabled: it reads only the budget.
     */
    public function fillFromBudget(Request $request, GuidanceEvaluator $guidance, int $year): RedirectResponse
    {
        $this->guardYear($year);
        $months = array_map('intval', $request->validate(self::MONTH_RULES)['months']);
        $fillable = WorksheetFill::emptyOnly(MonthKeys::only(WorksheetFill::budgetCells($year), $months), $year);

        DB::transaction(function () use ($fillable, $year) {
            foreach ($fillable as $key => $amount) {
                [$categoryId, $month] = explode('_', $key);

                TrackingEntry::query()->create([
                    'category_id' => (int) $categoryId,
                    'year' => $year,
                    'month' => (int) $month,
                    'amount' => $amount,
                    'source' => TrackingSource::Estimate,
                ]);
            }
        });

        // The same reason upsertCell() gives: guidance reads these figures.
        $guidance->forget($request->user());

        $count = count($fillable);
        $where = MonthParam::list($months).' '.$year;

        return redirect()->route('tracking.index', ['year' => $year])->with(
            'status',
            $count === 0
                ? "Nothing to fill — every {$where} cell with a budget already has a figure."
                : "Filled in {$count} ".Str::plural('cell', $count)." for {$where} from your budget.",
        );
    }

    /**
     * What copying one month onto the selected ones would do, for its confirm:
     * the empty cells it writes and the figures it replaces, named apart.
     */
    public function copyImpact(Request $request, int $year): JsonResponse
    {
        $this->guardYear($year);
        [$from, $targets] = $this->copyScope($request);
        $parts = WorksheetFill::partition(WorksheetFill::copyCells($year, $from, $targets), $year);
        $touched = array_keys($parts['write'] + $parts['replace']);

        return response()->json([
            'year' => $year,
            'from' => $from,
            'months' => $targets,
            'source' => TrackingEntry::forUser()->where('year', $year)->where('month', $from)->count(),
            'cells' => count($parts['write']),
            'replaced' => count($parts['replace']),
            'categories' => count(array_unique(array_map(fn (string $key) => explode('_', $key)[0], $touched))),
        ]);
    }

    /**
     * Copy one month's figures onto the selected months: a seed for a partly
     * tracked year whose months look alike (an empty one is the backfill
     * wizard's). Unlike the fills it **overwrites**, and its confirm says how
     * many figures it replaces apart from how many it writes. Every cell it
     * touches is stored as `Estimate`, a seed to edit rather than a record, so
     * typing over one promotes it to Manual and the reports flag the year. A
     * replaced cell keeps its note; only the amount is the copy's.
     */
    public function copyMonth(Request $request, GuidanceEvaluator $guidance, int $year): RedirectResponse
    {
        $this->guardYear($year);
        [$from, $targets] = $this->copyScope($request);
        $parts = WorksheetFill::partition(WorksheetFill::copyCells($year, $from, $targets), $year);

        DB::transaction(function () use ($parts, $year) {
            foreach ($parts['write'] + $parts['replace'] as $key => $amount) {
                [$categoryId, $month] = explode('_', $key);

                TrackingEntry::forUser()->updateOrCreate(
                    ['category_id' => (int) $categoryId, 'year' => $year, 'month' => (int) $month],
                    ['amount' => $amount, 'source' => TrackingSource::Estimate],
                );
            }
        });

        // The same reason upsertCell() gives: guidance reads these figures.
        $guidance->forget($request->user());

        $written = count($parts['write']);
        $replaced = count($parts['replace']);
        $where = MonthParam::list($targets).' '.$year;
        $source = MonthParam::label($from);

        return redirect()->route('tracking.index', ['year' => $year])->with(
            'status',
            $written + $replaced === 0
                ? "Nothing to copy — {$where} already matches {$source}."
                : "Copied {$source} onto {$where}: "
                    .collect([
                        $written > 0 ? $written.' '.Str::plural('cell', $written).' filled in' : null,
                        $replaced > 0 ? $replaced.' '.Str::plural('figure', $replaced).' replaced' : null,
                    ])->filter()->implode(', ').', marked as estimates.',
        );
    }

    /**
     * The source month and the months it is copied onto, the source never
     * among them. Shared by the impact and the write, as MONTH_RULES is.
     *
     * @return array{0: int, 1: array<int, int>}
     */
    private function copyScope(Request $request): array
    {
        $valid = $request->validate(self::MONTH_RULES + [
            'from' => ['required', 'integer', 'between:1,12'],
        ]);

        $from = (int) $valid['from'];
        $targets = array_values(array_diff(array_unique(array_map('intval', $valid['months'])), [$from]));
        sort($targets);

        if ($targets === []) {
            throw ValidationException::withMessages(['months' => 'Choose a month to copy onto other than the one being copied.']);
        }

        return [$from, $targets];
    }

    /**
     * Neither clamped nor resolved, exactly as upsertCell is not: a write made
     * from the worksheet must not be able to move the year the planner,
     * worksheet and report open on (the remembered-year rule).
     */
    private function guardYear(int $year): void
    {
        abort_if($year < YearParam::MIN || $year > YearParam::max(), 404);
    }
}
