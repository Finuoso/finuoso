<?php

namespace Tests\Feature;

use App\Enums\AccountType;
use App\Guidance\Arrival;
use App\Models\Account;
use App\Models\DebtAccount;
use App\Models\InsuranceLineItem;
use App\Models\InsuranceScenario;
use App\Models\SavingsGoal;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * The arrival rule: a nudge's button lands on that record's modal, says why,
 * and the save it leads to says whether the suggestion is taken care of.
 * See docs/guidance-framework.md.
 */
class GuidanceArrivalTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->signIn();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function paidOff(string $name = 'Store Card'): DebtAccount
    {
        return DebtAccount::factory()->for($this->user)->create([
            'name' => $name, 'balance' => 0, 'minimum_payment' => 40,
        ]);
    }

    /** A linked card taking on $400 a month that models no charges — DebtGuidanceTest's card. */
    private function chargedCard(): DebtAccount
    {
        Carbon::setTestNow(Carbon::create(2026, 7, 15));

        $account = Account::factory()->for($this->user)->create([
            'type' => AccountType::CreditCard, 'starting_balance' => -6000,
        ]);

        foreach (['2026-01', '2026-02', '2026-03', '2026-04', '2026-05', '2026-06'] as $month) {
            Transaction::factory()->for($this->user)->for($account)->create([
                'date' => $month.'-10', 'amount' => -400,
            ]);
        }

        return DebtAccount::factory()->for($this->user)->create([
            'name' => 'Visa', 'account_id' => $account->id,
            'balance' => 6000, 'apr_pct' => 19.99, 'minimum_payment' => 300,
        ]);
    }

    private function debtsUrl(string $key, ?int $target = null, ?string $focus = null): string
    {
        return Arrival::url(route('debt-advisor.debts'), $key, $target, $focus);
    }

    // ---- the URL ----------------------------------------------------------

    public function test_url_and_parse_round_trip(): void
    {
        $url = Arrival::url('http://localhost/debt-advisor/debts', 'debt-paid-off', 7, 'closeout');

        $this->assertSame([
            'path' => '/debt-advisor/debts',
            'guidance' => 'debt-paid-off',
            'target' => '7',
            'focus' => 'closeout',
        ], Arrival::parse($url));

        $this->assertNull(Arrival::parse('http://localhost/debt-advisor/debts'));
        $this->assertStringContainsString('&guidance=x', Arrival::url('http://localhost/a?year=2026', 'x'));
    }

    // ---- landing ----------------------------------------------------------

    public function test_a_paid_off_debt_lands_on_its_close_out_modal(): void
    {
        $debt = $this->paidOff();

        $this->get($this->debtsUrl('debt-paid-off', $debt->id, 'closeout'))
            ->assertOk()
            ->assertSee('data-guidance-arrival="closeout"', false)
            ->assertDontSee('data-guidance-arrival="charges"', false)
            ->assertSee('id="guidanceArrivalNote"', false)
            ->assertSee('From your suggestions:', false)
            ->assertSee('Store Card is paid off')
            ->assertSee('name="from_guidance" value="debt-paid-off"', false)
            ->assertSee('name="from_guidance_target" value="'.$debt->id.'"', false);
    }

    public function test_a_charged_card_lands_on_its_edit_modal_with_the_help_topic(): void
    {
        $debt = $this->chargedCard();

        $this->get($this->debtsUrl('debt-charges-unmodelled', $debt->id, 'charges'))
            ->assertOk()
            ->assertSee('data-guidance-arrival="charges"', false)
            // A link aimed at the pop-out window, not the help modal, which
            // cannot open over the debt modal.
            ->assertSee(e(route('help.show', ['key' => 'debt-ongoing-charges', 'popout' => 1])), false)
            ->assertSee('target="finuoso-help"', false);
    }

    public function test_the_url_is_checked_against_the_nudge_not_trusted(): void
    {
        $debt = $this->paidOff();
        $other = DebtAccount::factory()->for($this->user)->create(['balance' => 900]);
        $stranger = DebtAccount::factory()->for(User::factory()->create())->create(['balance' => 0]);

        foreach ([
            $this->debtsUrl('debt-paid-off', $other->id, 'closeout'),     // not the debt the rule named
            $this->debtsUrl('debt-paid-off', $stranger->id, 'closeout'),  // somebody else's
            $this->debtsUrl('debt-paid-off', $debt->id, 'charges'),       // not the focus the rule named
            $this->debtsUrl('debt-charges-unmodelled', $debt->id, 'charges'), // a rule that is not firing
            $this->debtsUrl('no-such-rule', $debt->id, 'closeout'),
            route('debt-advisor.debts'),
        ] as $url) {
            $this->get($url)->assertOk()
                ->assertDontSee('data-guidance-arrival', false)
                ->assertDontSee('guidanceArrivalNote', false);
        }
    }

    public function test_a_nudge_for_another_page_does_not_arrive_here(): void
    {
        $goal = SavingsGoal::factory()->for($this->user)->create([
            'target_amount' => 1000, 'current_amount' => 1000, 'target_date' => now()->addMonths(2),
        ]);

        $this->get($this->debtsUrl('goal-reached', $goal->id, 'finish'))
            ->assertOk()
            ->assertDontSee('guidanceArrivalNote', false);
    }

    public function test_several_paid_off_debts_get_a_strip_and_highlighted_rows(): void
    {
        $this->paidOff('Store Card');
        $this->paidOff('Gas Card');

        $this->get($this->debtsUrl('debt-paid-off'))
            ->assertOk()
            ->assertSee('data-guidance-arrival-strip', false)
            ->assertSee('2 debts are paid off')
            ->assertSee('class="table-warning"', false)
            ->assertDontSee('data-guidance-arrival="', false);
    }

    public function test_a_funded_goal_lands_on_its_finish_modal(): void
    {
        $goal = SavingsGoal::factory()->for($this->user)->create([
            'name' => 'New Roof', 'target_amount' => 9000, 'current_amount' => 9000,
            'target_date' => now()->addMonths(3),
        ]);

        $this->get(Arrival::url(route('savings-goals.index'), 'goal-reached', $goal->id, 'finish'))
            ->assertOk()
            ->assertSee('data-guidance-arrival="finish"', false)
            ->assertSee('New Roof is fully funded');
    }

    public function test_a_scenario_without_an_insured_lands_on_its_edit_modal(): void
    {
        $scenario = InsuranceScenario::factory()->for($this->user)->create([
            'name' => 'If Sam dies', 'insured_id' => null,
        ]);
        InsuranceLineItem::factory()->for($this->user)->for($scenario, 'scenario')
            ->costAtDeath()->create(['base_amount' => 100000]);

        $this->get(Arrival::url(route('insurance.scenarios.index'), 'insurance-no-insured', $scenario->id, 'insured'))
            ->assertOk()
            ->assertSee('data-guidance-arrival="insured"', false)
            ->assertSee('If Sam dies does not say who it is about');
    }

    // ---- closing the loop -------------------------------------------------

    public function test_closing_the_debt_says_the_suggestion_is_taken_care_of(): void
    {
        $debt = $this->paidOff();

        $this->post(route('debts.close', $debt), [
            'amount' => 0, 'from_guidance' => 'debt-paid-off', 'from_guidance_target' => $debt->id,
        ])->assertSessionHas('status', 'Store Card is paid off. That suggestion is taken care of.');
    }

    public function test_another_like_it_is_named_rather_than_claimed_done(): void
    {
        $first = $this->paidOff('Store Card');
        $this->paidOff('Gas Card');

        $this->post(route('debts.close', $first), [
            'amount' => 0, 'from_guidance' => 'debt-paid-off', 'from_guidance_target' => $first->id,
        ])->assertSessionHas(
            'status',
            'Store Card is paid off. That one is done. Another is waiting in your suggestions: Gas Card is paid off.',
        );
    }

    public function test_a_save_that_did_not_answer_it_claims_nothing(): void
    {
        $debt = $this->chargedCard();

        $this->put(route('debts.update', $debt), [
            'name' => 'Visa', 'balance' => 6000, 'apr_pct' => 19.99, 'minimum_payment' => 300,
            'account_id' => $debt->account_id,
            'from_guidance' => 'debt-charges-unmodelled', 'from_guidance_target' => $debt->id,
        ])->assertSessionHas('status', 'Debt updated.');
    }

    public function test_setting_the_charges_takes_care_of_it(): void
    {
        $debt = $this->chargedCard();

        $this->put(route('debts.update', $debt), [
            'name' => 'Visa', 'balance' => 6000, 'apr_pct' => 19.99, 'minimum_payment' => 300,
            'account_id' => $debt->account_id,
            'charge_basis' => 400, 'charge_pct' => 100, 'charge_stat' => 'median',
            'from_guidance' => 'debt-charges-unmodelled', 'from_guidance_target' => $debt->id,
        ])->assertSessionHas('status', 'Debt updated. That suggestion is taken care of.');
    }

    public function test_an_ordinary_save_is_untouched(): void
    {
        $debt = $this->paidOff();

        $this->post(route('debts.close', $debt), ['amount' => 0])
            ->assertSessionHas('status', 'Store Card is paid off.');

        $this->post(route('debts.close', $this->paidOff('Gas Card')), [
            'amount' => 0, 'from_guidance' => 'no-such-rule',
        ])->assertSessionHas('status', 'Gas Card is paid off.');
    }
}
