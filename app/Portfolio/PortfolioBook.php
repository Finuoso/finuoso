<?php

namespace App\Portfolio;

use App\Models\PortfolioAccount;
use App\Models\PortfolioHolding;
use App\Models\PortfolioTarget;
use Illuminate\Support\Collection;

/**
 * Everything the portfolio pages read, loaded once (the one-loader rule in
 * docs/portfolio-rules.md): every account with its holdings, each account's
 * worksheet, the allocation overview and the symbols held more than once.
 */
final class PortfolioBook
{
    /**
     * @param  Collection<int, PortfolioAccount>  $accounts
     * @param  array<int, AccountRebalance>  $rebalances  account id => worksheet
     * @param  array<string, list<string>>  $repeated
     */
    private function __construct(
        public readonly Collection $accounts,
        public readonly array $rebalances,
        public readonly AllocationOverview $overview,
        public readonly ?PortfolioTarget $target,
        public readonly array $repeated,
    ) {}

    public static function load(?RebalanceCalculator $calculator = null): self
    {
        $calculator ??= new RebalanceCalculator;

        $accounts = PortfolioAccount::forUser()
            ->with(['holdings' => fn ($q) => $q->orderBy('sort_order')->orderBy('id')])
            ->orderBy('sort_order')->orderBy('name')->get();
        $target = PortfolioTarget::forUser()->first();

        $rebalances = [];
        foreach ($accounts as $account) {
            $rebalances[$account->id] = self::rebalance($account, $calculator);
        }

        $overview = $calculator->overview(
            $accounts->map(fn (PortfolioAccount $a) => [
                'name' => $a->name, 'group' => $a->group_name, 'rebalance' => $rebalances[$a->id],
            ])->all(),
            $target ? (float) $target->stocks_pct : null,
        );

        $repeated = $calculator->repeated(
            $accounts->mapWithKeys(fn (PortfolioAccount $a) => [$a->name => $a->holdings->pluck('symbol')->all()])->all()
        );

        return new self($accounts, $rebalances, $overview, $target, $repeated);
    }

    public static function rebalance(PortfolioAccount $account, RebalanceCalculator $calculator): AccountRebalance
    {
        return $calculator->account(
            $account->holdings->map(fn (PortfolioHolding $h) => [
                'id' => $h->id,
                'sleeve' => $h->sleeve,
                'asset_class' => $h->asset_class->value,
                'symbol' => $h->symbol,
                'name' => $h->name,
                'shares' => (float) $h->shares,
                'price' => (float) $h->price,
                'cost_per_share' => $h->cost_per_share === null ? null : (float) $h->cost_per_share,
                'target_pct' => (float) $h->target_pct,
            ]),
            (float) $account->cash,
            (float) $account->trade_threshold_pct,
        );
    }

    /** The sleeve names already in use, for the holding form's suggestions. */
    public function sleeves(): array
    {
        return $this->accounts->flatMap->holdings->pluck('sleeve')->unique()->sort()->values()->all();
    }
}
