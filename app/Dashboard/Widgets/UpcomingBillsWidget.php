<?php

namespace App\Dashboard\Widgets;

use App\Dashboard\WidgetType;
use App\Models\Bill;
use App\Models\DashboardWidget;
use App\Support\UserClock;

class UpcomingBillsWidget extends WidgetType
{
    /** How far ahead the card looks. */
    private const DAYS = 30;

    public function key(): string
    {
        return 'upcoming-bills';
    }

    public function label(): string
    {
        return 'Upcoming Bills';
    }

    public function description(): string
    {
        return 'What is due in the next 30 days, and your next payday.';
    }

    /**
     * One line a bill, at its next date: a weekly one would fill the card. A
     * payday is never added to the bills (the paycheck rule in docs/bills-rules.md).
     */
    public function data(DashboardWidget $widget): array
    {
        $today = UserClock::today();
        $until = $today->copy()->addDays(self::DAYS);

        $rows = Bill::forUser()->whereNull('paused_at')->with('dates')->get()
            ->map(fn (Bill $bill) => ['bill' => $bill, 'due' => $bill->agenda($today)->current()])
            ->filter(fn (array $row) => $row['due'] !== null)
            ->sortBy(fn (array $row) => $row['due']->on->toDateString())->values();
        [$paydays, $bills] = $rows->partition(fn (array $row) => $row['bill']->isPaycheck());

        return [
            'any' => $rows->isNotEmpty(),
            'bills' => $bills->filter(fn (array $row) => $row['due']->on->lessThanOrEqualTo($until))->values(),
            'payday' => $paydays->first(fn (array $row) => $row['due']->on->greaterThanOrEqualTo($today)),
            'today' => $today,
        ];
    }
}
