<?php

namespace App\Models;

use App\Enums\AssetClass;
use App\Models\Concerns\BelongsToUser;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One fund or share in a portfolio account. `target_pct` is its share of the
 * whole account, cash included; zero means it is being sold out of (the
 * sell-list rule). `sleeve` is the heading it sits under ("Stocks", "Bonds",
 * "Tilt funds"), and a sleeve's target is the sum of its holdings'.
 *
 * `symbol` is optional because a workplace plan's funds often have none, and
 * `price` is typed with the date it was read (`price_on`): nothing is fetched.
 */
class PortfolioHolding extends Model
{
    use BelongsToUser, HasFactory;

    protected $fillable = [
        'portfolio_account_id', 'sleeve', 'asset_class', 'symbol', 'name',
        'shares', 'price', 'cost_per_share', 'target_pct', 'price_on', 'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'asset_class' => AssetClass::class,
            'shares' => 'decimal:6',
            'price' => 'decimal:4',
            'cost_per_share' => 'decimal:4',
            'target_pct' => 'decimal:4',
            'price_on' => 'date',
            'sort_order' => 'integer',
        ];
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(PortfolioAccount::class, 'portfolio_account_id');
    }
}
