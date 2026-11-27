<?php

namespace App\Models;

use App\Enums\TrackingSource;
use App\Models\Concerns\BelongsToUser;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TrackingEntry extends Model
{
    use BelongsToUser, HasFactory;

    protected $fillable = ['category_id', 'year', 'month', 'amount', 'note', 'source'];

    protected function casts(): array
    {
        return [
            'year' => 'integer',
            'month' => 'integer',
            'amount' => 'decimal:2',
            'source' => TrackingSource::class,
        ];
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }
}
