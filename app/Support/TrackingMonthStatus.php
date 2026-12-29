<?php

namespace App\Support;

use Illuminate\Support\Carbon;

/**
 * Which months of a worksheet year the reports count, and why the rest are left
 * out. The rule is BudgetSummaryService::trackedMonths()'s: a month counts once
 * it has begun and holds any entry, an explicit 0 included. A gap between two
 * tracked months is left out like any other empty month, because nobody has said
 * nothing was spent in it.
 *
 * Built from the figures the page already loaded, so drawing it costs no query.
 */
final class TrackingMonthStatus
{
    private function __construct(
        public readonly int $month,
        public readonly bool $started,
        public readonly bool $counted,
        /** Why the month is left out: the title while it is not counted. */
        public readonly string $uncountedTitle,
        /** The title while it is counted: only the month in progress has one. */
        public readonly string $countedTitle,
        public readonly bool $current,
    ) {}

    /**
     * @param  list<int>  $filled  the months that hold an entry
     * @return array<int, self> month => status, for 1 to 12
     */
    public static function forYear(int $year, array $filled, ?Carbon $today = null): array
    {
        $today ??= UserClock::today();
        $statuses = [];

        foreach (MonthParam::all() as $month) {
            $name = MonthParam::label($month);
            $started = $year < $today->year || ($year === $today->year && $month <= $today->month);
            $current = $year === $today->year && $month === $today->month;

            $statuses[$month] = new self(
                month: $month,
                started: $started,
                counted: $started && in_array($month, $filled, true),
                uncountedTitle: $started
                    ? "Nothing entered for {$name}, so the reports leave it out. If nothing happened, enter 0 in any category to count it."
                    : "{$name} {$year} has not started, so the reports leave it out.",
                countedTitle: $current ? "{$name} is still in progress and counts as a full month in averages." : '',
                current: $current,
            );
        }

        return $statuses;
    }

    public function title(): string
    {
        return $this->counted ? $this->countedTitle : $this->uncountedTitle;
    }
}
