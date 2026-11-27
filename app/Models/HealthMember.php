<?php

namespace App\Models;

use App\Enums\HealthMemberRole;
use App\Models\Concerns\BelongsToUser;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One person a comparison's plans would cover. Per comparison rather than per
 * user, because a household changes between enrollments — a newborn arrives, a
 * child ages off — and last year's comparison should still say who it was for.
 */
class HealthMember extends Model
{
    use BelongsToUser, HasFactory;

    protected $fillable = ['comparison_id', 'name', 'role', 'sort_order'];

    /** A new person reads as an adult until somebody says otherwise; the migration's column default. */
    protected $attributes = ['role' => 'adult'];

    protected function casts(): array
    {
        return ['role' => HealthMemberRole::class, 'sort_order' => 'integer'];
    }

    public function comparison(): BelongsTo
    {
        return $this->belongsTo(HealthComparison::class, 'comparison_id');
    }

    public function scenarios(): HasMany
    {
        return $this->hasMany(HealthScenario::class, 'member_id')->orderBy('sort_order')->orderBy('id');
    }

    public function needs(): HasMany
    {
        return $this->hasMany(HealthCareNeed::class, 'member_id')->orderBy('sort_order')->orderBy('id');
    }
}
