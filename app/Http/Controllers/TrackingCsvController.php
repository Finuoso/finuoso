<?php

namespace App\Http\Controllers;

use App\Enums\CashFlow;
use App\Http\Controllers\Concerns\StagesCsvUploads;
use App\Models\Category;
use App\Services\GuidanceEvaluator;
use App\Services\TrackingCsvService;
use App\Support\Csv\CsvWriter;
use App\Support\CurrentUser;
use App\Support\YearParam;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * CSV round-trip for the tracking worksheet. Export hands back the grid exactly
 * as it renders; import is upload → preview → commit, with no column-mapping
 * step because the layout is fixed (the intended workflow is export, edit,
 * re-import).
 *
 * Names the file uses that don't match a category are resolved on the preview
 * screen, and the preview can be re-posted to itself so those choices are
 * reflected in the cell states before anything is committed. The sign
 * convention is the other thing settled there — see requestedFlip(),
 * requestedIncomeFlip() and the sign-convention rule in docs/csv-import-rules.md.
 */
class TrackingCsvController extends Controller
{
    use StagesCsvUploads;

    public function __construct(private readonly TrackingCsvService $csv) {}

    public function export(int $year): StreamedResponse
    {
        $year = YearParam::clamp($year);
        ['header' => $header, 'rows' => $rows] = $this->csv->export($year);

        return CsvWriter::download("finuoso-tracking-{$year}.csv", $header, $rows);
    }

    public function create(int $year): View
    {
        return view('tracking.import.create', ['year' => YearParam::clamp($year)]);
    }

    public function preview(Request $request, int $year): View
    {
        $year = YearParam::clamp($year);

        $token = $request->hasFile('file')
            ? $this->stageUpload($request)
            : $this->validatedToken($request);

        $requested = $this->requestedFlip($request);
        $requestedIncome = $this->requestedIncomeFlip($request);
        $mappings = $this->mappingsFrom($request);
        $preview = $this->csv->preview($year, $this->pathForToken($token), $requested, $requestedIncome, $mappings);
        $categories = Category::forUser()->ordered()->get();

        return view('tracking.import.preview', [
            'year' => $year,
            'token' => $token,
            // The flip the grid below was actually built with, which is what the
            // hidden field re-posts — never what was asked for.
            'flipSigns' => $preview['flipSigns'],
            'autoFlipped' => $requested === null && $preview['flipSigns'],
            'flipIncome' => $preview['flipIncome'],
            'autoFlippedIncome' => $requestedIncome === null && $preview['flipIncome'],
            'census' => $preview['signCensus'],
            'rows' => $preview['rows'],
            'headerError' => $preview['headerError'],
            'totals' => $preview['totals'],
            'mappings' => $mappings,
            // Re-posted so a vacate the user has already ticked survives Apply
            // mappings and the sign banner. The import checkboxes get away with
            // not doing this because they re-default to checked; these default
            // to off, so dropping them would silently discard a decision.
            'zeroes' => $this->zeroesFrom($request),
            'categories' => $categories,
            'groups' => $categories->pluck('group_name')->unique()->sort()->values(),
        ]);
    }

    public function commit(Request $request, GuidanceEvaluator $guidance, int $year): RedirectResponse
    {
        $year = YearParam::clamp($year);
        $token = $this->validatedToken($request);

        $decisions = $request->validate([
            'rows' => ['array'],
            'rows.*.import' => ['nullable', 'boolean'],
            // Month numbers, not amounts: which vacated cells the user asked to
            // zero. The service re-derives the states and ignores a month that
            // is not a notable kept cell, so this needs no other guard.
            'rows.*.zero' => ['array'],
            'rows.*.zero.*' => ['integer', 'between:1,12'],
        ])['rows'] ?? [];

        // The hidden fields, never the census: whatever the preview rendered
        // with is what gets written. See TrackingCsvService::commit().
        $flipSigns = $request->boolean('flip_signs');
        $flipIncome = $request->boolean('flip_income');

        ['written' => $written, 'zeroed' => $zeroed] = $this->csv->commit(
            $year,
            $this->pathForToken($token),
            $flipSigns,
            $flipIncome,
            $decisions,
            $this->mappingsFrom($request),
        );

        // Guidance reads the worksheet (TrackingController::upsertCell() says why).
        $guidance->forget($request->user());

        $this->discardUpload($token);

        // A flip changed every figure in its section between the file and the
        // worksheet, and this is the last place that can be said.
        $flippedSections = array_filter([
            $flipSigns ? CashFlow::Expense->sectionHeading().' and '.CashFlow::Transfer->sectionHeading() : null,
            $flipIncome ? CashFlow::Income->sectionHeading() : null,
        ]);
        $flipped = $flippedSections === []
            ? ''
            : ' Signs were flipped under '.implode(', and ', $flippedSections).'.';

        // Zeroing a vacated cell is the one thing this import does that the file
        // did not ask for, so it is said out loud rather than folded into the count.
        $vacated = $zeroed > 0
            ? ' '.$zeroed.' '.Str::plural('amount', $zeroed)
                .' your file moved elsewhere '.($zeroed === 1 ? 'was' : 'were').' set to $0.00.'
            : '';

        return redirect()->route('tracking.index', ['year' => $year])
            ->with('status', 'Imported '.$written.' '.Str::plural('amount', $written).' into '.$year.'.'.$vacated.$flipped);
    }

    /**
     * What sign treatment this request is asking for, under Cash Out/Transfer —
     * null meaning "read the file and decide", which is the whole of the
     * sign-convention rule.
     *
     * Two asymmetries are deliberate. A checkbox that defaults to off and was
     * left off expresses **no intent**, so the file's own convention may answer
     * over it; a box the user *ticked* is an instruction and is never
     * overridden. And only an upload can be undecided — every re-post from the
     * preview carries the flip that produced the grid on screen, so once the
     * user has seen figures, nothing decides for them again.
     *
     * `set_flip` is this section's own banner button. It is read *first* rather
     * than being a second field named `flip_signs`, so which of the two wins is
     * a stated rule and not a consequence of their order in the markup.
     */
    private function requestedFlip(Request $request): ?bool
    {
        return match (true) {
            $request->has('set_flip') => $request->boolean('set_flip'),
            $request->hasFile('file') && ! $request->boolean('flip_signs') => null,
            default => $request->boolean('flip_signs'),
        };
    }

    /**
     * The same decision, independently, for Cash In — see requestedFlip(). The
     * two sections are asked and answered separately because a file can be
     * inverted in one and not the other.
     */
    private function requestedIncomeFlip(Request $request): ?bool
    {
        return match (true) {
            $request->has('set_flip_income') => $request->boolean('set_flip_income'),
            $request->hasFile('file') && ! $request->boolean('flip_income') => null,
            default => $request->boolean('flip_income'),
        };
    }

    /**
     * The user's "this file's name X means my category Y" choices, keyed by the
     * normalized name. Row indices would be the obvious key but are sparse
     * (all-blank rows never reach the preview), so the name is what stays stable
     * across the preview → apply → commit round trips.
     *
     * @return array<string, array{category_id:int, remember:bool}>
     */
    private function mappingsFrom(Request $request): array
    {
        $validated = $request->validate([
            'mappings' => ['array'],
            'mappings.*' => [
                'nullable',
                Rule::exists('categories', 'id')->where('user_id', CurrentUser::id()),
            ],
            'once' => ['array'],
        ], [
            // Reachable when a category is deleted between preview and commit.
            'mappings.*.exists' => 'A category used by this import no longer exists — re-upload and map it again.',
        ]);

        $once = $validated['once'] ?? [];
        $mappings = [];

        foreach ($validated['mappings'] ?? [] as $key => $categoryId) {
            // An untouched picker submits '' — that is "still undecided", not a
            // mapping, and must not be stored or remembered.
            if ($categoryId === null || $categoryId === '') {
                continue;
            }

            $mappings[(string) $key] = [
                'category_id' => (int) $categoryId,
                'remember' => empty($once[$key]),
            ];
        }

        return $mappings;
    }

    /**
     * Which vacated cells the user has ticked, as row index → month → true.
     *
     * Read on the preview as well as the commit because both "Apply mappings"
     * and the sign banner re-post the whole form back to the preview, and an
     * unread checkbox comes back unchecked. Row indices can go stale when a new
     * mapping merges a row away; an orphan simply matches no row and is ignored,
     * the same tolerance the import checkboxes already have.
     *
     * @return array<int, array<int, true>>
     */
    private function zeroesFrom(Request $request): array
    {
        $validated = $request->validate([
            'rows' => ['array'],
            'rows.*.zero' => ['array'],
            'rows.*.zero.*' => ['integer', 'between:1,12'],
        ])['rows'] ?? [];

        $zeroes = [];

        foreach ($validated as $row => $decision) {
            foreach ($decision['zero'] ?? [] as $month) {
                $zeroes[(int) $row][(int) $month] = true;
            }
        }

        return $zeroes;
    }

    protected function csvUploadDir(): string
    {
        // A subdirectory of the ledger importer's bucket: same per-user
        // token scoping, but the two flows never see each other's files.
        return 'imports/'.CurrentUser::id().'/tracking';
    }
}
