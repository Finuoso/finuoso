<?php

namespace App\Models;

use App\Models\Concerns\BelongsToUser;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A named bundle of policies ("Current coverage", "Proposed 20-yr ladder")
 * modeled independently of any needs-analysis scenario; scenarios opt into
 * a plan via insurance_scenarios.policy_plan_id.
 */
class InsurancePolicyPlan extends Model
{
    use BelongsToUser, HasFactory;

    protected $fillable = ['name', 'note'];

    public function policies(): HasMany
    {
        return $this->hasMany(InsurancePolicy::class, 'plan_id')
            ->orderBy('start_year')->orderBy('name');
    }

    public function scenarios(): HasMany
    {
        return $this->hasMany(InsuranceScenario::class, 'policy_plan_id');
    }
}
