<?php

namespace App\Models;

use App\Models\Concerns\BelongsToUser;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** One person's plan within a coverage option. A person is on exactly one plan per option. */
class HealthCoverageAssignment extends Model
{
    use BelongsToUser, HasFactory;

    protected $fillable = ['option_id', 'member_id', 'plan_id'];

    public function option(): BelongsTo
    {
        return $this->belongsTo(HealthCoverageOption::class, 'option_id');
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(HealthMember::class, 'member_id');
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(HealthPlan::class, 'plan_id');
    }
}
