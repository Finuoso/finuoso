<?php

namespace Tests\Feature;

use App\Enums\CashFlow;
use App\Enums\GoalTargetSource;
use App\Enums\LadderStage;
use App\Guidance\Rules\DebtGoalDeadlineRule;
use App\Guidance\Rules\EmergencyCushionRule;
use App\Guidance\Rules\HighAprVersusSavingsRule;
use App\Guidance\RuleState;
use App\Models\Category;
use App\Models\DebtAccount;
use App\Models\SavingsGoal;
use App\Models\User;
use App\Services\GuidanceEvaluator;
use App\Services\RetirementSpendEstimator;
use App\Support\EmergencyLadder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * The emergency-fund ladder (docs/savings-goal-rules.md): a modest cushion
 * first, then the expensive debt, then the full reserve — and the three rules
 * that read it.
 */
class EmergencyLadderTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->signIn();
    }

    /** A months-of-expenses fund: $2,000 a month, six months, so a $12,000 target. */
    private function fund(float $saved, ?float $cushion = 1500, bool $holdMonth = false, string $name = 'Emergency'): SavingsGoal
    {
        $params = ['months' => 6];
        if ($cushion !== null) {
            $params['cushion'] = $cushion;
        }
        if ($holdMonth) {
            $params['hold_month'] = true;
        }

        return SavingsGoal::factory()->for($this->user)->ongoing()->create([
            'name' => $name,
            'target_amount' => 12000,
            'current_amount' => $saved,
            'target_source' => GoalTargetSource::MonthsOfExpenses,
            'target_derivation' => [
                'source' => GoalTargetSource::MonthsOfExpenses->value,
                'params' => $params,
                'basis' => 2000,
                'computed_at' => now()->toDateString(),
            ],
        ]);
    }

    private function card(float $balance = 9000, float $apr = 22.9, array $extra = []): DebtAccount
    {
        return DebtAccount::factory()->for($this->user)->create(array_merge([
            'name' => 'Visa', 'balance' => $balance, 'apr_pct' => $apr, 'minimum_payment' => 200,
            'promo_apr_pct' => null, 'promo_ends_on' => null, 'deferred_interest' => false,
        ], $extra));
    }

    // ---- The ladder itself -------------------------------------------------

    public function test_no_months_of_expenses_goal_means_no_fund(): void
    {
        $this->card();
        SavingsGoal::factory()->for($this->user)->create(['name' => 'Emergency', 'target_amount' => 5000]);

        $this->assertSame(LadderStage::NoFund, EmergencyLadder::read()->stage);
    }

    public function test_the_stages_follow_the_fund_and_the_debt(): void
    {
        $fund = $this->fund(500, cushion: null);
        $this->assertSame(LadderStage::Reserve, EmergencyLadder::read()->stage, 'no expensive debt');

        $this->card();
        $this->assertSame(LadderStage::Unsized, EmergencyLadder::read()->stage);

        $fund->update(['target_derivation' => ['source' => 'months_of_expenses', 'params' => ['months' => 6, 'cushion' => 1500], 'basis' => 2000]]);
        $ladder = EmergencyLadder::read();
        $this->assertSame(LadderStage::Cushion, $ladder->stage);
        $this->assertSame(1000.0, $ladder->shortfall());

        $fund->update(['current_amount' => 1500]);
        $this->assertSame(LadderStage::Payoff, EmergencyLadder::read()->stage, 'exactly at the cushion');
    }

    public function test_a_promotional_rate_is_not_expensive_while_it_runs(): void
    {
        $this->fund(5000);
        $this->card(extra: ['promo_apr_pct' => 0, 'promo_ends_on' => now()->addMonths(6)->toDateString()]);

        $this->assertSame(LadderStage::Reserve, EmergencyLadder::read()->stage);
    }

    public function test_holding_a_month_raises_the_floor_to_the_basis_and_never_past_the_target(): void
    {
        $fund = $this->fund(5000, cushion: 1500, holdMonth: true);
        $this->assertSame(2000.0, EmergencyLadder::floorOf($fund));

        $fund->target_amount = 1800;
        $this->assertSame(1800.0, EmergencyLadder::floorOf($fund));
    }

    // ---- high-apr-vs-savings on the ladder ---------------------------------

    public function test_in_the_payoff_stage_the_fund_above_its_cushion_is_offered(): void
    {
        $this->card(9000);
        $this->fund(8000, cushion: 1500);
        SavingsGoal::factory()->for($this->user)->create([
            'name' => 'Holiday', 'target_amount' => 1000, 'current_amount' => 1400,
        ]);

        $nudge = app(HighAprVersusSavingsRule::class)->evaluate($this->user);

        $this->assertNotNull($nudge);
        $this->assertSame('payoff', $nudge->context['stage']);
        // $6,500 above the cushion plus $400 past the holiday target.
        $this->assertSame(6900.0, $nudge->context['spare']);
        $this->assertStringContainsString('puts the $6,500.00 above it toward the debt', $nudge->body);
        $this->assertStringContainsString('$400.00 more is saved past other goals', $nudge->body);
        $this->assertStringContainsString('full $12,000.00', $nudge->body);
    }

    public function test_the_amount_quoted_never_exceeds_the_balance(): void
    {
        $this->card(2000);
        $this->fund(8000, cushion: 1500);

        $nudge = app(HighAprVersusSavingsRule::class)->evaluate($this->user);

        $this->assertSame(2000.0, $nudge->context['amount']);
        $this->assertStringStartsWith('$2,000.00 of your savings', $nudge->title);
    }

    public function test_below_the_cushion_high_apr_is_quiet_and_the_cushion_rule_speaks(): void
    {
        $this->card();
        $this->fund(600, cushion: 1500);
        SavingsGoal::factory()->for($this->user)->create([
            'name' => 'Holiday', 'target_amount' => 1000, 'current_amount' => 3000,
        ]);

        $this->assertNull(app(HighAprVersusSavingsRule::class)->evaluate($this->user));

        $nudge = app(EmergencyCushionRule::class)->evaluate($this->user);
        $this->assertSame('Your emergency cushion is $900.00 short', $nudge->title);
        // The holiday surplus tops up the cushion before it goes near the card.
        $this->assertStringContainsString('could close the whole gap', $nudge->body);
    }

    // ---- emergency-cushion -------------------------------------------------

    public function test_the_cushion_rule_is_dormant_without_an_expensive_debt(): void
    {
        $this->assertStringContainsString('15%', app(EmergencyCushionRule::class)->dormantReason($this->user));
    }

    public function test_with_no_fund_it_says_how_to_mark_one(): void
    {
        $this->card();

        $nudge = app(EmergencyCushionRule::class)->evaluate($this->user);

        $this->assertStringContainsString('Set up an emergency fund', $nudge->title);
        $this->assertStringContainsString('Months of expenses', $nudge->body);
    }

    public function test_an_unsized_fund_opens_its_own_edit_modal_on_the_cushion(): void
    {
        $this->card();
        $fund = $this->fund(4000, cushion: null);

        $nudge = app(EmergencyCushionRule::class)->evaluate($this->user);

        $this->assertSame('Choose a starter cushion for Emergency', $nudge->title);
        $this->assertStringContainsString('target='.$fund->id, $nudge->ctaUrl);
        $this->assertStringContainsString('focus=cushion', $nudge->ctaUrl);

        $this->get($nudge->ctaUrl)->assertOk()->assertSee('data-guidance-arrival="cushion"', false);
    }

    public function test_the_cushion_rule_is_quiet_once_the_cushion_is_in_place(): void
    {
        $this->card();
        $this->fund(4000);

        $this->assertNull(app(EmergencyCushionRule::class)->evaluate($this->user));
    }

    // ---- Re-arming a dismissal ---------------------------------------------

    public function test_a_dismissed_suggestion_comes_back_when_the_spare_grows_meaningfully(): void
    {
        $this->card(20000);
        $fund = $this->fund(3500, cushion: 1500); // $2,000 above the cushion
        $evaluator = app(GuidanceEvaluator::class);

        $this->assertTrue($evaluator->snapshot($this->user)->outcome('high-apr-vs-savings')->is(RuleState::Showing));
        $this->putJson('/guidance/high-apr-vs-savings', ['action' => 'dismiss'])->assertOk();

        // $200 more: under both the $250 floor and a quarter of $2,000.
        $fund->update(['current_amount' => 3700]);
        $evaluator->forget($this->user);
        $this->assertTrue($evaluator->snapshot($this->user)->outcome('high-apr-vs-savings')->is(RuleState::Dismissed));

        // $700 more than was dismissed: past both.
        $fund->update(['current_amount' => 4200]);
        $evaluator->forget($this->user);
        $this->assertTrue($evaluator->snapshot($this->user)->outcome('high-apr-vs-savings')->is(RuleState::Showing));
    }

    public function test_a_snooze_is_not_rearmed(): void
    {
        $this->card(20000);
        $fund = $this->fund(3500, cushion: 1500);
        $evaluator = app(GuidanceEvaluator::class);
        $evaluator->snapshot($this->user);

        $this->putJson('/guidance/high-apr-vs-savings', ['action' => 'snooze'])->assertOk();

        $fund->update(['current_amount' => 9000]);
        $evaluator->forget($this->user);
        $this->assertTrue($evaluator->snapshot($this->user)->outcome('high-apr-vs-savings')->is(RuleState::Dismissed));
    }

    public function test_the_cushion_nudge_comes_back_when_the_stage_changes(): void
    {
        $this->card();
        $fund = $this->fund(4000, cushion: null);
        $evaluator = app(GuidanceEvaluator::class);
        $evaluator->snapshot($this->user);
        $this->putJson('/guidance/emergency-cushion', ['action' => 'dismiss'])->assertOk();

        // Sized, but now below it: Unsized -> Cushion.
        $fund->update(['current_amount' => 500, 'target_derivation' => ['source' => 'months_of_expenses', 'params' => ['months' => 6, 'cushion' => 1500], 'basis' => 2000]]);
        $evaluator->forget($this->user);

        $this->assertTrue($evaluator->snapshot($this->user)->outcome('emergency-cushion')->is(RuleState::Showing));
    }

    // ---- debt-goal-deadline ------------------------------------------------

    private function promoGoal(float $saved, int $daysOut, bool $deferred = false): array
    {
        $debt = $this->card(3000, 0, [
            'name' => 'Store Card', 'apr_pct' => 26.99, 'promo_apr_pct' => 0,
            'promo_ends_on' => now()->addDays($daysOut)->toDateString(), 'deferred_interest' => $deferred,
        ]);
        $goal = SavingsGoal::factory()->for($this->user)->create([
            'name' => 'Clear the store card', 'target_amount' => 3000, 'current_amount' => $saved,
            'target_source' => GoalTargetSource::DebtBalances,
            'target_derivation' => ['source' => 'debt_balances', 'params' => ['debt_ids' => [$debt->id]], 'basis' => 3000],
        ]);

        return [$goal, $debt];
    }

    public function test_the_deadline_rule_is_dormant_without_a_debt_goal(): void
    {
        $this->assertStringContainsString('clear a debt', app(DebtGoalDeadlineRule::class)->dormantReason($this->user));
    }

    public function test_a_covered_goal_is_offered_its_finish_modal(): void
    {
        [$goal] = $this->promoGoal(3000, 40, deferred: true);

        $nudge = app(DebtGoalDeadlineRule::class)->evaluate($this->user);

        $this->assertStringStartsWith('Clear the store card can clear Store Card before', $nudge->title);
        $this->assertStringContainsString('deferred interest', $nudge->body);
        $this->assertStringContainsString('focus=finish', $nudge->ctaUrl);
        $this->assertStringContainsString('target='.$goal->id, $nudge->ctaUrl);
        $this->assertSame(60, $nudge->context['window']);
    }

    public function test_a_short_goal_names_the_shortfall(): void
    {
        $this->promoGoal(1800, 10);

        $nudge = app(DebtGoalDeadlineRule::class)->evaluate($this->user);

        $this->assertStringStartsWith('Clear the store card is $1,200.00 short', $nudge->title);
        $this->assertSame(14, $nudge->context['window']);
    }

    public function test_the_deadline_rule_waits_until_the_window(): void
    {
        $this->promoGoal(3000, 120);

        $this->assertNull(app(DebtGoalDeadlineRule::class)->evaluate($this->user));
    }

    public function test_a_dismissed_deadline_comes_back_at_the_next_threshold(): void
    {
        $this->promoGoal(1000, 45);
        $evaluator = app(GuidanceEvaluator::class);
        $evaluator->snapshot($this->user);
        $this->putJson('/guidance/debt-goal-deadline', ['action' => 'dismiss'])->assertOk();

        $evaluator->forget($this->user);
        $this->assertTrue($evaluator->snapshot($this->user)->outcome('debt-goal-deadline')->is(RuleState::Dismissed));

        Carbon::setTestNow(now()->addDays(20)); // 25 days out: the 30-day threshold
        $evaluator->forget($this->user);
        $this->assertTrue($evaluator->snapshot($this->user)->outcome('debt-goal-deadline')->is(RuleState::Showing));
        Carbon::setTestNow();
    }

    // ---- Saving and estimating --------------------------------------------

    public function test_the_cushion_and_the_month_are_saved_on_the_recipe_and_survive_a_retarget(): void
    {
        Category::factory()->for($this->user)->create(['cash_flow' => CashFlow::Expense, 'group_name' => 'Home']);
        $fund = $this->fund(1000, cushion: null);

        $this->mock(RetirementSpendEstimator::class, function ($mock) {
            $mock->shouldReceive('groupSpend')->andReturn(['groups' => ['Home' => 2500.0], 'source' => 'budget', 'year' => (int) date('Y')]);
        });

        $this->put("/savings-goals/{$fund->id}", [
            'name' => 'Emergency', 'target_amount' => '15000', 'current_amount' => '1000',
            'started_on' => now()->toDateString(),
            'target_source' => 'months_of_expenses',
            'target_params' => ['months' => 6, 'cushion' => '$1,250', 'hold_month' => '1'],
        ])->assertRedirect('/savings-goals')->assertSessionHasNoErrors();

        $recipe = $fund->fresh()->targetDerivation();
        $this->assertSame(1250.0, $recipe->cushion());
        $this->assertTrue($recipe->holdsMonth());

        $this->put("/savings-goals/{$fund->id}/target")->assertRedirect('/savings-goals');
        $this->assertSame(1250.0, $fund->fresh()->targetDerivation()->cushion());
    }

    public function test_the_estimate_lists_what_argues_for_holding_a_month(): void
    {
        $this->card(9000); // 4.5 months of $2,000

        $this->mock(RetirementSpendEstimator::class, function ($mock) {
            $mock->shouldReceive('groupSpend')->andReturn(['groups' => ['Home' => 2000.0], 'source' => 'budget', 'year' => (int) date('Y')]);
            $mock->shouldReceive('incomeTax')->andReturn([]);
        });

        $response = $this->getJson('/savings-goals/target-estimate?target_source=months_of_expenses&target_params[months]=6')
            ->assertOk()
            ->assertJsonPath('ladder.month', 2000);

        $this->assertStringContainsString('about 4 months of these expenses', $response->json('ladder.factors.0'));
    }
}
