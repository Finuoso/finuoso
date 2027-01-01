<?php

namespace Tests\Feature;

use App\Enums\CashFlow;
use App\Enums\PromoStatus;
use App\Guidance\Rules\DeferredInterestDeadlineRule;
use App\Guidance\Rules\PromoRateEndingRule;
use App\Mcp\Figures\DebtFigures;
use App\Models\Budget;
use App\Models\Category;
use App\Models\DebtAccount;
use App\Models\DebtPlanSetting;
use App\Models\SavingsGoal;
use App\Models\User;
use App\Services\DebtPayoffCalculator;
use App\Services\DebtPlanProjector;
use App\Services\PromoOutlook;
use App\Support\PromoGoals;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Tests\TestCase;

/**
 * The promo deadline rule in docs/debt-rules.md: a promotional balance has a
 * date to beat, met by paying it down or by a savings goal that names it.
 */
class PromoDeadlineTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-31');
        $this->user = $this->signIn();
    }

    private function promo(array $with = []): DebtAccount
    {
        return DebtAccount::create($with + [
            'name' => 'Store card', 'balance' => 5000, 'apr_pct' => 24.9, 'minimum_payment' => 100,
            'promo_apr_pct' => 0, 'promo_ends_on' => '2027-12-31', 'deferred_interest' => false,
        ]);
    }

    private function card(): DebtAccount
    {
        return DebtAccount::create(['name' => 'Visa', 'balance' => 6000, 'apr_pct' => 22.9, 'minimum_payment' => 180]);
    }

    private function goal(DebtAccount $debt, float $held, float $monthly = 0, bool $named = true): SavingsGoal
    {
        $line = null;
        if ($monthly > 0) {
            $line = Category::factory()->for($this->user)->create(['cash_flow' => CashFlow::Expense]);
            Budget::create(['category_id' => $line->id, 'year' => 2026, 'amount' => $monthly * 12]);
        }

        return SavingsGoal::create([
            'name' => 'Card payoff', 'target_amount' => 5000, 'current_amount' => $held,
            'started_on' => '2026-12-01', 'target_date' => '2027-12-31', 'category_id' => $line?->id,
            'target_source' => 'debt_balances',
            'target_derivation' => ['source' => 'debt_balances', 'basis' => 5000, 'params' => $named ? ['debt_ids' => [$debt->id]] : []],
        ]);
    }

    /** @return array<string, mixed> */
    private function simulate(Collection $debts, float $pool, float $gate = 0): array
    {
        return app(DebtPayoffCalculator::class)
            ->simulate($debts, 'avalanche', pool: $pool, minCascadeApr: $gate, highRate: 8.0);
    }

    /** @return array{0: array<string, mixed>, 1: array<string, mixed>} the course and the promo's row */
    private function outlook(float $pool): array
    {
        $debts = PromoGoals::onto(DebtAccount::forUser()->open()->get());
        $course = app(DebtPlanProjector::class)->project(null, $debts, new DebtPlanSetting(['monthly_pool' => $pool]));

        return [$course, app(PromoOutlook::class)->of($debts, $course)[0]];
    }

    public function test_an_ordinary_promo_waits_behind_a_high_interest_card(): void
    {
        $result = $this->simulate(collect([$this->card(), $promo = $this->promo()]), 600);

        $this->assertSame('Visa', $result['focus'][0]);
        $this->assertSame(1325.94, $result['total_interest']);
        $this->assertSame(3800.0, $result['promo_left'][$promo->id]);
    }

    public function test_a_deferred_promo_goes_first_when_waiting_would_miss_the_date(): void
    {
        $debts = collect([$this->card(), $this->promo(['deferred_interest' => true])]);
        $result = $this->simulate($debts, 600);

        $this->assertSame('Store card', $result['focus'][0]);
        $this->assertSame([], $result['deferred_charged']);
        // Waiting costs $2,662.67 here, with the whole term's interest in it.
        $this->assertLessThan(1800, $result['total_interest']);
    }

    public function test_a_deferred_promo_that_can_wait_does(): void
    {
        $result = $this->simulate(collect([$this->card(), $this->promo(['deferred_interest' => true])]), 1000);

        $this->assertSame('Visa', $result['focus'][0]);
        $this->assertSame([], $result['deferred_charged']);
        $this->assertSame(479.87, $result['total_interest']);
    }

    public function test_an_amount_too_small_for_the_date_is_never_dearer_for_trying(): void
    {
        $debts = collect([$this->card(), $this->promo([
            'balance' => 9000, 'promo_ends_on' => '2027-06-30', 'deferred_interest' => true,
        ])]);

        $plain = app(DebtPayoffCalculator::class)->simulate($debts, 'avalanche', pool: 600);
        $result = $this->simulate($debts, 600);

        $this->assertNotSame([], $result['deferred_charged']);
        $this->assertLessThanOrEqual($plain['total_interest'], $result['total_interest']);
    }

    public function test_a_promo_gets_what_clears_it_ahead_of_a_cheaper_debt_even_past_the_rate_limit(): void
    {
        $car = DebtAccount::create(['name' => 'Car', 'balance' => 15630, 'apr_pct' => 5.9, 'minimum_payment' => 425]);
        $promo = $this->promo();

        foreach ([0, 8] as $gate) {
            $result = $this->simulate(collect([$car, $promo]), 900, $gate);

            $this->assertSame(0.0, $result['promo_left'][$promo->id]);
            $this->assertSame(416.67, $result['schedule'][0]['payments'][$promo->id]);
        }

        $this->assertSame(58.33, $result['schedule'][0]['idle']);
    }

    public function test_a_goal_that_covers_the_card_is_its_payoff_plan(): void
    {
        $this->card();
        $promo = $this->promo(['deferred_interest' => true]);
        $this->goal($promo, held: 2000, monthly: 200);

        [$course, $row] = $this->outlook(600);

        // The card takes its minimum and the rest goes to the other debt.
        $this->assertSame(100.0, $course['schedule'][0]['payments'][$promo->id]);
        $this->assertSame('Visa', $course['extra_to'][0]);
        $this->assertSame(3800.0, $course['from_savings'][$promo->id]);
        $this->assertSame(0.0, $course['deferred_at_risk']);
        $this->assertSame(PromoStatus::GoalCovers, $row['status']);
        $this->assertSame(4400.0, $row['goal']->amount);
    }

    public function test_a_goal_that_falls_short_says_by_how_much_and_what_it_takes(): void
    {
        $this->card();
        $promo = $this->promo(['deferred_interest' => true]);
        $this->goal($promo, held: 1000, monthly: 100);

        [$course, $row] = $this->outlook(600);

        $this->assertSame(PromoStatus::GoalShort, $row['status']);
        $this->assertSame(1600.0, $row['left']);
        // 3,800 left by its regular payment, 1,000 of it saved, over 12 months.
        $this->assertSame(233.34, $row['save']);
        $this->assertGreaterThan(0, $row['charged']);
        $this->assertSame($row['charged'], $course['deferred_at_risk']);
    }

    public function test_a_goal_for_every_debt_or_another_one_does_not_count(): void
    {
        $visa = $this->card();
        $this->goal($this->promo(), held: 5000, named: false);
        $this->goal($visa, held: 5000);

        [$course, $row] = $this->outlook(600);

        $this->assertNull($row['goal']);
        $this->assertSame(PromoStatus::Misses, $row['status']);
        $this->assertSame([], $course['from_savings']);
        $this->assertSame(416.67, $row['pay']);
        $this->assertSame(316.67, $row['save']);
    }

    public function test_one_goal_for_two_cards_pays_the_first_deadline_first(): void
    {
        $late = $this->promo(['name' => 'Late', 'balance' => 3000]);
        $soon = $this->promo(['name' => 'Soon', 'balance' => 2000, 'promo_ends_on' => '2027-06-30']);
        $goal = $this->goal($late, held: 2000);
        $goal->update(['target_derivation' => ['source' => 'debt_balances', 'basis' => 5000, 'params' => ['debt_ids' => [$late->id, $soon->id]]]]);

        PromoGoals::onto($debts = collect([$late, $soon]));

        $this->assertTrue($soon->promoGoal->covers);
        $this->assertFalse($late->promoGoal->covers);
        // 2,000 less the 1,400 Soon still owes after six payments.
        $this->assertSame(600.0, $late->promoGoal->amount);
    }

    public function test_the_deadline_warnings_stay_quiet_while_the_goal_is_on_track(): void
    {
        foreach ([[true, DeferredInterestDeadlineRule::class], [false, PromoRateEndingRule::class]] as [$deferred, $rule]) {
            DebtAccount::query()->delete();
            SavingsGoal::query()->delete();
            $promo = $this->promo(['promo_ends_on' => '2027-02-28', 'deferred_interest' => $deferred]);

            $this->assertNotNull(app($rule)->evaluate($this->user));

            $this->goal($promo, held: 5000);
            $this->assertNull(app($rule)->evaluate($this->user));
        }
    }

    public function test_the_overview_offers_to_pay_or_to_save_and_the_goal_opens_filled_in(): void
    {
        $this->card();
        $promo = $this->promo(['deferred_interest' => true, 'balance' => 9000]);
        DebtPlanSetting::create(['monthly_pool' => 600]);

        $this->get('/debt-advisor')->assertOk()
            ->assertSee('data-promo="misses"', false)
            ->assertSee('Save for it')
            ->assertSee('save_for='.$promo->id, false);

        $this->get('/savings-goals?save_for='.$promo->id)->assertOk()
            ->assertSee('data-seed-debt="'.$promo->id.'"', false)
            ->assertSee('data-seed-date="2027-12-31"', false);

        // Someone else's debt, or one with no promotion, seeds nothing.
        $this->get('/savings-goals?save_for=99999')->assertOk()->assertDontSee('data-seed-debt', false);
    }

    public function test_the_assistant_gets_the_same_answer(): void
    {
        $this->card();
        $this->goal($this->promo(), held: 3800);
        DebtPlanSetting::create(['monthly_pool' => 600]);

        $overview = app(DebtFigures::class)->overview();

        $this->assertSame('goal-covers', $overview['promotional_rates'][0]['status']);
        $this->assertSame('Card payoff', $overview['promotional_rates'][0]['savings_goal']);
        $this->assertSame(8.0, $overview['high_interest_apr_pct']);
        $this->assertSame('all', $overview['course']['finished_payments_go_to']);
    }
}
