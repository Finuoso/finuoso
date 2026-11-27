<?php

namespace App\Models;

use App\Models\Concerns\BelongsToUser;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A mix of plans the household could enroll in — "Alex on Acme PPO, Sam and
 * the kids on Beta HDHP" — compared beside every plan taken by everyone. Only
 * the mixed ones are stored: "everyone on one plan" is derived from the plan
 * list (App\Support\HealthCoverageChoice). See the coverage-option rule in
 * docs/health-insurance-rules.md.
 */
class HealthCoverageOption extends Model
{
    use BelongsToUser, HasFactory;

    protected $fillable = ['comparison_id', 'name', 'sort_order', 'note'];

    protected function casts(): array
    {
        return ['sort_order' => 'integer'];
    }

    public function comparison(): BelongsTo
    {
        return $this->belongsTo(HealthComparison::class, 'comparison_id');
    }

    /** Who is on which plan: one row per person. */
    public function assignments(): HasMany
    {
        return $this->hasMany(HealthCoverageAssignment::class, 'option_id')->orderBy('id');
    }
}
