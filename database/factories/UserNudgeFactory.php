<?php

namespace Database\Factories;

use App\Models\User;
use App\Models\UserNudge;
use Illuminate\Database\Eloquent\Factories\Factory;

class UserNudgeFactory extends Factory
{
    public function definition(): array
    {
        return [
            'user_id' => User::factory(),
            'key' => 'set-up-categories',
            'state' => UserNudge::STATE_OPEN,
            'snoozed_until' => null,
            'last_shown_at' => now(),
            'shown_count' => 1,
            'context' => null,
        ];
    }

    public function dismissed(): static
    {
        return $this->state(['state' => UserNudge::STATE_DISMISSED]);
    }

    public function done(): static
    {
        return $this->state(['state' => UserNudge::STATE_DONE]);
    }
}
