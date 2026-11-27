<?php

namespace Tests\Feature;

use App\Enums\AccountType;
use App\Models\Account;
use App\Models\DebtAccount;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * The charge forecast's request half: what may be posted, what is composed
 * server-side, and the idempotence the charge-basis rule turns on.
 */
class DebtChargeForecastTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->signIn();
        Carbon::setTestNow(Carbon::create(2026, 7, 15));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function cardWithHistory(float $perMonth = 400, float $startingBalance = -6000): Account
    {
        $account = Account::factory()->for($this->user)->create([
            'type' => AccountType::CreditCard,
            'starting_balance' => $startingBalance,
        ]);

        foreach (['2026-01', '2026-02', '2026-03', '2026-04', '2026-05', '2026-06'] as $month) {
            Transaction::factory()->for($this->user)->for($account)->create([
                'date' => $month.'-10', 'amount' => -$perMonth,
            ]);
        }

        return $account;
    }

    private function debtPayload(Account $account, array $extra = []): array
    {
        return [
            'name' => 'Visa', 'balance' => 6000, 'apr_pct' => 19.99, 'minimum_payment' => 150,
            'account_id' => $account->id,
        ] + $extra;
    }

    // ---- the endpoint -----------------------------------------------------

    public function test_the_observation_endpoint_reads_the_card(): void
    {
        $account = $this->cardWithHistory();

        $this->getJson("/debts/charge-observation/{$account->id}")
            ->assertOk()
            ->assertJsonPath('observation.median', 400)
            ->assertJsonPath('observation.meaningful', true)
            ->assertJsonPath('observation.transactor', false)
            ->assertJsonCount(6, 'observation.months');
    }

    public function test_a_card_with_no_history_answers_with_no_observation(): void
    {
        $account = Account::factory()->for($this->user)->create(['type' => AccountType::CreditCard]);

        // Null rather than a forecast of zero, and the notice says which.
        $this->getJson("/debts/charge-observation/{$account->id}")
            ->assertOk()
            ->assertJsonPath('observation', null)
            ->assertJsonPath('notice.level', 'secondary');
    }

    public function test_another_users_account_cannot_be_observed(): void
    {
        $account = Account::factory()->for(User::factory())->create(['type' => AccountType::CreditCard]);

        $this->getJson("/debts/charge-observation/{$account->id}")->assertNotFound();
    }

    public function test_the_observation_endpoint_is_gated_on_accounts(): void
    {
        $account = $this->cardWithHistory();
        $this->put('/settings/general', [
            'landing_page' => 'dashboard',
            'accounts_enabled' => '0', 'cash_flow_terms' => 'cash_in_out',
        ])->assertSessionHasNoErrors();

        $this->getJson("/debts/charge-observation/{$account->id}")->assertNotFound();
    }

    // ---- composing the stored figure --------------------------------------

    public function test_the_dial_is_stored_as_dollars_with_its_working(): void
    {
        $account = $this->cardWithHistory();

        $this->post('/debts', $this->debtPayload($account, [
            'charge_basis' => 400, 'charge_pct' => 40, 'charge_stat' => 'median',
        ]))->assertRedirect('/debt-advisor/debts');

        $debt = DebtAccount::firstOrFail();

        $this->assertSame('160.00', $debt->monthly_charge);
        $this->assertSame(400.0, $debt->chargeDerivation()->basis);
        $this->assertSame(40, $debt->chargeDerivation()->pct);
        // Re-based, so the reading behind it is stored too and can be aged.
        $this->assertSame('2026-06-30', $debt->chargeDerivation()->observedOn);
        $this->assertCount(6, $debt->chargeDerivation()->months);
    }

    /**
     * **The charge-basis rule's enforcement.** Saving an untouched form writes
     * the number it read. Without the stored basis, "reduced to 40%" would be
     * re-applied to a fresh observation on every save, so a user who set 40%
     * and then actually cut their spending would watch the app trim another
     * 40% off the reduced figure — and again the next time.
     */
    public function test_saving_an_untouched_forecast_is_idempotent(): void
    {
        $account = $this->cardWithHistory();

        $this->post('/debts', $this->debtPayload($account, [
            'charge_basis' => 400, 'charge_pct' => 40, 'charge_stat' => 'median',
        ]));

        $debt = DebtAccount::firstOrFail();
        $this->assertSame('160.00', $debt->monthly_charge);

        // The user's spending really did fall to the planned level, so a fresh
        // reading of this card would now say $160 — and 40% of that would be
        // $64. Re-saving the same form must not do that.
        foreach (['2026-01', '2026-02', '2026-03', '2026-04', '2026-05', '2026-06'] as $month) {
            Transaction::factory()->for($this->user)->for($account)->create([
                'date' => $month.'-20', 'amount' => 240,
            ]);
        }

        $this->put("/debts/{$debt->id}", $this->debtPayload($account, [
            'charge_basis' => 400, 'charge_pct' => 40, 'charge_stat' => 'median',
        ]))->assertRedirect('/debt-advisor/debts');

        $this->assertSame('160.00', $debt->fresh()->monthly_charge);
        $this->assertSame(400.0, $debt->fresh()->chargeDerivation()->basis);
    }

    public function test_re_basing_re_reads_the_card(): void
    {
        $account = $this->cardWithHistory();

        $this->post('/debts', $this->debtPayload($account, [
            'charge_basis' => 400, 'charge_pct' => 100, 'charge_stat' => 'median',
        ]));
        $debt = DebtAccount::firstOrFail();

        // A different basis is what a "use this reading" click posts, and it is
        // the only thing that moves observed_on.
        $this->put("/debts/{$debt->id}", $this->debtPayload($account, [
            'charge_basis' => 250, 'charge_pct' => 100, 'charge_stat' => 'mean',
        ]));

        $this->assertSame('250.00', $debt->fresh()->monthly_charge);
        $this->assertSame('mean', $debt->fresh()->chargeDerivation()->stat->value);
    }

    public function test_a_posted_monthly_charge_is_ignored(): void
    {
        $account = $this->cardWithHistory();

        // The stored figure is composed from basis × pct, never accepted. The
        // same "the stored total is not trusted" rule the retirement spend
        // worksheet keeps.
        $this->post('/debts', $this->debtPayload($account, [
            'charge_basis' => 400, 'charge_pct' => 50, 'monthly_charge' => 9999,
        ]));

        $this->assertSame('200.00', DebtAccount::firstOrFail()->monthly_charge);
    }

    public function test_frozen_stores_a_real_zero_with_its_basis(): void
    {
        $account = $this->cardWithHistory();

        $this->post('/debts', $this->debtPayload($account, [
            'charge_basis' => 400, 'charge_pct' => 0, 'charge_stat' => 'median',
        ]));

        $debt = DebtAccount::firstOrFail();

        // Zero is the user saying they have stopped using the card, which is
        // different from the card not being modeled — the row renders it.
        $this->assertSame('0.00', $debt->monthly_charge);
        $this->assertNotNull($debt->charge_derivation);
        $this->assertTrue($debt->chargeDerivation()->isFrozen());
    }

    // ---- validation -------------------------------------------------------

    public function test_a_forecast_is_prohibited_without_a_linked_account(): void
    {
        $this->post('/debts', [
            'name' => 'Visa', 'balance' => 500, 'apr_pct' => 19.99, 'minimum_payment' => 60,
            'charge_basis' => 300, 'charge_pct' => 100,
        ])->assertSessionHasErrors('charge_basis');
    }

    public function test_a_forecast_is_prohibited_with_accounts_disabled(): void
    {
        $account = $this->cardWithHistory();
        $this->put('/settings/general', [
            'landing_page' => 'dashboard',
            'accounts_enabled' => '0', 'cash_flow_terms' => 'cash_in_out',
        ])->assertSessionHasNoErrors();

        $this->post('/debts', $this->debtPayload($account, ['charge_basis' => 300]))
            ->assertSessionHasErrors(['account_id', 'charge_basis']);
    }

    public function test_unlinking_a_debt_clears_its_forecast(): void
    {
        $account = $this->cardWithHistory();
        $this->post('/debts', $this->debtPayload($account, [
            'charge_basis' => 400, 'charge_pct' => 100,
        ]));
        $debt = DebtAccount::firstOrFail();
        $this->assertSame('400.00', $debt->monthly_charge);

        // A forecast is derived from a ledger account. Left behind, it would go
        // on lengthening every payoff date from a source the debt no longer
        // names.
        $this->put("/debts/{$debt->id}", [
            'name' => 'Visa', 'balance' => 6000, 'apr_pct' => 19.99, 'minimum_payment' => 150,
        ])->assertRedirect('/debt-advisor/debts');

        $this->assertNull($debt->fresh()->monthly_charge);
        $this->assertNull($debt->fresh()->charge_derivation);
    }

    // ---- the projections actually move ------------------------------------

    public function test_a_forecast_moves_the_payoff_date_on_the_overview(): void
    {
        $account = $this->cardWithHistory();
        $this->post('/debts', $this->debtPayload($account, ['minimum_payment' => 400]));
        $debt = DebtAccount::firstOrFail();

        $before = $this->get('/debt-advisor')->assertOk();

        $debt->update(['monthly_charge' => 150]);

        $after = $this->get('/debt-advisor')->assertOk();

        $this->assertNotSame($before->getContent(), $after->getContent());
    }

    public function test_charges_that_swallow_the_payment_name_both_levers(): void
    {
        $account = $this->cardWithHistory();
        $this->post('/debts', $this->debtPayload($account, ['minimum_payment' => 150]));
        DebtAccount::firstOrFail()->update(['monthly_charge' => 200]);

        $this->get('/debt-advisor')
            ->assertOk()
            ->assertSee('never paid off at this rate')
            ->assertSee('outpace the interest and what you keep charging')
            ->assertSee('of new charges on these cards', false);
    }
}
