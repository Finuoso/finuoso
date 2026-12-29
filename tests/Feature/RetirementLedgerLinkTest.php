<?php

namespace Tests\Feature;

use App\Dashboard\WidgetRegistry;
use App\Enums\AccountType;
use App\Guidance\Nudge;
use App\Guidance\Rules\RetirementBalancesStaleRule;
use App\Guidance\Rules\RetirementLedgerUnlinkedRule;
use App\Guidance\Rules\RetirementUnplannedRule;
use App\Guidance\Rules\SuggestNetWorthWidgetRule;
use App\Models\Account;
use App\Models\Asset;
use App\Models\DashboardWidget;
use App\Models\RetirementAccount;
use App\Models\RetirementPlan;
use App\Models\Transaction;
use App\Models\User;
use App\Services\GuidanceEvaluator;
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

    // ---- Entered in both places, and never linked --------------------------

    /** The Patel household: both investments typed into the planner as well. */
    private function patels(): array
    {
        $vanguard = $this->ledger('Vanguard Retirement', 691782.77);
        $schwab = $this->ledger('Schwab Brokerage', 299678.00);
        $this->ledger('Checking', 104687.31, AccountType::Checking);
        Asset::factory()->for($this->user)->create(['value' => 800000]);

        return [
            $vanguard, $schwab,
            RetirementAccount::factory()->for($this->user)->create(['name' => 'My 401(k)', 'balance' => 691782.77]),
            RetirementAccount::factory()->for($this->user)->create(['name' => 'Joint investments', 'balance' => 299678.00]),
        ];
    }

    private function unlinkedNudge(): ?Nudge
    {
        $evaluator = app(GuidanceEvaluator::class);
        $evaluator->forget($this->user);

        return $evaluator->for($this->user)->firstWhere('key', 'retirement-ledger-unlinked');
    }

    private function link(Account $ledger, RetirementAccount $account)
    {
        return $this->from('/retirement/accounts')->post('/retirement-accounts/link', [
            'account_id' => $ledger->id, 'retirement_account_id' => $account->id,
        ]);
    }

    public function test_accounts_entered_in_both_places_are_said_to_count_twice_until_linked(): void
    {
        [$vanguard, $schwab, $k401, $joint] = $this->patels();
        $this->assertSame(2887608.85, $this->worth()['net_worth']);

        $nudge = $this->unlinkedNudge();
        $this->assertSame('Net worth may count 2 investment accounts twice', $nudge->title);
        $this->assertStringContainsString('counts twice in your net worth until you link the two', $nudge->body);
        $this->assertStringContainsString('Schwab Brokerage and Vanguard Retirement are not linked', $nudge->body);
        $this->assertStringStartsWith(route('retirement.accounts'), $nudge->ctaUrl);

        $this->get('/retirement/accounts')->assertOk()
            ->assertSee('id="'.parse_url($nudge->ctaUrl, PHP_URL_FRAGMENT).'"', false)
            ->assertSee('data-unlinked-investments', false)
            ->assertSee('aria-label="Link Vanguard Retirement"', false)
            ->assertSee('aria-label="Link Schwab Brokerage"', false)
            ->assertDontSee('aria-label="Link Checking"', false);

        // One linked: the other is still said, by name.
        $this->link($vanguard, $k401)->assertSessionHasNoErrors()->assertRedirect('/retirement/accounts');
        $this->assertSame('Net worth may count Schwab Brokerage twice', $this->unlinkedNudge()->title);
        $this->get('/retirement/accounts')->assertOk()
            ->assertDontSee('aria-label="Link Vanguard Retirement"', false)
            ->assertSee('aria-label="Link Schwab Brokerage"', false);

        $this->link($schwab, $joint)->assertSessionHasNoErrors();
        $this->assertNull($this->unlinkedNudge());
        $this->assertSame(1896148.08, $this->worth()['net_worth']);
        $this->get('/retirement/accounts')->assertOk()->assertDontSee('data-unlinked-investments', false);
    }

    public function test_a_household_with_nothing_left_to_link_hears_nothing(): void
    {
        // A retirement account, and no investment ledger.
        $this->ledger('Checking', 500, AccountType::Checking);
        $pension = RetirementAccount::factory()->for($this->user)->create(['name' => 'Pension']);
        $this->assertNull($this->unlinkedNudge());
        $this->get('/retirement/accounts')->assertOk()->assertDontSee('data-unlinked-investments', false);

        // Every retirement account linked, beside a brokerage that is not one.
        $pension->update(['account_id' => $this->ledger('IRA', 1000)->id]);
        $this->ledger('Brokerage', 2000);
        $this->assertNull($this->unlinkedNudge());
        $this->get('/retirement/accounts')->assertOk()->assertDontSee('data-unlinked-investments', false);
    }

    public function test_the_unlinked_nudge_waits_for_a_retirement_account_and_goes_with_accounts_off(): void
    {
        $this->ledger('Brokerage', 2000);
        $rule = $this->rule(RetirementLedgerUnlinkedRule::class);
        $this->assertSame('once you add a retirement account', $rule->dormantReason($this->user));

        $account = RetirementAccount::factory()->for($this->user)->create();
        $this->assertNotNull($this->unlinkedNudge());

        $this->user->settings()->updateOrCreate([], ['accounts_enabled' => false]);
        $this->user->unsetRelation('settings');
        $this->assertNull($this->unlinkedNudge());
        $this->get('/retirement/accounts')->assertOk()->assertDontSee('data-unlinked-investments', false);
        $this->link(Account::sole(), $account)->assertNotFound();
    }

    public function test_two_holdings_with_the_same_balance_and_name_are_never_paired_by_the_app(): void
    {
        $ledger = $this->ledger('Fidelity', 50000);
        $twin = RetirementAccount::factory()->for($this->user)->create(['name' => 'Fidelity', 'balance' => 50000]);
        RetirementAccount::factory()->for($this->user)->create(['name' => 'Acme 401(k)', 'balance' => 7]);

        $this->assertNotNull($this->unlinkedNudge());
        $html = $this->get('/retirement/accounts')->assertOk()->getContent();

        // The picker opens on its placeholder and lists by name, twin or not.
        $list = substr($html, strpos($html, 'data-unlinked-investments'));
        $list = substr($list, 0, strpos($list, '</ul>'));
        $this->assertStringNotContainsString('selected', $list);
        $this->assertMatchesRegularExpression('/<option value="">Choose.*Acme 401\(k\).*Fidelity \(/s', $list);

        $this->assertNull($twin->refresh()->account_id);
        $this->assertNull($ledger->refresh()->retirementAccount);
        $this->assertSame(100007.0, $this->worth()['net_worth'], 'Both are counted until the reader says otherwise.');
    }

    public function test_linking_from_the_list_takes_the_balance_from_the_ledger(): void
    {
        $ira = $this->ledger('IRA', 1000);
        Transaction::factory()->for($this->user)->for($ira)->create(['amount' => 250.50]);
        $account = RetirementAccount::factory()->for($this->user)->create(['name' => 'Rollover', 'balance' => 7, 'monthly_contribution' => 300]);

        $this->link($ira, $account)->assertSessionHasNoErrors()
            ->assertSessionHas('status', 'IRA is linked to Rollover. Net worth counts it once.');

        $account->refresh();
        $this->assertSame([$ira->id, '1250.50', '300.00'], [$account->account_id, $account->balance, $account->monthly_contribution]);
    }

    public function test_the_list_links_only_the_users_own_unlinked_records(): void
    {
        $free = $this->ledger('Roth', 10);
        $mine = RetirementAccount::factory()->for($this->user)->create(['name' => 'Mine', 'balance' => 5]);
        $taken = $this->ledger('IRA', 1000);
        $linked = RetirementAccount::factory()->for($this->user)->create(['name' => 'Linked', 'account_id' => $taken->id]);
        $stranger = User::factory()->create();
        $theirLedger = Account::factory()->for($stranger)->create(['type' => AccountType::Investment]);
        $theirs = RetirementAccount::factory()->for($stranger)->create();

        foreach ([$taken, $theirLedger, $this->ledger('Checking', 5, AccountType::Checking)] as $ledger) {
            $this->link($ledger, $mine)->assertSessionHasErrors('account_id');
        }
        foreach ([$linked, $theirs] as $account) {
            $this->link($free, $account)->assertSessionHasErrors('retirement_account_id');
        }
        $this->post('/retirement-accounts/link', ['account_id' => $free->id])->assertSessionHasErrors('retirement_account_id');

        $this->assertSame([null, '5.00'], [$mine->refresh()->account_id, $mine->balance]);
        $this->assertSame($taken->id, $linked->refresh()->account_id);
        $this->assertNull($theirs->refresh()->account_id);
    }

    public function test_dismissing_the_nudge_quiets_it_until_another_ledger_turns_up(): void
    {
        $this->ledger('Brokerage', 2000);
        RetirementAccount::factory()->for($this->user)->create();
        $this->assertNotNull($this->unlinkedNudge());

        $this->putJson('/guidance/retirement-ledger-unlinked', ['action' => 'dismiss'])->assertOk();
        $this->assertNull($this->unlinkedNudge());
        // Dismissing answers for no ledger, so the list still asks.
        $this->get('/retirement/accounts')->assertOk()->assertSee('data-unlinked-investments', false);

        $this->ledger('Second brokerage', 10);
        $this->assertNotNull($this->unlinkedNudge());
    }

    public function test_linking_clears_the_cached_nudge(): void
    {
        [$vanguard, $schwab, $k401, $joint] = $this->patels();
        $showing = fn () => app(GuidanceEvaluator::class)->for($this->user)->contains('key', 'retirement-ledger-unlinked');
        $this->assertTrue($showing());

        // Once from the list and once from the account's own form.
        $this->link($vanguard, $k401);
        $this->assertTrue($showing());
        $this->put("/retirement-accounts/{$joint->id}", $this->fields(['name' => $joint->name, 'account_id' => $schwab->id]))
            ->assertSessionHasNoErrors();
        $this->assertFalse($showing());
    }

    // ---- Not for retirement ------------------------------------------------

    private function decline(Account $ledger)
    {
        return $this->from('/retirement/accounts')->post('/retirement-accounts/decline', ['account_id' => $ledger->id]);
    }

    private function accountFields(Account $account, array $over = []): array
    {
        return $over + [
            'name' => $account->name, 'type' => $account->type->value, 'starting_balance' => $account->starting_balance,
            'started_on' => $account->started_on->toDateString(), 'active' => 1, 'show_in_menu' => 1,
        ];
    }

    public function test_saying_a_ledger_is_not_for_retirement_settles_it_and_moves_no_figure(): void
    {
        [$vanguard, $schwab, $k401, $joint] = $this->patels();
        $joint->delete();
        $this->link($vanguard, $k401);
        RetirementAccount::factory()->for($this->user)->create(['name' => 'Pension', 'balance' => 0]);
        $before = $this->worth();
        $this->assertSame(1896148.08, $before['net_worth']);
        $this->assertNotNull($this->unlinkedNudge());

        $this->decline($schwab)->assertSessionHasNoErrors()->assertRedirect('/retirement/accounts');

        $this->assertNotNull($schwab->refresh()->not_for_retirement_at);
        $this->assertNull($this->unlinkedNudge());
        $this->assertSame($before, $this->worth());
        $this->get('/retirement/accounts')->assertOk()->assertDontSee('data-unlinked-investments', false);
        $this->get('/accounts')->assertOk()->assertSeeInOrder(['Schwab Brokerage', 'Not for retirement', 'Vanguard Retirement', 'In retirement planner']);

        // It stands: still quiet after the nudge's own yearly clock turns.
        $this->travel(13)->months();
        $this->assertNull($this->unlinkedNudge());
    }

    public function test_the_accounts_page_gives_and_takes_back_the_same_answer(): void
    {
        $brokerage = $this->ledger('Brokerage', 2000);
        RetirementAccount::factory()->for($this->user)->create();
        $showing = fn () => app(GuidanceEvaluator::class)->for($this->user)->contains('key', 'retirement-ledger-unlinked');
        $this->assertTrue($showing());

        // No forget between: the save itself drops the cached nudge.
        $this->put("/accounts/{$brokerage->id}", $this->accountFields($brokerage, ['not_for_retirement' => 1]))->assertSessionHasNoErrors();
        $this->assertFalse($showing());

        // A save that does not carry the box leaves the answer standing.
        $this->put("/accounts/{$brokerage->id}", $this->accountFields($brokerage, ['name' => 'Schwab']))->assertSessionHasNoErrors();
        $this->assertNotNull($brokerage->refresh()->not_for_retirement_at);

        $this->put("/accounts/{$brokerage->id}", $this->accountFields($brokerage, ['not_for_retirement' => 0]))->assertSessionHasNoErrors();
        $this->assertNull($brokerage->refresh()->not_for_retirement_at);
        $this->assertTrue($showing());
    }

    public function test_an_account_can_be_added_as_not_for_retirement_and_only_an_investment_one(): void
    {
        foreach (['Brokerage' => AccountType::Investment, 'Spare cash' => AccountType::Savings] as $name => $type) {
            $this->post('/accounts', [
                'name' => $name, 'type' => $type->value, 'starting_balance' => 5, 'started_on' => '2026-01-01',
                'active' => 1, 'not_for_retirement' => 1,
            ])->assertSessionHasNoErrors();
        }

        $answered = Account::query()->whereNotNull('not_for_retirement_at')->pluck('name')->all();
        $this->assertSame(['Brokerage'], $answered);
    }

    public function test_linking_takes_back_not_for_retirement_and_a_linked_ledger_cannot_say_it(): void
    {
        $brokerage = $this->ledger('Brokerage', 2000);
        $account = RetirementAccount::factory()->for($this->user)->create(['name' => 'Taxable']);
        $this->decline($brokerage)->assertSessionHasNoErrors();

        // The account's own picker still lists it, which is how a reader changes their mind.
        $this->put("/retirement-accounts/{$account->id}", $this->fields(['name' => 'Taxable', 'account_id' => $brokerage->id]))
            ->assertSessionHasNoErrors();
        $this->assertNull($brokerage->refresh()->not_for_retirement_at);

        $this->decline($brokerage)->assertSessionHasErrors('account_id');
        $this->put("/accounts/{$brokerage->id}", $this->accountFields($brokerage, ['not_for_retirement' => 1]));
        $this->assertNull($brokerage->refresh()->not_for_retirement_at);
        $this->assertSame([0.0, 2000.0], [$this->worth()['account_total'], $this->worth()['retirement_total']]);
    }

    public function test_adding_from_the_list_links_it_and_counts_it_once(): void
    {
        $brokerage = $this->ledger('Brokerage', 2000);
        RetirementAccount::factory()->for($this->user)->create(['name' => 'Pension', 'balance' => 500]);
        $this->get('/retirement/accounts')->assertOk()
            ->assertSee('data-mode="new" data-ledger="'.$brokerage->id.'"', false);

        $this->post('/retirement-accounts', $this->fields(['name' => 'Brokerage', 'account_id' => $brokerage->id]))->assertSessionHasNoErrors();

        $this->assertNull($this->unlinkedNudge());
        $worth = $this->worth();
        $this->assertSame([0.0, 2500.0, 2500.0], [$worth['account_total'], $worth['retirement_total'], $worth['net_worth']]);
    }

    public function test_an_empty_planner_stops_offering_what_is_not_for_retirement(): void
    {
        $brokerage = $this->ledger('Brokerage', 2000);
        $this->assertNotNull(app(RetirementUnplannedRule::class)->evaluate($this->user));
        $this->get('/retirement/accounts')->assertOk()->assertSee('data-ledger-offers', false)
            ->assertSee('aria-label="Brokerage is not for retirement"', false);

        $this->decline($brokerage)->assertSessionHasNoErrors();

        $this->assertNull(app(RetirementUnplannedRule::class)->evaluate($this->user));
        $this->get('/retirement/accounts')->assertOk()->assertDontSee('data-ledger-offers', false);
        $this->get('/retirement')->assertOk()->assertDontSeeText('You already track');
    }

    public function test_only_the_users_own_investment_ledgers_can_be_answered_for(): void
    {
        $theirs = Account::factory()->create(['type' => AccountType::Investment]);
        $checking = $this->ledger('Checking', 5, AccountType::Checking);
        foreach ([$theirs, $checking] as $ledger) {
            $this->decline($ledger)->assertSessionHasErrors('account_id');
            $this->assertNull($ledger->refresh()->not_for_retirement_at);
        }

        $mine = $this->ledger('Brokerage', 2000);
        $this->user->settings()->updateOrCreate([], ['accounts_enabled' => false]);
        $this->user->unsetRelation('settings');
        $this->decline($mine)->assertNotFound();
        $this->assertNull($mine->refresh()->not_for_retirement_at);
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
