<?php

namespace Database\Factories;

use App\Enums\GivingAllocationMode;
use App\Enums\GivingCadence;
use App\Models\GivingCause;
use Illuminate\Database\Eloquent\Factories\Factory;

class GivingAllocationFactory extends Factory
{
    public function definition(): array
    {
        // Parent first, so the owner is read off the cause rather than fabricated.
        return [
            'giving_cause_id' => GivingCause::factory(),
            'user_id' => fn (array $a) => GivingCause::find($a['giving_cause_id'])->user_id,
            'year' => (int) now()->year,
            'mode' => GivingAllocationMode::Amount,
            'value' => 100,
            'cadence' => GivingCadence::Annual,
        ];
    }
}
