<?php

namespace App\Http\Controllers;

use App\Bills\BillBudget;
use App\Models\Bill;
use App\Models\Budget;
use App\Models\BudgetItem;
use App\Models\Category;
use App\Services\RecurringChargeObserver;
use App\Support\CurrentUser;
use App\Support\Money;
use App\Support\RecurringCharge;
use App\Support\UserClock;
use App\Support\YearParam;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Carbon;

/**
 * What the itemize popup is offered: this line's bills and paychecks, then the
 * repeating charges its ledger shows that no bill stands for, each as a
 * ready-made item.
 *
 * Seeds only, never a write — the retirement.spend.estimate shape. The popup
 * shows them unticked-or-ticked, the reader chooses, and the write is the
 * ordinary item endpoint (BudgetItemController::storeMany). With Accounts off the
 * observer reads nothing, and it exists only for a reader with bills.
 */
class BudgetItemSuggestionController extends Controller
{
    public function index(RecurringChargeObserver $observer, BillBudget $bills, int $year, Category $category): JsonResponse
    {
        abort_unless($category->user_id === CurrentUser::id(), 404);
        abort_if($year < YearParam::MIN || $year > YearParam::max(), 404);

        abort_unless(CurrentUser::accountsEnabled() || Bill::forUser()->exists(), 404);

        $asOf = RecurringChargeObserver::asOfFor($year);
        // A year already over is itemized from what its ledger saw.
        $over = $year < UserClock::today()->year;
        // A bill stands for its own charges, and says more: what it comes to now.
        $charges = array_filter($observer->forCategory($category, $asOf), fn (RecurringCharge $charge) => $over || ! $bills->covers($charge));

        $budget = Budget::query()
            ->where('category_id', $category->id)->where('year', $year)
            ->with('items')->first();

        $taken = $budget?->items
            ->map(fn (BudgetItem $item) => mb_strtolower(trim($item->name)))->all() ?? [];
        $itemized = (float) ($budget?->items->sum('amount') ?? 0);

        $offered = 0.0;
        $linked = $budget?->items->pluck('bill_id')->filter()->all() ?? [];
        $fromBills = $over ? [] : $bills->offers($category->id)
            ->reject(fn (array $offer) => in_array($offer['bill']->id, $linked, true))
            ->map(function (array $offer) use ($budget, &$offered) {
                $name = $offer['bill']->name;
                $listed = $budget?->items->first(fn (BudgetItem $item) => $item->bill_id === null
                    && mb_strtolower(trim($item->name)) === mb_strtolower($name));
                if ($listed === null) {
                    $offered += $offer['amount'];
                }

                return [
                    'name' => $name,
                    'amount' => Money::plain($offer['amount']),
                    'sentence' => 'From your bills: '.$offer['sentence'].'.'.($listed === null ? '' : ' Already an item. Choosing it links the two.'),
                    'note' => null,
                    'bill_id' => $offer['bill']->id,
                    // What choosing it takes the place of.
                    'replaces' => $listed === null ? '0.00' : Money::plain($listed->amount),
                    'lapsed' => false,
                    'already_itemized' => $listed !== null,
                ];
            })->all();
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
        }, array_values($charges));
        $rows = [...$fromBills, ...$rows];

        return response()->json([
            'available' => $rows !== [],
            // Null-with-a-reason, never an empty list left to explain itself.
            'reason' => $rows === []
                ? (CurrentUser::accountsEnabled()
                    ? 'No repeating charges found in this line\'s ledger since '.$this->windowStart($asOf).'.'
                    : 'None of your bills are on this line.')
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
