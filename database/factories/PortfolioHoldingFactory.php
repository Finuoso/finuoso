<?php

namespace Database\Factories;

use App\Enums\AssetClass;
use App\Models\PortfolioAccount;
use Illuminate\Database\Eloquent\Factories\Factory;

class PortfolioHoldingFactory extends Factory
{
    public function definition(): array
    {
        return [
            'user_id' => fn (array $attributes) => PortfolioAccount::query()->find($attributes['portfolio_account_id'])?->user_id,
            'portfolio_account_id' => PortfolioAccount::factory(),
            'sleeve' => 'Stocks',
            'asset_class' => AssetClass::Stocks,
            'symbol' => 'TSTA',
            'name' => 'Test Stock Index Fund',
            'shares' => 10,
            'price' => 100,
            'cost_per_share' => null,
            'target_pct' => 50,
            'sort_order' => 0,
        ];
    }
}
