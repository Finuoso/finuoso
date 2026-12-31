<?php

namespace App\Models;

use App\Enums\BillDirection;
use App\Enums\BillFrequency;
use App\Models\Concerns\BelongsToUser;
use Illuminate\Database\Eloquent\Model;

/**
 * A repeating charge the reader does not want offered as a bill: until a day,
 * or for good where `until` is null. Read by App\Bills\BillFinder and forgotten
 * from Settings → Import Memory.
 */
class RefusedBillSuggestion extends Model
{
    use BelongsToUser;

    protected $fillable = ['merchant_key', 'direction', 'frequency', 'name', 'until'];

    protected function casts(): array
    {
        return ['direction' => BillDirection::class, 'frequency' => BillFrequency::class, 'until' => 'date'];
    }
}
