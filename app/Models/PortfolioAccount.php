<?php

namespace App\Models;

use App\Models\Concerns\BelongsToUser;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One account the portfolio tool rebalances (docs/portfolio-rules.md): its
 * holdings, the cash in it that is not invested, and the drift, in percentage
 * points, past which a holding is worth trading. `group_name` is the user's own
 * heading for the allocation overview ("Self-managed", "Taxable"); `note` is
 * free text for how they trade the account.
 */
class PortfolioAccount extends Model
{
    use BelongsToUser, HasFactory;

    protected $fillable = ['name', 'group_name', 'trade_threshold_pct', 'cash', 'note', 'sort_order'];

    protected function casts(): array
    {
        return [
            'trade_threshold_pct' => 'decimal:2',
            'cash' => 'decimal:2',
            'sort_order' => 'integer',
        ];
    }

    public function holdings(): HasMany
    {
        return $this->hasMany(PortfolioHolding::class);
    }
}
