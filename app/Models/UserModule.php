<?php

namespace App\Models;

use App\Models\Concerns\BelongsToUser;
use Illuminate\Database\Eloquent\Model;

/**
 * One optional tool a user has turned on (Settings → Tools). The row *is* the
 * fact: no row, not enabled. Deleting one is how a tool is turned off, and it
 * touches none of the tool's own records — see App\Modules\Module.
 */
class UserModule extends Model
{
    use BelongsToUser;

    protected $fillable = ['module', 'enabled_at'];

    protected function casts(): array
    {
        return ['enabled_at' => 'datetime'];
    }
}
