<?php

namespace Tests\Feature;

use App\Enums\GoalTargetSource;
use App\Guidance\GuidanceRegistry;
use App\Guidance\Rules\GoalBalanceStaleRule;
use App\Models\Account;
use App\Models\DebtAccount;
use App\Models\SavingsGoal;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * The two stale-balance nudges, and the pages that carry them.
 *
 * `goal-balance-stale` is catalog 5.8. Both it and `debt-balances-stale` are
 * carried on the page their figures are read on — the debt advisor's header and
 * the savings page — because the guidance banner only ever reaches a reader on
 * their landing page. See GuidanceEvaluator::carried().
 */
class StaleBalanceNudgeTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->signIn();
    }

    private function rule(): GoalBalanceStaleRule
    {
        return app(GoalBalanceStaleRule::class);
    }

    private function aged(DebtAccount|SavingsGoal $record, int $months): DebtAccount|SavingsGoal
    {
        $record->newQuery()->whereKey($record->id)
            ->update(['updated_at' => Carbon::now()->subMonths($months)]);

        return $record->fresh();
    }

    private function goal(array $attributes = [], int $months = 8): SavingsGoal
    {
        $goal = SavingsGoal::factory()->for($this->user)->create($attributes + [
            'target_amount' => 10000, 'current_amount' => 2000,
        ]);

        return $this->aged($goal, $months);
    }

    private function staleDebt(): DebtAccount
    {
        return $this->aged(DebtAccount::factory()->for($this->user)->create([
            'name' => 'Personal Loan', 'balance' => 9000, 'apr_pct' => 12, 'minimum_payment' => 250,
        ]), 5);
    }

    // --- the rule -----------------------------------------------------------

    public function test_it_is_registered(): void
    {
        $this->assertContains('goal-balance-stale', app(GuidanceRegistry::class)->keys());
    }

    public function test_it_fires_on_a_dated_manual_goal_left_alone(): void
    {
        $this->goal(['name' => 'Roof Fund']);

        $nudge = $this->rule()->evaluate($this->user);

        $this->assertNotNull($nudge);
        $this->assertStringContainsString('Roof Fund', $nudge->title);
        $this->assertSame(route('balances.index'), $nudge->ctaUrl);
    }

    public function test_several_goals_quote_the_oldest_date(): void
    {
        $this->goal(['name' => 'Roof Fund'], 7);
        $oldest = $this->goal(['name' => 'Car Fund'], 20);

        $nudge = $this->rule()->evaluate($this->user);

        $this->assertStringStartsWith('2 savings balances', $nudge->title);
        $this->assertStringContainsString($oldest->updated_at->format('F Y'), $nudge->title);
    }

    public function test_it_is_quiet_inside_the_threshold(): void
    {
        $this->goal([], 2);

        $this->assertNull($this->rule()->evaluate($this->user));
    }

    public function test_an_ongoing_goal_belongs_to_revisit_savings_goal(): void
    {
        $this->aged(SavingsGoal::factory()->ongoing()->for($this->user)->create(), 20);

        $this->assertNull($this->rule()->evaluate($this->user));
        $this->assertNotNull($this->rule()->dormantReason($this->user));
    }

    public function test_a_funded_goal_belongs_to_goal_reached(): void
    {
        $this->goal(['target_amount' => 1000, 'current_amount' => 1000]);

        $this->assertNull($this->rule()->evaluate($this->user));
    }

    public function test_a_derived_target_belongs_to_goal_target_drifted(): void
    {
        $this->goal(['target_source' => GoalTargetSource::cases()[0]]);

        $this->assertNull($this->rule()->evaluate($this->user));
    }

    public function test_a_linked_goal_is_a_live_sum_and_never_stale(): void
    {
        $goal = $this->goal();
        $goal->accounts()->attach(Account::factory()->for($this->user)->create());

        $this->assertNull($this->rule()->evaluate($this->user));
    }

    public function test_a_closed_goal_is_left_alone(): void
    {
        $this->goal(['closed_at' => now()]);

        $this->assertNull($this->rule()->evaluate($this->user));
    }

    public function test_confirming_the_figure_on_the_review_clears_it(): void
    {
        $goal = $this->goal();

        $this->put('/balances', [
            'goals' => [$goal->id => ['confirm' => '1', 'current_amount' => '2000']],
        ])->assertRedirect('/balances');

        $this->assertNull($this->rule()->evaluate($this->user));
    }

    // --- the pages that carry them ------------------------------------------

    public function test_the_debt_overview_carries_the_debt_nudge(): void
    {
        $this->staleDebt();

        $this->get('/debt-advisor')
            ->assertOk()
            ->assertSee('data-guidance-nudge="debt-balances-stale"', false)
            ->assertSee('Is what you owe on Personal Loan still right?');
    }

    public function test_every_debt_tab_carries_it(): void
    {
        $this->staleDebt();

        foreach (['/debt-advisor/debts', '/debt-advisor/plans'] as $url) {
            $this->get($url)->assertOk()
                ->assertSee('data-guidance-nudge="debt-balances-stale"', false);
        }
    }

    public function test_the_offer_analyzer_leaves_it_out(): void
    {
        // A tool scoped to one offer, and its sweep has a pinned query budget
        // that a cold guidance snapshot would spend. See the header composer.
        $this->staleDebt();

        $this->get('/debt-advisor/transfer-analyzer')->assertOk()
            ->assertDontSee('data-guidance-nudge="debt-balances-stale"', false);
    }

    public function test_a_dismissed_debt_nudge_stays_off_the_overview(): void
    {
        $this->staleDebt();

        $this->putJson('/guidance/debt-balances-stale', ['action' => 'dismiss'])->assertOk();

        $this->get('/debt-advisor')->assertOk()
            ->assertDontSee('data-guidance-nudge="debt-balances-stale"', false);
    }

    public function test_the_debt_nudge_honours_the_guidance_off_switch(): void
    {
        $this->staleDebt();
        $this->user->settings()->create(['view_preferences' => ['guidance.enabled' => false]]);

        $this->get('/debt-advisor')->assertOk()
            ->assertDontSee('data-guidance-nudge="debt-balances-stale"', false);
    }

    public function test_the_overview_as_landing_page_never_draws_it_twice(): void
    {
        // Whichever surface draws it — the banner if it is the top nudge, the
        // header otherwise — the sentence appears exactly once.
        $this->staleDebt();
        $this->user->settings()->create(['landing_page' => 'debt-advisor']);

        $html = $this->get('/debt-advisor')->assertOk()->getContent();

        $this->assertSame(1, substr_count($html, 'data-guidance-nudge="debt-balances-stale"'));
    }

    public function test_no_stale_debt_means_no_nudge_on_the_overview(): void
    {
        DebtAccount::factory()->for($this->user)->create([
            'balance' => 9000, 'apr_pct' => 12, 'minimum_payment' => 250,
        ]);

        $this->get('/debt-advisor')->assertOk()
            ->assertDontSee('data-guidance-nudge="debt-balances-stale"', false);
    }

    public function test_the_savings_page_carries_the_goal_nudge(): void
    {
        $this->goal(['name' => 'Roof Fund']);

        $this->get('/savings-goals')
            ->assertOk()
            ->assertSee('data-guidance-nudge="goal-balance-stale"', false)
            ->assertSee('Update your balances');
    }

    public function test_a_snoozed_goal_nudge_stays_off_the_savings_page(): void
    {
        $this->goal();

        $this->putJson('/guidance/goal-balance-stale', ['action' => 'snooze'])->assertOk();

        $this->get('/savings-goals')->assertOk()
            ->assertDontSee('data-guidance-nudge="goal-balance-stale"', false);
    }
}
