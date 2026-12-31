<?php

namespace App\Bills;

use App\Enums\BillDateStatus;
use App\Models\Bill;
use App\Models\BillDate;
use App\Support\UserClock;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Carbon;

/**
 * What the reader's bills put in each month of a year, by category, at each
 * bill's own amount (the budget-by-month rule in docs/budget-planner-rules.md).
 */
class BillMonths
{
    /** How far a payment can sit from its due date and still cross a year's edge. */
    private const REACH = 45;

    /**
     * Every date in the year, whatever became of it.
     *
     * @return array<int, array<int, float>> category id => [month => amount]
     */
    public function due(int $year): array
    {
        return $this->months($year, skipped: true);
    }

    /**
     * Without the dates the reader skipped, which nobody is going to pay.
     *
     * @return array<int, array<int, float>> category id => [month => amount]
     */
    public function payable(int $year): array
    {
        return $this->months($year, skipped: false);
    }

    /** @return array<int, array<int, float>> */
    private function months(int $year, bool $skipped): array
    {
        $months = [];

        foreach ($this->bills() as $bill) {
            // A year that was over before the bill was saved keeps its even
            // months: nothing says the bill was being paid then.
            if ($year < min($bill->anchor_on->year, UserClock::day($bill->created_at)->year)) {
                continue;
            }

            foreach ($this->dates($bill, $year, $skipped) as $on) {
                $months[$bill->category_id][$on->month] = ($months[$bill->category_id][$on->month] ?? 0.0) + (float) $bill->amount;
            }
        }

        return $months;
    }

    /**
     * The days in the year this bill falls on. A premium the reader moved, or
     * paid on another day, counts where it went, so one paid in April is not over
     * budget in April and under it in March. A bill with a date in every month
     * stays in its own: rent for February paid on January 31 is February's.
     *
     * @return list<Carbon>
     */
    private function dates(Bill $bill, int $year, bool $skipped): array
    {
        $from = Carbon::create($year)->subDays(self::REACH);
        $to = Carbon::create($year, 12, 31)->addDays(self::REACH);
        // Paused is over for now, so nothing falls due after it.
        if ($bill->isPaused()) {
            $to = $to->min(UserClock::day($bill->paused_at));
        }

        $rows = $bill->dates->keyBy(fn (BillDate $date) => $date->due_on->toDateString());
        $dates = [];

        foreach ($bill->schedule()->between($from, $to) as $day) {
            $row = $rows->get($day->toDateString());
            if ($row?->status === BillDateStatus::Skipped && ! $skipped) {
                continue;
            }

            $on = $bill->frequency->perYear() < 12 ? ($row?->paid_on ?? $row?->moved_to ?? $day) : $day;
            if ($on->year === $year) {
                $dates[] = $on;
            }
        }

        return $dates;
    }

    /** @return Collection<int, Bill> */
    private function bills(): Collection
    {
        return Bill::forUser()->outgoing()->whereNotNull('category_id')->with('dates')->get();
    }
}
