<?php

namespace App\Models;

use App\Models\Concerns\BelongsToUser;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One line of a saved paycheck: gross pay (positive) or something taken out of
 * it (negative). A paycheck's lines come to its amount, the deposit — the
 * paycheck rule in docs/bills-rules.md.
 */
class BillLine extends Model
{
    use BelongsToUser, HasFactory;

    protected $fillable = ['category_id', 'amount', 'sort_order'];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'sort_order' => 'integer',
        ];
    }

    public function bill(): BelongsTo
    {
        return $this->belongsTo(Bill::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }
}
