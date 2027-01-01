<?php

namespace Tests\Feature;

use App\Enums\LadderStage;
use App\Enums\RolloverScope;
use App\Models\DebtAccount;
use App\Models\DebtPlan;
use App\Models\DebtPlanSetting;
use App\Models\User;
use App\Services\DebtPayoffCalculator;
use App\Services\RolloverComparison;
use App\Support\EmergencyLadder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Tests\TestCase;

/**
 * Where a finished debt's payment goes, and the reader's own high-interest
 * rate. The finished-payments rule in docs/debt-rules.md.
 */
class FinishedPaymentsTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::create(2026, 12, 31, 12));
        $this->user = $this->signIn();
    }

    private function household(): Collection
    {
        foreach ([
            ['Card A', 6000, 22.9, 180], ['Card B', 3500, 18, 105],
            ['Car', 15630, 5.9, 425], ['Mortgage', 285000, 4.25, 1450],
        ] as [$name, $balance, $apr, $minimum]) {
            DebtAccount::factory()->for($this->user)->create([
                'name' => $name, 'balance' => $balance, 'apr_pct' => $apr, 'minimum_payment' => $minimum,
            ]);
        }

        return DebtAccount::forUser()->open()->orderByDesc('apr_pct')->get();
    }

    public function test_the_three_choices_trade_interest_for_cash(): void
    {
        $settings = DebtPlanSetting::create(['monthly_pool' => 2450]);
        $choices = app(RolloverComparison::class)->of($this->household(), $settings);
        [$all, $high, $none] = $choices['rows'];

        $this->assertSame(['Card A', 'Card B'], $choices['high']);

        $this->assertSame('Aug 2028', $all['high_cleared_date']);
        $this->assertSame('Feb 2041', $all['debt_free_date']);
        $this->assertEqualsWithDelta(105183, $all['total_interest'], 1);
        $this->assertSame([], $all['freed']);
        $this->assertTrue($all['current']);

        $this->assertSame('Aug 2028', $high['high_cleared_date']);
        $this->assertSame('Jan 2055', $high['debt_free_date']);
        $this->assertEqualsWithDelta(206926, $high['total_interest'], 1);
        $this->assertSame([575.0, 1000.0], array_column($high['freed'], 'amount'));
        $this->assertSame('Sep 2028', $high['freed'][0]['date']);

        $this->assertEqualsWithDelta(157562, $none['total_interest'], 1);
        $this->assertSame('Jun 2048', $none['debt_free_date']);
        $this->assertNotSame([], $none['freed']);
    }

    public function test_a_finished_car_loan_still_rolls_into_the_cards(): void
    {
        $car = (new DebtAccount)->forceFill(['id' => 1, 'name' => 'Car', 'balance' => 900, 'apr_pct' => 5.9, 'minimum_payment' => 450]);
        $card = (new DebtAccount)->forceFill(['id' => 2, 'name' => 'Card', 'balance' => 6000, 'apr_pct' => 22.9, 'minimum_payment' => 180]);

        $result = app(DebtPayoffCalculator::class)->simulate(collect([$car, $card]), 'avalanche', minCascadeApr: 8, highRate: 8);

        // Month 4: the car is gone and its $450 is on the card.
        $this->assertSame(630.0, $result['schedule'][3]['payments'][2]);
        $this->assertSame(0.0, $result['schedule'][3]['idle']);
    }

    public function test_the_overview_says_which_debts_extra_reaches(): void
    {
        $this->household();
        DebtPlanSetting::create(['monthly_pool' => 2450]);

        $this->put('/debt-advisor/settings', ['rollover_to' => 'high'])->assertRedirect('/debt-advisor');

        $this->get('/debt-advisor')->assertOk()
            ->assertSee('Where should finished payments go?')
            ->assertSeeInOrder(['Put anything extra toward', 'Card A', 'Card B'])
            ->assertSee('Your choice');

        // One card above the rate: the car is never named as next.
        $this->put('/debt-advisor/settings', ['high_interest_apr' => 20]);
        $this->get('/debt-advisor')->assertOk()->assertSee('The rest get their regular payment.');

        // None above it: the money set aside past the minimums is not being paid.
        $this->put('/debt-advisor/settings', ['high_interest_apr' => 30]);
        $this->get('/debt-advisor')->assertOk()
            ->assertSee('None of these charge 30% or more')
            ->assertSee('$290.00 of it', false);
    }

    public function test_the_rate_starts_at_eight_or_the_limit_already_saved(): void
    {
        $this->assertSame(8.0, DebtPlanSetting::highInterestRate());

        $settings = DebtPlanSetting::create(['min_cascade_apr' => 6.5]);
        $this->assertSame(6.5, DebtPlanSetting::highInterestRate());
        $this->assertSame(RolloverScope::HighInterest, $settings->scope());
    }

    public function test_changing_the_rate_moves_the_plans_that_follow_it(): void
    {
        DebtPlanSetting::create([]);
        $follows = DebtPlan::create(['name' => 'Follows', 'strategy' => 'avalanche', 'rollover' => true, 'min_cascade_apr' => 8]);
        $own = DebtPlan::create(['name' => 'Own', 'strategy' => 'avalanche', 'rollover' => true, 'min_cascade_apr' => 5]);
        $every = DebtPlan::create(['name' => 'Every', 'strategy' => 'avalanche', 'rollover' => true, 'min_cascade_apr' => 0]);

        $this->put('/debt-advisor/settings', ['high_interest_apr' => 10])->assertRedirect('/debt-advisor');

        $this->assertSame('10.0000', $follows->refresh()->min_cascade_apr);
        $this->assertSame('5.0000', $own->refresh()->min_cascade_apr);
        $this->assertSame('0.0000', $every->refresh()->min_cascade_apr);
        // The course itself was on every debt, and a rate alone does not change that.
        $this->assertSame(RolloverScope::All, DebtPlanSetting::firstOrFail()->scope());
    }

    public function test_a_rate_of_zero_is_refused(): void
    {
        $this->put('/debt-advisor/settings', ['high_interest_apr' => 0])->assertSessionHasErrors('high_interest_apr');
    }

    public function test_the_savings_advice_uses_the_same_rate(): void
    {
        DebtAccount::factory()->for($this->user)->create([
            'name' => 'Loan', 'balance' => 4000, 'apr_pct' => 11, 'minimum_payment' => 120,
        ]);

        $this->assertSame('Loan', EmergencyLadder::read()->debt()?->name);

        $this->put('/debt-advisor/settings', ['high_interest_apr' => 15]);
        $this->assertNull(EmergencyLadder::read()->debt());
        $this->assertSame(LadderStage::NoFund, EmergencyLadder::read()->stage);
    }

    public function test_the_overview_choices_need_two_debts(): void
    {
        DebtAccount::factory()->for($this->user)->create(['name' => 'Only', 'balance' => 4000, 'apr_pct' => 11, 'minimum_payment' => 120]);

        $this->get('/debt-advisor')->assertOk()->assertDontSee('id="rollover-choices"', false);
    }
}
