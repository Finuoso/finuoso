<?php

namespace App\Services;

use App\Enums\CashFlow;
use App\Models\HealthComparison;
use App\Models\TrackingEntry;
use App\Support\CategoryMatcher;
use App\Support\Data\CategorySynonyms;
use App\Support\UserClock;

/**
 * What the household actually spent on health in the years before a
 * comparison's plan year, read off the tracking worksheet — the care tab's
 * reality check beside an estimate made from scratch.
 *
 * **It fills nothing in.** What a worksheet records is what was paid under the
 * plan held then: copays and coinsurance, not billed costs, and not the counts
 * the estimate is made of. No honest arithmetic turns one into the other, so
 * the figures sit beside the estimate as a check and never seed it.
 *
 * Which categories count is decided by meaning, not by a picker: an expense
 * category whose own name or whose group means healthcare or pharmacy
 * (CategorySynonyms, the concept tier the CSV importers already trust). The
 * default category set's Health group qualifies, and so does a renamed
 * "Medical" or "Healthcare". A category whose name says insurance is reported
 * as premiums, apart from care, since it compares with premiums and not with
 * anything the household paid for a visit.
 */
class HealthTrackedSpendReader
{
    private const CONCEPTS = ['healthcare', 'pharmacy'];

    /**
     * @return list<array{year: int, months: int, care: float, premiums: float, rows: list<array{name: string, amount: float, premiums: bool}>}>
     *                                                                                                                                           the two years before the plan year that have any tracked health spending, newest first
     */
    public function for(HealthComparison $comparison): array
    {
        $years = array_filter(
            [$comparison->plan_year - 1, $comparison->plan_year - 2],
            fn (int $year) => $year <= UserClock::today()->year,
        );
        if ($years === []) {
            return [];
        }

        $rows = TrackingEntry::forUser()
            ->join('categories', 'categories.id', '=', 'tracking_entries.category_id')
            ->where('categories.cash_flow', CashFlow::Expense)
            ->whereIn('tracking_entries.year', $years)
            ->groupBy('tracking_entries.year', 'categories.id', 'categories.name', 'categories.group_name')
            ->selectRaw('tracking_entries.year as year, categories.name as name, categories.group_name as group_name, SUM(tracking_entries.amount) as total')
            ->get()
            ->filter(fn ($row) => $this->isHealth((string) $row->name, (string) $row->group_name));

        $months = TrackingEntry::forUser()
            ->whereIn('year', $years)
            ->groupBy('year')
            ->selectRaw('year, COUNT(DISTINCT month) as months')
            ->pluck('months', 'year');

        $out = [];
        foreach ($years as $year) {
            $lines = $rows->where('year', $year)
                ->map(fn ($row) => [
                    'name' => (string) $row->name,
                    'amount' => round((float) $row->total, 2),
                    'premiums' => str_contains(CategoryMatcher::normalize((string) $row->name), 'insurance'),
                ])
                ->filter(fn (array $line) => abs($line['amount']) >= 0.005)
                ->sortByDesc('amount')
                ->values()
                ->all();

            if ($lines === []) {
                continue;
            }

            $out[] = [
                'year' => (int) $year,
                'months' => (int) ($months[$year] ?? 0),
                'care' => round(array_sum(array_column(array_filter($lines, fn ($l) => ! $l['premiums']), 'amount')), 2),
                'premiums' => round(array_sum(array_column(array_filter($lines, fn ($l) => $l['premiums']), 'amount')), 2),
                'rows' => $lines,
            ];
        }

        return $out;
    }

    private function isHealth(string $name, string $group): bool
    {
        foreach ([$name, $group] as $label) {
            if (in_array(CategorySynonyms::conceptFor(CategoryMatcher::normalize($label)), self::CONCEPTS, true)) {
                return true;
            }
        }

        return false;
    }
}
