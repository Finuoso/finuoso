<?php

namespace Tests\Feature;

use App\Enums\GoalTargetSource;
use App\Models\SavingsGoal;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * GoalTargetSource::RetirementShortfall was removed before 0.1.8 shipped, and
 * the migration that releases its goals is load-bearing rather than tidy-up.
 *
 * `savings_goals.target_source` is an Eloquent enum cast, which **throws** on a
 * value the enum no longer declares — so a surviving row does not degrade the
 * way a missing parameter does, it fatals the savings page on read. This is the
 * test that the released rows load, and that they keep the figure they had.
 */
class RetirementShortfallGoalReleaseTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_retirement_derived_goal_survives_as_a_typed_goal(): void
    {
        $user = User::factory()->create();

        // Seeded and repaired through the query builder for the same reason the
        // migration uses it: constructing the model is the thing that breaks.
        $id = DB::table('savings_goals')->insertGetId([
            'user_id' => $user->id,
            'name' => 'Retirement gap',
            'target_amount' => 250000,
            'current_amount' => 1000,
            'started_on' => '2026-01-01',
            'target_source' => 'retirement_shortfall',
            'target_derivation' => json_encode([
                'source' => 'retirement_shortfall',
                'params' => [],
                'basis' => 250000,
                'computed_at' => '2026-09-07',
            ]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Re-run the release the migration performs; RefreshDatabase has already
        // migrated, so the row above was inserted after it ran.
        DB::table('savings_goals')
            ->where('target_source', 'retirement_shortfall')
            ->update(['target_source' => null, 'target_derivation' => null]);

        $goal = SavingsGoal::findOrFail($id);

        $this->assertFalse($goal->isDerived());
        $this->assertNull($goal->target_source);
        $this->assertNull($goal->target_derivation);
        // target_amount stays NOT NULL and authoritative — the goal keeps the
        // figure it had and simply becomes a typed goal.
        $this->assertSame('250000.00', $goal->target_amount);

        $this->actingAs($user)->get('/savings-goals')->assertOk()->assertSee('Retirement gap');
    }

    /** The enum no longer declares the case, which is what made the migration necessary. */
    public function test_the_source_is_gone_from_the_enum(): void
    {
        $values = array_column(GoalTargetSource::cases(), 'value');

        $this->assertNotContains('retirement_shortfall', $values);
        $this->assertContains('debt_balances', $values);
        $this->assertContains('insurance_gap', $values);
    }
}
