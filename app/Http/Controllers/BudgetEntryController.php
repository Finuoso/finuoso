<?php

namespace App\Http\Controllers;

use App\Models\Budget;
use App\Models\Category;
use App\Services\BudgetSummaryService;
use App\Support\BudgetPayload;
use App\Support\CurrentUser;
use App\Support\NumericInput;
use App\Support\YearParam;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Ports legacy/api/insert.php: upsert a category's budget amount for a
 * year and hand back the recalculated totals the page needs to update.
 *
 * Amount and note are independently writable — the planner edits the amount
 * inline in the row and the note from its own popup, so a request carries
 * whichever one changed. The "itemized amounts are derived" guard therefore
 * has to apply only when an amount is actually being written; a note must
 * stay editable on an itemized entry.
 */
class BudgetEntryController extends Controller
{
    public function update(
        Request $request,
        BudgetSummaryService $summary,
        int $year,
        Category $category,
    ): JsonResponse {
        abort_unless($category->user_id === CurrentUser::id(), 404);
        abort_if($year < YearParam::MIN || $year > YearParam::max(), 404);

        $request->merge(NumericInput::sanitizeFields($request->all(), ['amount']));

        $validated = $request->validate([
            'amount' => ['sometimes', 'required', 'numeric', 'min:0', 'max:999999999'],
            'note' => ['sometimes', 'nullable', 'string', 'max:255'],
        ]);

        $existing = Budget::query()
            ->where('category_id', $category->id)->where('year', $year)->first();

        if (array_key_exists('amount', $validated)) {
            abort_if(
                $existing?->isItemized(), 422,
                'Amount is calculated from items; edit the items instead.',
            );
        }

        // A note on a not-yet-budgeted category creates the row at $0 — the same
        // placeholder every other create path writes.
        $budget = Budget::query()->updateOrCreate(
            ['category_id' => $category->id, 'year' => $year],
            $validated + ['amount' => $existing?->amount ?? 0],
        );

        return response()->json(BudgetPayload::make($budget, $summary));
    }
}
