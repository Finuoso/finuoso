<?php

namespace Tests\Feature;

use App\Dashboard\WidgetRegistry;
use App\Enums\AccountType;
use App\Guidance\Rules\RetirementBalancesStaleRule;
use App\Guidance\Rules\SuggestNetWorthWidgetRule;
use App\Models\Account;
use App\Models\Asset;
use App\Models\DashboardWidget;
use App\Models\RetirementAccount;
use App\Models\RetirementPlan;
use App\Models\Transaction;
use App\Models\User;
use App\Services\TransferService;
use App\Services\UserDataExportService;
use App\Services\UserDataRestorer;
use App\Support\GlanceSnapshot;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A retirement account that is also one of the user's ledgers: the ledger link
 * rule in docs/retirement-rules.md.
 */
class RetirementLedgerLinkTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->signIn();
    }

    private function ledger(string $name, float $balance, AccountType $type = AccountType::Investment): Account
    {
        return Account::factory()->for($this->user)->create([
            'name' => $name, 'type' => $type, 'starting_balance' => $balance,
        ]);
    }

    private function fields(array $over = []): array
    {
        return $over + [
            'name' => 'Rollover IRA', 'balance' => 1, 'monthly_contribution' => 0,
            'employer_match_monthly' => 0, 'expected_return_pct' => 6,
        ];
    }

    private function worth(): array
    {
        return app(WidgetRegistry::class)->get('net-worth')->data(new DashboardWidget);
    }

    private function rule(string $class)
    {
        return app($class);
    }

    // ---- Net worth ---------------------------------------------------------

    public function test_two_linked_ledgers_are_each_counted_once(): void
    {
        $retirement = $this->ledger('Vanguard Retirement', 691782.77);
        $brokerage = $this->ledger('Schwab Brokerage', 299678.00);
        $this->ledger('Checking', 104687.31, AccountType::Checking);
        Asset::factory()->for($this->user)->create(['value' => 800000]);

        foreach ([$retirement, $brokerage] as $ledger) {
            $this->post('/retirement-accounts', $this->fields(['name' => $ledger->name, 'account_id' => $ledger->id]))
                ->assertSessionHasNoErrors()->assertRedirect('/retirement/accounts');
        }

        $worth = $this->worth();
        $this->assertSame(1896148.08, $worth['net_worth']);
        $this->assertSame(991460.77, $worth['retirement_total']);
        $this->assertSame(104687.31, $worth['account_total']);

        // The phone and the assistant read the same figures.
        $glance = app(GlanceSnapshot::class)->data()['net_worth'];
        $this->assertSame(['1896148.08', '104687.31', '991460.77'], [$glance['total'], $glance['accounts'], $glance['retirement']]);
    }

    public function test_two_holdings_with_the_same_balance_are_both_counted_when_only_one_is_linked(): void
    {
        $linked = $this->ledger('Fidelity IRA', 50000);
        $this->ledger('Fidelity Brokerage', 50000);
        RetirementAccount::factory()->for($this->user)->create(['account_id' => $linked->id, 'balance' => 50000]);
        RetirementAccount::factory()->for($this->user)->create(['name' => 'Old 401(k)', 'balance' => 50000]);

        $worth = $this->worth();
        $this->assertSame([50000.0, 100000.0, 150000.0], [$worth['account_total'], $worth['retirement_total'], $worth['net_worth']]);
    }

    public function test_paying_into_a_linked_ledger_moves_money_and_not_net_worth(): void
    {
        $checking = $this->ledger('Checking', 5000, AccountType::Checking);
        $ira = $this->ledger('IRA', 10000);
        RetirementAccount::factory()->for($this->user)->create(['account_id' => $ira->id, 'balance' => 10000]);

        app(TransferService::class)->create($checking, $ira, ['date' => today()->toDateString(), 'amount' => 500]);

        $worth = $this->worth();
        $this->assertSame([4500.0, 10500.0, 15000.0], [$worth['account_total'], $worth['retirement_total'], $worth['net_worth']]);
    }

    public function test_a_linked_ledger_below_zero_still_counts_what_it_reads(): void
    {
        $margin = $this->ledger('Margin account', -300);
        RetirementAccount::factory()->for($this->user)->create(['account_id' => $margin->id, 'balance' => 0]);

        $worth = $this->worth();
        $this->assertSame([-300.0, 0.0, -300.0], [$worth['account_total'], $worth['retirement_total'], $worth['net_worth']]);
    }

    public function test_a_linked_pair_is_one_kind_of_thing_to_the_widget_suggestion(): void
    {
        $ira = $this->ledger('IRA', 10000);
        RetirementAccount::factory()->for($this->user)->create(['account_id' => $ira->id]);
        $this->get('/dashboard')->assertOk();
        DashboardWidget::query()->delete();
        $rule = $this->rule(SuggestNetWorthWidgetRule::class);

        $this->assertStringContainsString('something else to set it against', (string) $rule->dormantReason($this->user));

        $this->ledger('Checking', 100, AccountType::Checking);
        $this->assertNull($rule->dormantReason($this->user));
    }

    // ---- Saving ------------------------------------------------------------

    public function test_a_posted_balance_is_ignored_while_linked(): void
    {
        $ira = $this->ledger('IRA', 1000);

        $this->post('/retirement-accounts', $this->fields(['account_id' => $ira->id, 'balance' => 999999]))
            ->assertSessionHasNoErrors();
        $account = RetirementAccount::sole();
        $this->assertSame('1000.00', $account->balance);

        // Editing the ledger moves nothing here until the account is saved.
        Transaction::factory()->for($this->user)->for($ira)->create(['amount' => 250.50]);
        $this->assertSame('1000.00', $account->refresh()->balance);

        $this->put("/retirement-accounts/{$account->id}", $this->fields(['account_id' => $ira->id, 'balance' => 7]))
            ->assertSessionHasNoErrors();
        $this->assertSame('1250.50', $account->refresh()->balance);

        // A form without the picker leaves the link standing, so the ledger answers.
        $this->put("/retirement-accounts/{$account->id}", $this->fields(['balance' => 7]))->assertSessionHasNoErrors();
        $this->assertSame([$ira->id, '1250.50'], [$account->refresh()->account_id, $account->balance]);

        // Unlinked, the balance is typed again.
        $this->put("/retirement-accounts/{$account->id}", $this->fields(['account_id' => '', 'balance' => 7]))->assertSessionHasNoErrors();
        $this->assertSame([null, '7.00'], [$account->refresh()->account_id, $account->balance]);
    }

    public function test_only_the_users_own_unlinked_investment_ledgers_can_be_linked(): void
    {
        $taken = $this->ledger('IRA', 1000);
        RetirementAccount::factory()->for($this->user)->create(['name' => 'Already here', 'account_id' => $taken->id]);
        $theirs = Account::factory()->create(['type' => AccountType::Investment]);

        foreach ([$taken->id, $theirs->id, $this->ledger('Checking', 5, AccountType::Checking)->id] as $id) {
            $this->post('/retirement-accounts', $this->fields(['account_id' => $id]))->assertSessionHasErrors('account_id');
        }

        $free = $this->ledger('Roth', 10);
        $this->user->settings()->updateOrCreate([], ['accounts_enabled' => false]);
        $this->user->unsetRelation('settings');
        $this->post('/retirement-accounts', $this->fields(['account_id' => $free->id]))->assertSessionHasErrors('account_id');

        $this->assertSame(1, RetirementAccount::count());
    }

    public function test_a_ledger_retyped_since_stays_linked_through_an_edit(): void
    {
        $ledger = $this->ledger('Old brokerage', 400);
        $account = RetirementAccount::factory()->for($this->user)->create(['account_id' => $ledger->id]);
        $ledger->update(['type' => AccountType::Other]);

        $this->get('/retirement/accounts')->assertOk()->assertSee('data-linked-account="'.$account->id.'"', false);
        $this->put("/retirement-accounts/{$account->id}", $this->fields(['account_id' => $ledger->id]))->assertSessionHasNoErrors();

        $this->assertSame([$ledger->id, '400.00'], [$account->refresh()->account_id, $account->balance]);
    }

    // ---- Losing the ledger -------------------------------------------------

    public function test_deleting_the_ledger_keeps_the_account_at_its_last_balance(): void
    {
        $ira = $this->ledger('IRA', 1000);
        $account = RetirementAccount::factory()->for($this->user)->create(['account_id' => $ira->id, 'balance' => 1000]);
        Transaction::factory()->for($this->user)->for($ira)->create(['amount' => 200]);
        $before = $this->worth()['net_worth'];

        $ira->delete();

        $this->assertSame([null, '1200.00'], [$account->refresh()->account_id, $account->balance]);
        $worth = $this->worth();
        $this->assertSame([0.0, 1200.0, $before], [$worth['account_total'], $worth['retirement_total'], $worth['net_worth']]);
    }

    public function test_turning_accounts_off_releases_the_link(): void
    {
        $ira = $this->ledger('IRA', 1234.56);
        $account = RetirementAccount::factory()->for($this->user)->create(['name' => 'My IRA', 'account_id' => $ira->id, 'balance' => 5]);
        $off = ['landing_page' => 'dashboard', 'accounts_enabled' => '0', 'cash_flow_terms' => 'cash_in_out'];

        $this->get('/settings/general')->assertOk()->assertSeeInOrder(['Retirement accounts', 'My IRA', '$1,234.56']);
        $this->put('/settings/general', $off)->assertSessionHasErrors('accounts_enabled');
        $this->put('/settings/general', $off + ['release_links' => '1'])->assertRedirect('/settings/general');

        $this->assertSame([null, '1234.56'], [$account->refresh()->account_id, $account->balance]);
        $this->assertModelExists($ira);
    }

    // ---- The planner offers what is already there --------------------------

    public function test_an_empty_planner_offers_each_investment_ledger(): void
    {
        RetirementPlan::factory()->for($this->user)->create();
        $retirement = $this->ledger('Vanguard Retirement', 691782.77);
        $this->ledger('Schwab Brokerage', 299678.00);
        $this->ledger('Everyday Checking', 10, AccountType::Checking);

        $this->get('/retirement')->assertOk()->assertSee('Nothing saved yet')
            ->assertSeeText('You already track 2 investment accounts in Finuoso');

        $page = $this->get('/retirement/accounts')->assertOk()
            ->assertSee('data-ledger-offers', false)
            ->assertSee('data-ledger="'.$retirement->id.'"', false)
            ->assertSee('data-balance="691782.77"', false)
            ->assertSee('data-name="Schwab Brokerage"', false)
            ->assertDontSee('data-name="Everyday Checking"', false);
        $page->assertSeeText('$299,678.00');

        // Offered, not done.
        $this->assertSame(0, RetirementAccount::count());
    }

    public function test_the_offer_goes_once_there_is_an_account_and_the_picker_stays(): void
    {
        $this->ledger('Schwab Brokerage', 299678.00);
        RetirementAccount::factory()->for($this->user)->create();

        $this->get('/retirement/accounts')->assertOk()
            ->assertDontSee('data-ledger-offers', false)
            ->assertSee('data-ledger-link', false);
    }

    public function test_without_investment_ledgers_the_planner_says_nothing_about_them(): void
    {
        RetirementPlan::factory()->for($this->user)->create();
        $this->ledger('Everyday Checking', 10, AccountType::Checking);

        $this->get('/retirement')->assertOk()->assertDontSeeText('You already track');
        $this->get('/retirement/accounts')->assertOk()
            ->assertDontSee('data-ledger-offers', false)
            ->assertDontSee('data-ledger-link', false);
    }

    // ---- Guidance ----------------------------------------------------------

    public function test_a_linked_account_is_stale_only_once_its_ledger_has_moved(): void
    {
        $ira = $this->ledger('IRA', 1000);
        $account = RetirementAccount::factory()->for($this->user)->create(['name' => 'My IRA', 'account_id' => $ira->id, 'balance' => 1000]);
        $account->forceFill(['updated_at' => now()->subMonths(14)])->saveQuietly();
        $rule = $this->rule(RetirementBalancesStaleRule::class);

        $this->assertNull($rule->evaluate($this->user));

        Transaction::factory()->for($this->user)->for($ira)->create(['amount' => 50]);
        $body = $rule->evaluate($this->user)->body;
        $this->assertStringContainsString('The ledger behind My IRA has moved since', $body);
        $this->assertStringNotContainsString('statements', $body);

        // An account with no ledger still needs a statement.
        $typed = RetirementAccount::factory()->for($this->user)->create(['name' => 'Pension']);
        $typed->forceFill(['updated_at' => now()->subMonths(14)])->saveQuietly();
        $this->assertStringContainsString('latest statements', $rule->evaluate($this->user)->body);
    }

    // ---- Export and restore ------------------------------------------------

    public function test_an_export_and_restore_keeps_the_link(): void
    {
        $ira = $this->ledger('Fidelity IRA', 5000);
        RetirementAccount::factory()->for($this->user)->create(['name' => 'My IRA', 'account_id' => $ira->id, 'balance' => 5000]);
        RetirementAccount::factory()->for($this->user)->create(['name' => 'Old 401(k)', 'balance' => 5000]);

        $response = app(UserDataExportService::class)->json($this->user);
        ob_start();
        $response->sendContent();
        $json = ob_get_clean();

        $to = $this->signIn(User::factory()->create());
        $restorer = app(UserDataRestorer::class);
        $restorer->restore($to, $restorer->read($json));

        $restored = Account::query()->where('user_id', $to->id)->sole();
        $links = RetirementAccount::query()->where('user_id', $to->id)->orderBy('name')->pluck('account_id', 'name')->all();
        $this->assertSame(['My IRA' => $restored->id, 'Old 401(k)' => null], $links);
        $this->assertSame(10000.0, $this->worth()['net_worth']);
    }
}
