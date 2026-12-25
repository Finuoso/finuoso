<?php

namespace App\InvestmentPerformance;

/**
 * The one place the investment performance arithmetic lives (the one-engine
 * rule in docs/investment-performance-rules.md). Query-free: it takes plain
 * month rows and returns value objects, so every page, the seeder and the unit
 * tests read the same figures.
 *
 * A month's return is
 *
 *     (ending + withdrawals) ÷ (starting + contributions) − 1
 *
 * which treats money paid in as arriving at the start of the month and money
 * taken out as leaving at its end, the convention the spreadsheets this tool
 * replaced used. Fees are not in the formula: a statement's ending balance is
 * already net of them, and subtracting them again would count them twice.
 */
final class PerformanceCalculator
{
    /**
     * Resolve every month of one account, oldest first.
     *
     * A month without a typed starting balance starts from what the month before
     * it carried (MonthResult::carried()), and an account's very first month
     * starts at zero (a new account is funded by its contributions).
     *
     * @param  iterable<array{year: int, month: int, start: float|null, contributions: float, fees: float, withdrawals: float, end: float|null}>  $rows
     * @return list<MonthResult>
     */
    public function resolve(iterable $rows): array
    {
        $sorted = [];
        foreach ($rows as $row) {
            $sorted[] = $row;
        }
        usort($sorted, fn (array $a, array $b) => [$a['year'], $a['month']] <=> [$b['year'], $b['month']]);

        $carried = 0.0;
        $results = [];
        foreach ($sorted as $row) {
            $typed = $row['start'] !== null;
            $start = $typed ? (float) $row['start'] : $carried;
            $results[] = $result = $this->month(
                (int) $row['year'], (int) $row['month'], $start, $typed,
                (float) $row['contributions'], (float) $row['fees'], (float) $row['withdrawals'],
                $row['end'] === null ? null : (float) $row['end'],
            );
            $carried = $result->carried();
        }

        return $results;
    }

    /** @param  list<MonthResult>  $resolved */
    public function year(array $resolved, int $year): YearResult
    {
        $months = [];
        foreach ($resolved as $result) {
            if ($result->year === $year) {
                $months[$result->month] = $result;
            }
        }
        ksort($months);

        $covered = $this->covered($months);
        $start = $covered === [] ? null : $covered[0]->start;
        $end = $covered === [] ? null : $covered[count($covered) - 1]->end;
        $contributions = $this->sum($months, 'contributions');
        $fees = $this->sum($months, 'fees');
        $withdrawals = $this->sum($months, 'withdrawals');

        $cumulative = [];
        $growth = null;
        foreach (range(1, 12) as $number) {
            $r = isset($months[$number]) ? $months[$number]->return : null;
            if ($r !== null) {
                $growth = ($growth ?? 1.0) * (1 + $r);
            }
            $cumulative[$number] = $r === null ? null : $growth - 1;
        }

        $gains = array_filter(array_map(fn (MonthResult $m) => $m->gain, $months), fn ($g) => $g !== null);

        return new YearResult(
            year: $year,
            months: $months,
            start: $start,
            contributions: $contributions,
            fees: $fees,
            withdrawals: $withdrawals,
            end: $end,
            gain: $gains === [] ? null : round(array_sum($gains), 2),
            timeWeighted: $growth === null ? null : $growth - 1,
            onTotals: $start === null ? null
                : self::periodReturn($start, $this->sum($covered, 'contributions'), $this->sum($covered, 'withdrawals'), $end),
            cumulative: $cumulative,
        );
    }

    /**
     * The months between a year's opening balance and its last ending one, which
     * is what its start, its end and its one-step return are read from. Months
     * after the last ending balance are left out: money moved in them is in
     * neither balance. Skipped months before the first one are kept as far back
     * as their money was carried into it, which a typed start cuts off.
     *
     * @param  array<int, MonthResult>  $months  month number => result, in order
     * @return list<MonthResult>
     */
    private function covered(array $months): array
    {
        $months = array_values($months);
        $ended = array_keys(array_filter($months, fn (MonthResult $m) => $m->end !== null));
        if ($ended === []) {
            return [];
        }

        $from = $ended[0];
        while ($from > 0 && ! $months[$from]->startTyped) {
            $from--;
        }

        return array_slice($months, $from, $ended[count($ended) - 1] - $from + 1);
    }

    /**
     * Every year's chained return, and the chain across all of them.
     *
     * @param  list<MonthResult>  $resolved
     * @return array{years: array<int, float|null>, overall: float|null}
     */
    public function history(array $resolved): array
    {
        $years = [];
        $overall = null;
        foreach ($resolved as $result) {
            $years[$result->year] ??= null;
            if ($result->return === null) {
                continue;
            }
            $years[$result->year] = (($years[$result->year] ?? 0.0) + 1) * (1 + $result->return) - 1;
            $overall = ($overall ?? 1.0) * (1 + $result->return);
        }
        ksort($years);

        return ['years' => $years, 'overall' => $overall === null ? null : $overall - 1];
    }

    /**
     * Several accounts read as one: each calendar month's resolved figures are
     * summed across the accounts that have it, and the sum is treated as one
     * account. A month in which any account that has a row lacks its ending
     * balance is left out, because a total missing one balance is not a total.
     *
     * @param  list<list<MonthResult>>  $accounts  each account's resolved months
     * @return list<MonthResult>
     */
    public function combine(array $accounts): array
    {
        $byMonth = [];
        foreach ($accounts as $months) {
            foreach ($months as $m) {
                $byMonth[$m->key()][] = $m;
            }
        }
        ksort($byMonth);

        $combined = [];
        foreach ($byMonth as $parts) {
            if (array_filter($parts, fn (MonthResult $m) => $m->end === null) !== []) {
                continue;
            }
            $combined[] = $this->month(
                $parts[0]->year, $parts[0]->month,
                array_sum(array_map(fn (MonthResult $m) => $m->start, $parts)), true,
                array_sum(array_map(fn (MonthResult $m) => $m->contributions, $parts)),
                array_sum(array_map(fn (MonthResult $m) => $m->fees, $parts)),
                array_sum(array_map(fn (MonthResult $m) => $m->withdrawals, $parts)),
                array_sum(array_map(fn (MonthResult $m) => (float) $m->end, $parts)),
            );
        }

        return $combined;
    }

    /** The period return, as a fraction, or null when nothing was invested or the period has no end. */
    public static function periodReturn(float $start, float $contributions, float $withdrawals, ?float $end): ?float
    {
        $invested = $start + $contributions;
        if ($end === null || $invested <= 0.0) {
            return null;
        }

        return ($end + $withdrawals) / $invested - 1;
    }

    private function month(int $year, int $month, float $start, bool $typed, float $contributions, float $fees, float $withdrawals, ?float $end): MonthResult
    {
        return new MonthResult(
            year: $year,
            month: $month,
            start: round($start, 2),
            startTyped: $typed,
            contributions: round($contributions, 2),
            fees: round($fees, 2),
            withdrawals: round($withdrawals, 2),
            end: $end === null ? null : round($end, 2),
            gain: $end === null ? null : round($end - $start - $contributions + $withdrawals, 2),
            return: self::periodReturn($start, $contributions, $withdrawals, $end),
        );
    }

    /** @param  array<int, MonthResult>  $months */
    private function sum(array $months, string $field): float
    {
        return round(array_sum(array_map(fn (MonthResult $m) => $m->{$field}, $months)), 2);
    }
}
