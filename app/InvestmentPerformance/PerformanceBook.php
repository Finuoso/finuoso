<?php

namespace App\InvestmentPerformance;

use App\Models\PerformanceAccount;
use App\Models\PerformanceMonth;
use Illuminate\Support\Collection;

/**
 * Everything one year's pages read, loaded once (the one-loader rule in
 * docs/investment-performance-rules.md). Each account's months are loaded for
 * every year, not just the one on screen, because January's starting balance is
 * usually December's ending one (the carried-balance rule).
 */
final class PerformanceBook
{
    /**
     * @param  Collection<int, PerformanceAccount>  $accounts  invested accounts shown this year
     * @param  Collection<int, PerformanceAccount>  $benchmarks  benchmarks shown this year
     * @param  array<int, list<MonthResult>>  $resolved  account id => every month, resolved
     * @param  array<int, YearResult>  $results  account id => this year
     * @param  array<int, array{years: array<int, float|null>, overall: float|null}>  $histories  account id => every year
     * @param  list<int>  $years  every year any account has a month in
     */
    private function __construct(
        public readonly int $year,
        public readonly Collection $accounts,
        public readonly Collection $benchmarks,
        public readonly array $resolved,
        public readonly array $results,
        public readonly array $histories,
        public readonly YearResult $combined,
        public readonly array $combinedHistory,
        public readonly array $years,
    ) {}

    public static function load(int $year, ?PerformanceCalculator $calculator = null): self
    {
        $calculator ??= new PerformanceCalculator;

        $shown = PerformanceAccount::forUser()->shownIn($year)
            ->orderBy('sort_order')->orderBy('name')->get();

        $months = PerformanceMonth::forUser()
            ->whereIn('performance_account_id', $shown->pluck('id'))
            ->get()
            ->groupBy('performance_account_id');

        $resolved = [];
        $results = [];
        $histories = [];
        foreach ($shown as $account) {
            $resolved[$account->id] = $calculator->resolve(
                ($months[$account->id] ?? collect())->map(fn (PerformanceMonth $m) => self::row($m))
            );
            $results[$account->id] = $calculator->year($resolved[$account->id], $year);
            $histories[$account->id] = $calculator->history($resolved[$account->id]);
        }

        $invested = $shown->reject->is_benchmark->values();
        $combined = $calculator->combine(array_map(fn (PerformanceAccount $a) => $resolved[$a->id], $invested->all()));

        $years = PerformanceMonth::forUser()->distinct()->orderBy('year')->pluck('year')->map(fn ($y) => (int) $y)->all();

        return new self(
            year: $year,
            accounts: $invested,
            benchmarks: $shown->filter->is_benchmark->values(),
            resolved: $resolved,
            results: $results,
            histories: $histories,
            combined: $calculator->year($combined, $year),
            combinedHistory: $calculator->history($combined),
            years: $years,
        );
    }

    /** @return array{year: int, month: int, start: float|null, contributions: float, fees: float, withdrawals: float, end: float|null} */
    public static function row(PerformanceMonth $month): array
    {
        return [
            'year' => $month->year,
            'month' => $month->month,
            'start' => $month->starting_balance === null ? null : (float) $month->starting_balance,
            'contributions' => (float) $month->contributions,
            'fees' => (float) $month->fees,
            'withdrawals' => (float) $month->withdrawals,
            'end' => $month->ending_balance === null ? null : (float) $month->ending_balance,
        ];
    }

    /** The benchmark every account is compared with: the first one in order, or null. */
    public function benchmark(): ?PerformanceAccount
    {
        return $this->benchmarks->first();
    }

    /** An account's chained return for the year less the benchmark's, in fraction terms, or null. */
    public function versusBenchmark(PerformanceAccount $account): ?float
    {
        $benchmark = $this->benchmark();
        $mine = $this->results[$account->id]->timeWeighted ?? null;
        $theirs = $benchmark ? ($this->results[$benchmark->id]->timeWeighted ?? null) : null;

        return $mine === null || $theirs === null ? null : $mine - $theirs;
    }

    /** Years to offer in the header: every year with data, the one on screen, and this one. */
    public function navYears(int $current): array
    {
        $years = array_unique([...$this->years, $this->year, $current]);
        sort($years);

        return array_values(array_reverse($years));
    }

    public function isEmpty(): bool
    {
        return $this->accounts->isEmpty() && $this->benchmarks->isEmpty();
    }
}
