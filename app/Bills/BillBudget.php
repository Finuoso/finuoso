<?php

namespace App\Bills;

use App\Models\Bill;
use App\Models\BillLine;
use App\Models\BudgetItem;
use App\Support\MerchantNormalizer;
use App\Support\RecurringCharge;
use App\Support\UserClock;
use Illuminate\Support\Collection;
use Illuminate\Support\Number;

/**
 * What bills and paychecks come to on a budget line. **Offered, never applied**:
 * a changed price moves nothing until the reader takes the new figure (the
 * bill-item rule in docs/bills-rules.md).
 */
class BillBudget
{
    /** @var Collection<int, Bill>|null */
    private ?Collection $running = null;

    /**
     * A year of this bill on one line, or null when it has nothing there. For a
     * paycheck it is the lines filed there: gross pay on one budget line, each
     * deduction on its own.
     */
    public static function yearly(Bill $bill, int $categoryId): ?float
    {
        $each = self::each($bill, $categoryId);

        return $each === null ? null : round($each * $bill->frequency->perYear(), 2);
    }

    /** One date's worth of it. */
    private static function each(Bill $bill, int $categoryId): ?float
    {
        if (! $bill->isPaycheck()) {
            return (int) $bill->category_id === $categoryId ? (float) $bill->amount : null;
        }

        $lines = $bill->lines->filter(fn (BillLine $line) => (int) $line->category_id === $categoryId);

        return $lines->isEmpty() ? null : round(abs((float) $lines->sum('amount')), 2);
    }

    /**
     * What this line's running bills would be as items.
     *
     * @return Collection<int, array{bill: Bill, amount: float, sentence: string}>
     */
    public function offers(int $categoryId): Collection
    {
        return $this->running()
            ->map(fn (Bill $bill) => ['bill' => $bill, 'amount' => self::yearly($bill, $categoryId), 'each' => self::each($bill, $categoryId)])
            ->filter(fn (array $row) => $row['amount'] !== null && $row['amount'] > 0)
            ->map(fn (array $row) => [
                'bill' => $row['bill'],
                'amount' => $row['amount'],
                'sentence' => ($row['bill']->amount_varies ? 'About ' : '').Number::currency($row['each']).' '.$row['bill']->frequency->label(),
            ])
            ->sortByDesc('amount')->values();
    }

    /** Whether one of the reader's bills already stands for this repeating charge. */
    public function covers(RecurringCharge $charge): bool
    {
        $merchants = $this->running()->map(fn (Bill $bill) => $bill->merchant())->filter()->all();

        return array_intersect(MerchantNormalizer::candidates($charge->name), $merchants) !== [];
    }

    /**
     * What an item's bill comes to now, where that is not what the item says.
     * Null for a year already over: its budget is what was planned then.
     */
    public static function newFigure(BudgetItem $item): ?float
    {
        $bill = $item->bill;
        if ($bill === null || $bill->isPaused() || $bill->hasEnded() || $item->budget->year < UserClock::today()->year) {
            return null;
        }

        $yearly = self::yearly($bill, (int) $item->budget->category_id);

        return $yearly === null || abs($yearly - (float) $item->amount) < 0.01 ? null : $yearly;
    }

    /** @return Collection<int, Bill> */
    private function running(): Collection
    {
        return $this->running ??= Bill::forUser()->whereNull('paused_at')->with(['lines', 'dates'])->orderBy('name')->get()
            ->reject(fn (Bill $bill) => $bill->hasEnded())->values()->toBase();
    }
}
