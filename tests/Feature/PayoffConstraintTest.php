<?php

namespace Tests\Feature;

use App\Models\DebtAccount;
use App\Models\User;
use App\Services\DebtPayoffCalculator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * The edit-debt modal's payoff-constraint block and the endpoint behind its
 * live sentence.
 *
 * The point being pinned is that the sentence quotes the *engine's* figure. A
 * pay-by date's only effect is the payment DebtPayoffCalculator commits, and
 * before this block existed that number never appeared anywhere the user could
 * see it.
 */
class PayoffConstraintTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->signIn();
    }

    public function test_the_modal_names_the_floor_and_the_deadline(): void
    {
        DebtAccount::factory()->for($this->user)->create([
            'name' => 'Visa', 'balance' => 3000, 'apr_pct' => 20, 'minimum_payment' => 90,
        ]);

        $this->get('/debt-advisor/debts')
            ->assertOk()
            ->assertSee('Add a payoff constraint')
            ->assertSee('Payoff constraint')
            ->assertSee('Stop at balance')
            ->assertSee('Reach it by')
            // The default the modal never used to state.
            ->assertSee('this debt is paid its minimum', false);
    }

    public function test_a_deadline_reports_the_payment_the_engine_commits(): void
    {
        $payBy = Carbon::today()->addMonths(12)->toDateString();

        $response = $this->postJson('/debts/requirement', [
            'balance' => 6000,
            'apr_pct' => 18,
            'minimum_payment' => 120,
            'pay_by_date' => $payBy,
        ])->assertOk();

        // The same debt run through the calculator directly must agree — that
        // agreement is the whole reason the figure is fetched rather than
        // recomputed in the browser.
        $expected = app(DebtPayoffCalculator::class)->payByRequirement(new DebtAccount([
            'balance' => 6000, 'apr_pct' => 18, 'minimum_payment' => 120, 'pay_by_date' => $payBy,
        ]));

        $response->assertJsonPath('required', $expected['required']);
        $response->assertJsonPath('committed', $expected['committed']);

        $this->assertGreaterThan(120, $expected['required']);
        $this->assertSame($expected['required'], $expected['committed']);
        $this->assertStringContainsString('/mo', $response->json('notice.text'));
    }

    public function test_a_deadline_the_minimum_already_meets_says_it_changes_nothing(): void
    {
        $response = $this->postJson('/debts/requirement', [
            'balance' => 500,
            'apr_pct' => 5,
            'minimum_payment' => 400,
            'pay_by_date' => Carbon::today()->addMonths(24)->toDateString(),
        ])->assertOk();

        $this->assertEqualsWithDelta(400.0, $response->json('committed'), 0.005);
        $this->assertStringContainsString('asks for nothing extra', $response->json('notice.text'));
    }

    public function test_a_target_without_a_date_never_raises_a_payment(): void
    {
        $response = $this->postJson('/debts/requirement', [
            'balance' => 4000,
            'apr_pct' => 12,
            'minimum_payment' => 100,
            'balance_target' => 1500,
        ])->assertOk();

        $this->assertNull($response->json('required'));
        $this->assertEqualsWithDelta(100.0, $response->json('committed'), 0.005);
        $this->assertStringContainsString('never raises a payment', $response->json('notice.text'));
    }

    /**
     * The one thing a reader cannot otherwise discover: a targeted debt is
     * counted as finished by the projection while it still owes the target.
     */
    public function test_a_target_carries_the_debt_free_caveat(): void
    {
        $response = $this->postJson('/debts/requirement', [
            'balance' => 4000,
            'apr_pct' => 12,
            'minimum_payment' => 100,
            'balance_target' => 1500,
        ])->assertOk();

        $this->assertStringContainsString('counts it as finished', $response->json('notice.caveat'));
    }

    public function test_no_constraint_reports_the_plain_default(): void
    {
        $response = $this->postJson('/debts/requirement', [
            'balance' => 4000, 'apr_pct' => 12, 'minimum_payment' => 100,
        ])->assertOk();

        $this->assertNull($response->json('notice.caveat'));
        $this->assertStringContainsString('No constraint set', $response->json('notice.text'));
    }

    /** The modal serves a debt that does not exist yet, so no id is posted. */
    public function test_the_endpoint_answers_for_an_unsaved_debt(): void
    {
        $this->assertSame(0, DebtAccount::query()->count());

        $this->postJson('/debts/requirement', [
            'balance' => 2000, 'apr_pct' => 10, 'minimum_payment' => 50,
        ])->assertOk();

        // Nothing was persisted by asking.
        $this->assertSame(0, DebtAccount::query()->count());
    }

    /**
     * A target above the balance is what the save rules reject outright, but
     * mid-typing it is simply not a constraint yet — answering with a 422 here
     * would blank the sentence every time someone types the first digit.
     */
    public function test_a_target_above_the_balance_reads_as_absent_rather_than_failing(): void
    {
        $response = $this->postJson('/debts/requirement', [
            'balance' => 1000, 'apr_pct' => 10, 'minimum_payment' => 50, 'balance_target' => 9000,
        ])->assertOk();

        $this->assertEqualsWithDelta(0.0, $response->json('target'), 0.005);
    }

    public function test_a_promotional_rate_lowers_what_the_deadline_demands(): void
    {
        $payBy = Carbon::today()->addMonths(12)->toDateString();
        $base = [
            'balance' => 6000, 'apr_pct' => 24, 'minimum_payment' => 100, 'pay_by_date' => $payBy,
        ];

        $plain = $this->postJson('/debts/requirement', $base)->assertOk()->json('required');
        $promo = $this->postJson('/debts/requirement', $base + [
            'promo_apr_pct' => 0,
            'promo_ends_on' => Carbon::today()->addMonths(12)->toDateString(),
        ])->assertOk()->json('required');

        $this->assertLessThan($plain, $promo);
    }

    public function test_the_endpoint_requires_authentication(): void
    {
        auth()->logout();

        $this->postJson('/debts/requirement', ['balance' => 100])->assertUnauthorized();
    }
}
