<?php

namespace Tests\Feature;

use App\Enums\CashFlow;
use App\Enums\RolloverScope;
use App\Guidance\Rules\DebtBudgetSurplusRule;
use App\Mcp\Figures\DebtFigures;
use App\Models\Budget;
use App\Models\Category;
use App\Models\DebtAccount;
use App\Models\DebtPlan;
use App\Models\DebtPlanSetting;
use App\Models\User;
use App\Services\DebtBudgetReconciler;
use App\Services\DebtPlanProjector;
use App\Services\OfferAnalyzer;
use App\Services\PaymentCapacityService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * A loan kept to its regular payment: on its own schedule, on top of the
 * monthly amount. The regular-payment rule in docs/debt-rules.md.
 */
class RegularPaymentTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow('2026-12-31');
        $this->user = $this->signIn();
    }

    private function debt(string $name, float $balance, float $apr, float $minimum, array $with = []): DebtAccount
    {
        return DebtAccount::create($with + [
            'name' => $name, 'balance' => $balance, 'apr_pct' => $apr, 'minimum_payment' => $minimum,
        ]);
    }

    private function mortgage(array $with = []): DebtAccount
    {
        return $this->debt('Mortgage', 285000, 4.25, 1450, $with + ['regular_payment_only' => true]);
    }

    /** @return array<string, mixed> */
    private function course(array $settings): array
    {
        return app(DebtPlanProjector::class)
            ->project(null, DebtAccount::forUser()->open()->get(), new DebtPlanSetting($settings));
    }

    public function test_a_mortgage_never_moves_a_cards_date(): void
    {
        $this->debt('Visa', 6000, 22.9, 180);
        $without = $this->course(['monthly_pool' => 600]);

        $mortgage = $this->mortgage();

        foreach (RolloverScope::cases() as $scope) {
            $course = $this->course(['monthly_pool' => 600] + $scope->columns(8));

            $this->assertSame($without['debt_free_date'], $course['debt_free_date']);
            $this->assertSame($without['total_interest'], $course['total_interest']);
            $this->assertSame($without['total_paid'], $course['total_paid']);
            $this->assertSame(600.0, $course['monthly_total']);
        }

        $this->assertTrue($course['leaves_loans']);
        $this->assertSame(1450.0, $course['kept_monthly']);
        $this->assertSame(1450.0, $course['schedule'][0]['payments'][$mortgage->id]);

        // On its own, the loan ends when it always would have.
        $mortgage->update(['regular_payment_only' => false]);
        DebtAccount::where('name', 'Visa')->delete();
        $this->assertSame($this->course([])['debt_free_date'], $course['kept'][0]['date']);
    }

    public function test_a_finished_loan_frees_its_payment_for_the_other_debts(): void
    {
        $this->debt('Visa', 20000, 22.9, 450);
        $this->debt('Car', 1200, 5.9, 425, ['regular_payment_only' => true]);

        $rolls = $this->course(['monthly_pool' => 500]);
        $stops = $this->course(['monthly_pool' => 500, 'rollover' => false]);

        $car = $rolls['kept'][0];
        $this->assertSame(3, $car['month']);

        // In its last month the part it does not need joins too.
        $visa = DebtAccount::where('name', 'Visa')->value('id');
        $last = $rolls['schedule'][2]['payments'];
        $this->assertEqualsWithDelta(925, array_sum($last), 0.02);
        $this->assertSame(925.0, $rolls['schedule'][3]['payments'][$visa]);

        $this->assertSame(500.0, $stops['schedule'][3]['payments'][$visa]);
        $this->assertSame(425.0, $stops['schedule'][3]['idle']);
        $this->assertLessThan($stops['months'], $rolls['months']);
    }

    public function test_with_only_kept_loans_the_last_one_is_the_answer(): void
    {
        $this->debt('Car', 15630, 5.9, 425, ['regular_payment_only' => true]);
        $this->mortgage();

        $course = $this->course([]);

        $this->assertTrue($course['only_kept']);
        $this->assertFalse($course['leaves_loans']);
        $this->assertSame(collect($course['kept'])->firstWhere('name', 'Mortgage')['date'], $course['debt_free_date']);

        foreach (['/debt-advisor', '/debt-advisor/debts', '/debt-advisor/plans', '/dashboard'] as $page) {
            $this->get($page)->assertOk();
        }
        $this->get('/debt-advisor')->assertSee('Debt-free')->assertDontSee('planSettingsForm');
    }

    public function test_the_overview_leads_with_the_debts_being_paid_down(): void
    {
        $this->debt('Visa', 6000, 22.9, 180);
        $this->mortgage();
        DebtPlanSetting::create(['monthly_pool' => 600]);

        $this->get('/debt-advisor')->assertOk()
            ->assertSee('Paid down by')
            ->assertSee('data-kept-loans', false)
            ->assertSee('$2,050.00')
            ->assertSee('Your regular payments of $1,450.00/mo are paid on top of this.');
        $this->get('/debt-advisor/debts')->assertOk()->assertSee('regular payment only');
        $this->get('/debt-advisor/plans')->assertOk();
        $this->get('/dashboard')->assertOk();
    }

    public function test_escrow_in_the_mortgage_line_is_not_spare(): void
    {
        $housing = Category::factory()->for($this->user)->create(['cash_flow' => CashFlow::Expense]);
        $cards = Category::factory()->for($this->user)->create(['cash_flow' => CashFlow::Expense]);
        Budget::create(['category_id' => $housing->id, 'year' => 2026, 'amount' => 1900 * 12]);
        Budget::create(['category_id' => $cards->id, 'year' => 2026, 'amount' => 300 * 12]);
        $this->debt('Visa', 6000, 22.9, 180, ['category_id' => $cards->id]);
        $mortgage = $this->mortgage(['category_id' => $housing->id]);
        DebtPlanSetting::create(['monthly_pool' => 300]);

        $debts = DebtAccount::forUser()->open()->get();
        $budget = app(DebtBudgetReconciler::class)->forUser($debts);
        $capacity = app(PaymentCapacityService::class)->for($debts);

        $this->assertSame(120.0, $budget['surplus']);
        $this->assertSame(450.0, collect($budget['categories'])->firstWhere('id', $housing->id)['beyond']);
        $this->assertSame(180.0, $capacity->committed);
        $this->assertSame(300.0, $capacity->budgetCeiling());
        // The $300 for cards is already in the plan, so there is nothing to nag about.
        $this->assertNull(app(DebtBudgetSurplusRule::class)->evaluate($this->user));
        $this->get('/debt-advisor/debts')->assertOk()->assertDontSee('Raise it to your');

        // A line short of the payment is still short.
        Budget::where('category_id', $housing->id)->update(['amount' => 1200 * 12]);
        $this->assertSame(130.0, app(DebtBudgetReconciler::class)->forUser($debts)['shortfall']);
        $this->assertSame(1450.0, (float) $mortgage->minimum_payment);
    }

    public function test_ticking_the_box_takes_the_payment_out_of_a_typed_amount_and_back(): void
    {
        $this->debt('Visa', 6000, 22.9, 180);
        $mortgage = $this->mortgage(['regular_payment_only' => false]);
        $settings = DebtPlanSetting::create(['monthly_pool' => 2050]);
        $plan = DebtPlan::create(['name' => 'More', 'strategy' => 'avalanche', 'monthly_pool' => 2500]);
        $post = ['name' => 'Mortgage', 'balance' => 285000, 'apr_pct' => 4.25, 'minimum_payment' => 1450];

        $this->put("/debts/{$mortgage->id}", $post + ['regular_payment_only' => 1])
            ->assertSessionHas('status', fn (string $status) => str_contains($status, 'is now $600.00'));
        $this->assertSame(600.0, $settings->refresh()->pool());
        $this->assertSame(1050.0, $plan->refresh()->pool());

        // Saved again, nothing moves twice.
        $this->put("/debts/{$mortgage->id}", $post + ['regular_payment_only' => 1])->assertSessionHas('status', 'Debt updated.');
        $this->assertSame(600.0, $settings->refresh()->pool());

        $this->put("/debts/{$mortgage->id}", $post + ['regular_payment_only' => 0]);
        $this->assertSame(2050.0, $settings->refresh()->pool());
    }

    public function test_the_offer_analyzer_still_pays_down_a_loan_it_is_asked_about(): void
    {
        $car = $this->debt('Car', 15630, 5.9, 425, ['regular_payment_only' => true]);
        $debts = collect([$car]);

        $analysis = app(OfferAnalyzer::class)->analyze($debts, [
            'name' => null, 'offer_kind' => 'balance_transfer', 'fee_pct' => 3, 'promo_months' => 15, 'promo_apr_pct' => 0,
            'goto_apr_pct' => 20, 'sources' => [['debt_id' => $car->id, 'amount' => null]],
        ], app(PaymentCapacityService::class)->for($debts, $debts));

        $this->assertSame(425.0, $analysis['stay_now']['monthly_total']);
        $this->assertSame([], $analysis['stay_now']['kept']);
    }

    public function test_the_assistant_sees_the_loan_apart(): void
    {
        $this->debt('Visa', 6000, 22.9, 180);
        $this->mortgage();

        $course = app(DebtFigures::class)->overview()['course'];

        $this->assertSame('Mortgage', $course['on_regular_payments'][0]['name']);
        $this->assertSame(['Visa'], array_column($course['payoff_order'], 'name'));
    }

    public function test_a_loan_whose_payment_misses_its_interest_says_what_it_needs(): void
    {
        $this->mortgage(['minimum_payment' => 900]);

        $course = $this->course([]);

        $this->assertTrue($course['never_pays_off']);
        $this->assertGreaterThan(100, $course['monthly_increase_needed']);
        // The monthly amount cannot fix a loan that is not in it.
        $this->get('/debt-advisor')->assertOk()->assertDontSee('Fix this');

        // Beside a debt being paid down it says so, and leaves that date alone.
        $this->debt('Visa', 6000, 22.9, 180);
        $this->assertFalse($this->course(['monthly_pool' => 600])['never_pays_off']);
        $this->get('/debt-advisor')->assertOk()->assertSee('never ends at this payment');
    }

    public function test_the_payoff_order_explanation_names_the_loan_left_out(): void
    {
        $this->debt('Visa', 6000, 22.9, 180);
        $this->debt('Store', 3000, 18, 90);
        $this->mortgage();

        $this->getJson('/explain/debt.payoff-order')->assertOk()
            ->assertSee('Mortgage is on the regular payment only');
    }

    public function test_closing_a_kept_loan_says_how_to_use_its_payment(): void
    {
        $this->debt('Visa', 6000, 22.9, 180);
        $car = $this->debt('Car', 400, 5.9, 425, ['regular_payment_only' => true]);
        DebtPlanSetting::create(['monthly_pool' => 600]);

        $this->post("/debts/{$car->id}/close", ['amount' => 400])
            ->assertSessionHas('status', fn (string $status) => str_contains($status, 'put its $425.00 payment toward your other debts'));
        $this->assertTrue($car->refresh()->isClosed());
    }
}
