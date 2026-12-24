<?php

namespace App\Portfolio;

/**
 * The one place the portfolio arithmetic lives (the one-engine rule in
 * docs/portfolio-rules.md). Query-free: it takes plain holding rows and
 * returns value objects, so the pages and the unit tests read the same figures.
 *
 * A holding is worth trading when it has drifted **more than** the account's
 * threshold from its target, in percentage points of the whole account. The
 * trade brings it back to target exactly:
 *
 *     amount = (target − actual) × account total      shares = amount ÷ price
 *
 * A holding with a target of zero is on the sell list and is always shown as
 * sold in full, whatever the threshold (the sell-list rule).
 */
final class RebalanceCalculator
{
    /**
     * @param  iterable<array{id?: int|string|null, sleeve: string, asset_class: string, symbol: string|null, name: string, shares: float, price: float, cost_per_share: float|null, target_pct: float}>  $holdings
     * @param  float  $thresholdPct  percentage points, e.g. 2.0
     */
    public function account(iterable $holdings, float $cash, float $thresholdPct): AccountRebalance
    {
        $rows = [];
        foreach ($holdings as $row) {
            $rows[] = $row + ['value' => round((float) $row['shares'] * (float) $row['price'], 2)];
        }

        $invested = round(array_sum(array_column($rows, 'value')), 2);
        $total = round($invested + $cash, 2);
        $threshold = $thresholdPct / 100;

        $lines = [];
        $sleeves = [];
        $buys = 0.0;
        $sells = 0.0;
        $targets = 0.0;
        $stocks = 0.0;
        foreach ($rows as $row) {
            $value = $row['value'];
            $price = (float) $row['price'];
            $target = (float) $row['target_pct'] / 100;
            $actual = $total > 0 ? $value / $total : 0.0;
            $drift = $target - $actual;
            $selling = $target <= 0.0;

            if ($selling) {
                $trade = $value > 0;
                $amount = -$value;
            } else {
                $trade = abs($drift) > $threshold + 1e-12 && $total > 0;
                $amount = $trade ? round($drift * $total, 2) : 0.0;
            }
            $shares = $trade && $price > 0 ? ($selling ? -(float) $row['shares'] : $amount / $price) : 0.0;

            if ($amount > 0) {
                $buys += $amount;
            } else {
                $sells += -$amount;
            }
            $targets += $target;
            if ($row['asset_class'] === 'stocks') {
                $stocks += $value;
            }

            $cost = $row['cost_per_share'] ?? null;
            $lines[] = new HoldingLine(
                id: $row['id'] ?? null,
                sleeve: $row['sleeve'],
                assetClass: $row['asset_class'],
                symbol: $row['symbol'] ?? null,
                name: $row['name'],
                shares: (float) $row['shares'],
                price: $price,
                value: $value,
                actual: $actual,
                target: $target,
                drift: $drift,
                selling: $selling,
                trade: $trade,
                tradeAmount: $amount,
                tradeShares: $shares,
                wholeShares: $selling ? (int) -floor((float) $row['shares']) : (int) ($shares < 0 ? ceil($shares) : floor($shares)),
                gain: $cost === null ? null : round(($price - (float) $cost) * (float) $row['shares'], 2),
                gainPct: $cost === null || (float) $cost <= 0 ? null : $price / (float) $cost - 1,
            );

            if (! $selling) {
                $sleeves[$row['sleeve']] ??= ['value' => 0.0, 'actual' => 0.0, 'target' => 0.0];
                $sleeves[$row['sleeve']]['value'] += $value;
                $sleeves[$row['sleeve']]['actual'] += $actual;
                $sleeves[$row['sleeve']]['target'] += $target;
            }
        }

        return new AccountRebalance(
            total: $total,
            invested: $invested,
            cash: round($cash, 2),
            cashActual: $total > 0 ? $cash / $total : 0.0,
            cashTarget: max(0.0, 1 - $targets),
            threshold: $threshold,
            lines: $lines,
            sleeves: $sleeves,
            buys: round($buys, 2),
            sells: round($sells, 2),
            cashAfter: round($cash - $buys + $sells, 2),
            targetsTotal: $targets,
            stocks: round($stocks, 2),
            bondsAndCash: round($total - $stocks, 2),
        );
    }

    /**
     * Every account's stock and bond-and-cash split, by group and in total,
     * against the one split aimed for.
     *
     * @param  list<array{name: string, group: string|null, rebalance: AccountRebalance}>  $accounts
     */
    public function overview(array $accounts, ?float $targetStocksPct): AllocationOverview
    {
        $groups = [];
        $stocks = 0.0;
        $total = 0.0;
        foreach ($accounts as $account) {
            $key = $account['group'] ?: '';
            $groups[$key] ??= ['stocks' => 0.0, 'total' => 0.0, 'accounts' => []];
            $groups[$key]['stocks'] += $account['rebalance']->stocks;
            $groups[$key]['total'] += $account['rebalance']->total;
            $groups[$key]['accounts'][] = $account;
            $stocks += $account['rebalance']->stocks;
            $total += $account['rebalance']->total;
        }

        $target = $targetStocksPct === null ? null : $targetStocksPct / 100;
        $actual = $total > 0 ? $stocks / $total : null;

        return new AllocationOverview(
            groups: $groups,
            stocks: round($stocks, 2),
            total: round($total, 2),
            actual: $actual,
            target: $target,
            gap: $target === null || $actual === null ? null : $target - $actual,
            stocksToMove: $target === null || $total <= 0 ? null : round($target * $total - $stocks, 2),
        );
    }

    /**
     * Symbols held in more than one account, so a single bet is not quietly
     * made several times over. Symbol => account names, case-insensitive.
     *
     * @param  array<string, list<string|null>>  $symbolsByAccount  account name => its holdings' symbols
     * @return array<string, list<string>>
     */
    public function repeated(array $symbolsByAccount): array
    {
        $seen = [];
        foreach ($symbolsByAccount as $account => $symbols) {
            foreach (array_unique(array_filter(array_map(fn ($s) => $s === null ? null : strtoupper(trim($s)), $symbols))) as $symbol) {
                $seen[$symbol][] = (string) $account;
            }
        }
        $repeated = array_filter($seen, fn (array $accounts) => count($accounts) > 1);
        ksort($repeated);

        return $repeated;
    }
}
