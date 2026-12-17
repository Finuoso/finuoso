<?php

namespace Tests\Feature;

use App\Guidance\GuidanceRegistry;
use App\Guidance\Rules\GoalBalanceStaleRule;
use App\Guidance\Rules\GoalBehindRule;
use App\Models\SavingsGoal;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * `goal-behind`, catalog 5.1: a dated goal behind its own trend, quoting the
 * catch-up figure GoalPace works out.
 */
class GoalBehindRuleTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::create(2026, 12, 8));
        $this->user = $this->signIn();
    }

    private function rule(): GoalBehindRule
    {
        return app(GoalBehindRule::class);
    }

    /**
     * Started a year ago, due a year from now, so halfway through its window:
     * on track needs about half the target saved. Touched today by default,
     * so goal-balance-stale has no claim on it.
     */
    private function goal(array $attributes = []): SavingsGoal
    {
        return SavingsGoal::factory()->for($this->user)->create($attributes + [
            'name' => 'Roof Fund',
            'target_amount' => 12000,
            'current_amount' => 2000,
            'started_on' => '2025-12-08',
            'target_date' => '2027-12-08',
        ]);
    }

    public function test_it_is_registered(): void
    {
        $this->assertContains('goal-behind', app(GuidanceRegistry::class)->keys());
    }

    public function test_it_quotes_the_catch_up_figure(): void
    {
        $this->goal();

        $nudge = $this->rule()->evaluate($this->user);

        $this->assertNotNull($nudge);
        // $10,000 left over the 12 months to December 2027.
        $this->assertSame('Saving for Roof Fund now needs about $833 a month', $nudge->title);
        $this->assertStringStartsWith('Roof Fund has $2,000.00 of $12,000.00 saved', $nudge->body);
        $this->assertStringContainsString('$10,000.00 still to go, over the 12 months left, comes to $833.33 a month', $nudge->body);
        $this->assertSame(route('savings-goals.index'), $nudge->ctaUrl);
    }

    public function test_the_goal_needing_the_most_leads_and_the_rest_are_counted(): void
    {
        $this->goal(['name' => 'Roof Fund']);
        $this->goal(['name' => 'Car Fund', 'target_amount' => 30000, 'current_amount' => 1000]);

        $nudge = $this->rule()->evaluate($this->user);

        $this->assertStringStartsWith('Saving for Car Fund', $nudge->title);
        $this->assertStringContainsString('1 other goal is behind too.', $nudge->body);
        $this->assertCount(2, $nudge->context['goal_ids']);
    }

    public function test_an_on_track_goal_is_quiet(): void
    {
        $this->goal(['current_amount' => 7000]);

        $this->assertNull($this->rule()->evaluate($this->user));
    }

    public function test_a_funded_goal_belongs_to_goal_reached(): void
    {
        $this->goal(['current_amount' => 12000]);

        $this->assertNull($this->rule()->evaluate($this->user));
    }

    public function test_an_ongoing_goal_is_not_this_rules(): void
    {
        $this->goal(['target_date' => null]);

        $this->assertNull($this->rule()->evaluate($this->user));
        $this->assertNotNull($this->rule()->dormantReason($this->user));
    }

    /** No pace to quote; catalog 5.2's, unbuilt. */
    public function test_a_goal_past_its_date_is_left_to_its_own_rule(): void
    {
        $this->goal(['started_on' => '2024-01-01', 'target_date' => '2026-11-01']);

        $this->assertNull($this->rule()->evaluate($this->user));
    }

    public function test_a_goal_started_this_month_is_not_yet_behind_anything(): void
    {
        $this->goal(['started_on' => '2026-11-20', 'current_amount' => 0]);

        $this->assertNull($this->rule()->evaluate($this->user));
    }

    public function test_a_closed_goal_is_quiet(): void
    {
        $this->goal(['closed_at' => now()]);

        $this->assertNull($this->rule()->evaluate($this->user));
    }

    /**
     * Disjoint from goal-balance-stale by construction: a figure untouched for
     * months makes "behind" untrustworthy, and that rule asks the right question.
     */
    public function test_a_stale_manual_goal_belongs_to_goal_balance_stale(): void
    {
        $goal = $this->goal();
        SavingsGoal::query()->whereKey($goal->id)->update(['updated_at' => now()->subMonths(8)]);

        $this->assertNotNull(app(GoalBalanceStaleRule::class)->evaluate($this->user));
        $this->assertNull($this->rule()->evaluate($this->user));
    }

    public function test_another_users_goal_is_invisible(): void
    {
        SavingsGoal::factory()->create([
            'target_amount' => 12000, 'current_amount' => 0,
            'started_on' => '2025-12-08', 'target_date' => '2027-12-08',
        ]);

        $this->assertNull($this->rule()->evaluate($this->user));
    }
}
