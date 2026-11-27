<?php

namespace App\Models;

use App\Models\Concerns\BelongsToUser;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InsuranceYearOverride extends Model
{
    use BelongsToUser, HasFactory;

    protected $fillable = ['line_item_id', 'year', 'amount', 'note'];

    protected function casts(): array
    {
        return [
            'year' => 'integer',
            'amount' => 'decimal:2',
        ];
    }

    public function lineItem(): BelongsTo
    {
        return $this->belongsTo(InsuranceLineItem::class, 'line_item_id');
    }
}
