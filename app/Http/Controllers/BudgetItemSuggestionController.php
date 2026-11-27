<?php

namespace App\Http\Controllers;

use App\Models\Budget;
use App\Models\BudgetItem;
use App\Models\Category;
use App\Services\RecurringChargeObserver;
use App\Support\CurrentUser;
use App\Support\Money;
use App\Support\RecurringCharge;
use App\Support\YearParam;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;

/**
 * What the ledger offers the itemize popup: the repeating charges found in a
 * budget line, each as a ready-made item.
 *
 * Seeds only, never a write — the retirement.spend.estimate shape. The popup
 * shows them unticked-or-ticked, the reader chooses, and the write is the
 * ordinary item endpoint (BudgetItemController::storeMany). Behind
 * `accounts-enabled` because it reads the ledger.
 */
class BudgetItemSuggestionController extends Controller
{
    public function index(RecurringChargeObserver $observer, int $year, Category $category): JsonResponse
    {
        abort_unless($category->user_id === CurrentUser::id(), 404);
        abort_if($year < YearParam::MIN || $year > YearParam::max(), 404);

        $asOf = RecurringChargeObserver::asOfFor($year);
        $charges = $observer->forCategory($category, $asOf);

        $budget = Budget::query()
            ->where('category_id', $category->id)->where('year', $year)
            ->with('items')->first();

        $taken = $budget?->items
            ->map(fn (BudgetItem $item) => mb_strtolower(trim($item->name)))->all() ?? [];
        $itemized = (float) ($budget?->items->sum('amount') ?? 0);

        $offered = 0.0;
        $rows = array_map(function (RecurringCharge $charge) use ($taken, &$offered) {
            $already = in_array(mb_strtolower($charge->name), $taken, true);

            // What arrives ticked is what the remainder is measured against:
            // a charge still running that the line does not already list.
            if (! $already && ! $charge->lapsed) {
                $offered += $charge->annual();
            }

            return $charge->toArray() + [
                // The item's note keeps the source sentence, so a year from
                // now the line still says where its figure came from.
                'note' => 'From the ledger: '.$charge->sentence(),
                'already_itemized' => $already,
            ];
        }, $charges);

        return response()->json([
            'available' => $rows !== [],
            // Null-with-a-reason, never an empty list left to explain itself.
            'reason' => $rows === []
                ? 'No repeating charges found in this line\'s ledger since '.$this->windowStart($asOf).'.'
                : null,
            'charges' => $rows,
            // What is left of the line's figure once what is already itemized
            // and what is being offered are taken out — the "Everything else"
            // item, which is what keeps itemizing from changing the budget.
            'remainder' => Money::plain(max(0.0, round((float) ($budget?->amount ?? 0) - $itemized - $offered, 2))),
        ]);
    }

    private function windowStart(Carbon $asOf): string
    {
        return $asOf->copy()
            ->subMonthsNoOverflow((int) config('finuoso.recurring_charges.window_months'))
            ->format('M Y');
    }
}
