<?php

namespace App\Models;

use App\Models\Concerns\BelongsToUser;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * The one stock/bond split a user aims for across every portfolio account. One
 * row per user; bonds and cash together are whatever stocks leave.
 */
class PortfolioTarget extends Model
{
    use BelongsToUser, HasFactory;

    protected $fillable = ['stocks_pct'];

    protected function casts(): array
    {
        return ['stocks_pct' => 'decimal:2'];
    }
}
