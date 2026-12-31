<?php

namespace App\Http\Controllers;

use App\Models\Budget;
use App\Models\BudgetItem;
use App\Models\Category;
use App\Services\BudgetSummaryService;
use App\Support\BudgetPayload;
use App\Support\CurrentUser;
use App\Support\NumericInput;
use App\Support\YearParam;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Sub-items under a budget entry (the never-wired legacy BudgetDetail
 * feature). Auto-rollup rule: a budget with items has a derived amount,
 * recalculated in the same transaction as every item mutation.
 */
class BudgetItemController extends Controller
{
    public function index(int $year, Category $category): JsonResponse
    {
        $this->authorizeCategory($category, $year);

        $budget = Budget::query()
            ->where('category_id', $category->id)->where('year', $year)
            ->with(['items.bill.lines', 'items.bill.dates', 'items.budget'])->first();

        return response()->json([
            'items' => $budget?->items->map(fn (BudgetItem $i) => BudgetPayload::item($i))->values() ?? [],
        ]);
    }

    /**
     * The amount is optional so the itemize popup's draft row can commit the
     * moment it has a name — the user then types the amount into a row that
     * already exists, instead of losing the name by navigating away.
     */
    public function store(Request $request, BudgetSummaryService $summary, int $year, Category $category): JsonResponse
    {
        $this->authorizeCategory($category, $year);
        $request->merge(NumericInput::sanitizeFields($request->all(), ['amount']));

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:60'],
            'amount' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:999999999'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);
        $validated['amount'] ??= 0;

        $budget = DB::transaction(function () use ($category, $year, $validated) {
            $budget = Budget::query()->firstOrCreate(
                ['category_id' => $category->id, 'year' => $year],
                ['amount' => 0],
            );

            $budget->items()->create($validated + [
                'sort_order' => ((int) $budget->items()->max('sort_order')) + 1,
            ]);
            $budget->syncAmountFromItems();

            return $budget;
        });

        return $this->budgetPayload($budget, $summary, 201);
    }

    /**
     * Several items in one write — what the itemize popup's "Suggest from
     * ledger" posts.
     *
     * It exists for the remainder. Saving items one at a time re-derives the
     * budget's amount after the first, so the figure the rest were being
     * broken out *of* is gone by the second: accept $900 of charges on a
     * $1,500 line that way and the line is now $900. Posted together, with the
     * "Everything else" item among them, the rollup runs once over a set that
     * still adds up to what the line was.
     *
     * Not behind `accounts-enabled`: these are ordinary items by the time they
     * arrive, and nothing here reads the ledger.
     */
    public function storeMany(Request $request, BudgetSummaryService $summary, int $year, Category $category): JsonResponse
    {
        $this->authorizeCategory($category, $year);

        $items = $request->input('items');
        if (is_array($items)) {
            $request->merge(['items' => array_map(
                fn ($item) => is_array($item) ? NumericInput::sanitizeFields($item, ['amount']) : $item,
                $items,
            )]);
        }

        $validated = $request->validate([
            'items' => ['required', 'array', 'min:1', 'max:25'],
            'items.*.name' => ['required', 'string', 'max:60'],
            'items.*.amount' => ['required', 'numeric', 'min:0', 'max:999999999'],
            'items.*.note' => ['nullable', 'string', 'max:255'],
            'items.*.bill_id' => ['nullable', 'integer', Rule::exists('bills', 'id')->where('user_id', CurrentUser::id())],
        ]);

        $budget = DB::transaction(function () use ($category, $year, $validated) {
            $budget = Budget::query()->firstOrCreate(
                ['category_id' => $category->id, 'year' => $year],
                ['amount' => 0],
            );

            $order = (int) $budget->items()->max('sort_order');
            foreach ($validated['items'] as $item) {
                $billId = $item['bill_id'] ?? null;
                // A bill the line already lists, linked or only by name, takes
                // over that item rather than being counted twice.
                $listed = $billId === null ? null : $budget->items()->orderBy('id')->get()
                    ->first(fn (BudgetItem $each) => $each->bill_id === (int) $billId
                        || ($each->bill_id === null && mb_strtolower(trim($each->name)) === mb_strtolower(trim($item['name']))));

                if ($listed !== null) {
                    $listed->update(['amount' => $item['amount'], 'bill_id' => $billId]);

                    continue;
                }

                $budget->items()->create([
                    'name' => $item['name'],
                    'amount' => $item['amount'],
                    'note' => $item['note'] ?? null,
                    'bill_id' => $billId,
                    'sort_order' => ++$order,
                ]);
            }
            $budget->syncAmountFromItems();

            return $budget;
        });

        return $this->budgetPayload($budget, $summary, 201);
    }

    public function update(Request $request, BudgetSummaryService $summary, BudgetItem $item): JsonResponse
    {
        $budget = $this->authorizeItem($item);
        $request->merge(NumericInput::sanitizeFields($request->all(), ['amount']));

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:60'],
            'amount' => ['required', 'numeric', 'min:0', 'max:999999999'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        DB::transaction(function () use ($item, $budget, $validated) {
            $item->update($validated);
            $budget->syncAmountFromItems();
        });

        return $this->budgetPayload($budget, $summary);
    }

    public function destroy(BudgetSummaryService $summary, BudgetItem $item): JsonResponse
    {
        $budget = $this->authorizeItem($item);

        DB::transaction(function () use ($item, $budget) {
            $item->delete();
            // Deleting the last item leaves the amount at the final rollup
            // value and unlocks direct editing
            $budget->syncAmountFromItems();
        });

        return $this->budgetPayload($budget, $summary);
    }

    /**
     * "Remove itemization": drop every item at once and hand the entry back to
     * direct editing. The amount is left at the final rollup value, matching
     * what deleting the items one at a time would leave behind.
     */
    public function destroyAll(BudgetSummaryService $summary, int $year, Category $category): JsonResponse
    {
        $this->authorizeCategory($category, $year);

        $budget = Budget::query()
            ->where('category_id', $category->id)->where('year', $year)->firstOrFail();

        $budget->items()->delete();

        return $this->budgetPayload($budget, $summary);
    }

    private function authorizeCategory(Category $category, int $year): void
    {
        abort_unless($category->user_id === CurrentUser::id(), 404);
        abort_if($year < YearParam::MIN || $year > YearParam::max(), 404);
    }

    private function authorizeItem(BudgetItem $item): Budget
    {
        $budget = $item->budget;
        abort_unless($budget && $budget->user_id === CurrentUser::id(), 404);

        return $budget;
    }

    private function budgetPayload(Budget $budget, BudgetSummaryService $summary, int $status = 200): JsonResponse
    {
        return response()->json(BudgetPayload::make($budget, $summary), $status);
    }
}
