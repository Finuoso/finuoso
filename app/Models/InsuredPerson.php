<?php

namespace App\Models;

use App\Models\Concerns\BelongsToUser;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A person a policy is written on, and the person a needs-analysis scenario is
 * about. It exists so those two can be the *same* record: a scenario counts only
 * the policies covering its insured, which is what lets one coverage plan hold
 * policies for a whole household without every scenario claiming all of them.
 */
class InsuredPerson extends Model
{
    use BelongsToUser, HasFactory;

    protected $table = 'insured_people';

    protected $fillable = ['name'];

    public function policies(): HasMany
    {
        return $this->hasMany(InsurancePolicy::class, 'insured_id');
    }

    public function scenarios(): HasMany
    {
        return $this->hasMany(InsuranceScenario::class, 'insured_id');
    }
}
