<?php

namespace Tests\Feature;

use App\Enums\AssetClass;
use App\Models\PortfolioAccount;
use App\Models\PortfolioHolding;
use App\Models\PortfolioTarget;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The portfolio tool's pages and writes — docs/portfolio-rules.md. Every
 * account, symbol and figure is invented.
 */
class PortfolioTest extends TestCase
{
    use RefreshDatabase;

    private function account(User $user, array $extra = []): PortfolioAccount
    {
        return PortfolioAccount::factory()->create(['user_id' => $user->id] + $extra);
    }

    private function holding(PortfolioAccount $account, array $extra = []): PortfolioHolding
    {
        return PortfolioHolding::factory()->create(['user_id' => $account->user_id, 'portfolio_account_id' => $account->id] + $extra);
    }

    public function test_every_page_renders_with_nothing_and_with_holdings(): void
    {
        $user = $this->signIn();

        $this->get('/portfolio')->assertOk()->assertSee('No accounts yet');
        $this->get('/portfolio/accounts')->assertOk()->assertSee('Add an account');

        $account = $this->account($user, ['name' => 'Brokerage A', 'cash' => 500]);
        $this->holding($account, ['symbol' => 'TSTA', 'shares' => 55, 'price' => 100, 'target_pct' => 60]);
        $this->holding($account, ['symbol' => 'TSTB', 'sleeve' => 'Bonds', 'asset_class' => AssetClass::Bonds, 'shares' => 400, 'price' => 10, 'target_pct' => 35]);

        $this->get('/portfolio')->assertOk()
            ->assertSee('Brokerage A')
            ->assertSee('$10,000.00')
            ->assertSee('55.00%');
        $this->get("/portfolio/accounts/{$account->id}")->assertOk()
            ->assertSee('To get back to your targets')
            ->assertSee('Buy 5 shares')
            ->assertSee('Sell 50 shares')
            ->assertSee('+5.00 pts');
    }

    public function test_an_account_is_added_and_opens_on_its_worksheet(): void
    {
        $this->signIn();

        $response = $this->post('/portfolio/accounts', ['name' => 'Retirement Account 1', 'group_name' => 'Retirement', 'trade_threshold_pct' => '1.5', 'cash' => '$1,200.00']);

        $account = PortfolioAccount::query()->where('name', 'Retirement Account 1')->firstOrFail();
        $response->assertRedirect(route('portfolio.accounts.show', $account));
        $this->assertSame('1.50', $account->trade_threshold_pct);
        $this->assertSame('1200.00', $account->cash);

        $this->post('/portfolio/accounts', ['name' => 'Retirement Account 1'])
            ->assertSessionHasErrors(['name' => 'You already have an account with that name.']);
    }

    public function test_a_holding_is_added_edited_and_removed(): void
    {
        $user = $this->signIn();
        $account = $this->account($user);

        $this->post("/portfolio/accounts/{$account->id}/holdings", [
            'sleeve' => 'Stocks', 'asset_class' => 'stocks', 'symbol' => ' tsta ', 'name' => 'Test Stock Fund',
            'shares' => '12.5', 'price' => '$40.00', 'cost_per_share' => '', 'target_pct' => '50%', 'price_on' => '2026-12-01',
        ])->assertRedirect(route('portfolio.accounts.show', $account));

        $holding = PortfolioHolding::query()->firstOrFail();
        $this->assertSame('TSTA', $holding->symbol);
        $this->assertSame('50.0000', $holding->target_pct);
        $this->assertNull($holding->cost_per_share);

        $this->put("/portfolio-holdings/{$holding->id}", [
            'sleeve' => 'Stocks', 'asset_class' => 'stocks', 'symbol' => 'TSTA', 'name' => 'Test Stock Fund',
            'shares' => '20', 'price' => '41', 'target_pct' => '0',
        ])->assertRedirect();
        $this->assertSame('0.0000', $holding->fresh()->target_pct);

        // A zero target is the sell list.
        $this->get("/portfolio/accounts/{$account->id}")->assertSee('Sell list')->assertSee('Sell all 20 shares');

        // Sold in full means the fraction of a share too.
        $holding->fresh()->update(['shares' => 12.5]);
        $this->get("/portfolio/accounts/{$account->id}")->assertSee('Sell all 12.5 shares');

        $this->delete("/portfolio-holdings/{$holding->id}")->assertRedirect();
        $this->assertSame(0, PortfolioHolding::query()->count());
    }

    public function test_a_gain_is_shown_without_stray_template_text(): void
    {
        $user = $this->signIn();
        $account = $this->account($user);
        $this->post("/portfolio/accounts/{$account->id}/holdings", [
            'sleeve' => 'Stocks', 'asset_class' => 'stocks', 'name' => 'Test Stock Fund',
            'shares' => '10', 'price' => '120', 'cost_per_share' => '100', 'target_pct' => '50',
        ])->assertRedirect();

        $this->get("/portfolio/accounts/{$account->id}")
            ->assertSee('$200.00')->assertSee('+20.00%')->assertDontSee('@else')->assertDontSee('@endif');
    }

    public function test_a_holding_needs_a_price_and_a_target_within_bounds(): void
    {
        $user = $this->signIn();
        $account = $this->account($user);

        $this->post("/portfolio/accounts/{$account->id}/holdings", [
            'sleeve' => 'Stocks', 'asset_class' => 'stocks', 'name' => 'Test Fund', 'shares' => '1', 'price' => '0', 'target_pct' => '120',
        ])->assertSessionHasErrors(['price', 'target_pct']);

        $this->assertSame(0, PortfolioHolding::query()->count());
    }

    public function test_the_target_mix_is_saved_and_cleared(): void
    {
        $user = $this->signIn();
        $account = $this->account($user);
        $this->holding($account, ['shares' => 90, 'price' => 100, 'target_pct' => 90]);
        $this->holding($account, ['symbol' => 'TSTB', 'asset_class' => AssetClass::Bonds, 'sleeve' => 'Bonds', 'shares' => 100, 'price' => 10, 'target_pct' => 10]);

        $this->put('/portfolio/target', ['stocks_pct' => '80'])->assertRedirect(route('portfolio.index'));
        $this->assertSame('80.00', PortfolioTarget::query()->firstOrFail()->stocks_pct);

        // 9,000 of 10,000 in stocks against 80%: sell 1,000.
        $this->get('/portfolio')->assertSee('sell about')->assertSee('$1,000');

        $this->put('/portfolio/target', ['stocks_pct' => ''])->assertRedirect();
        $this->assertSame(0, PortfolioTarget::query()->count());
    }

    public function test_a_symbol_in_two_accounts_is_listed_on_the_overview(): void
    {
        $user = $this->signIn();
        $this->holding($this->account($user, ['name' => 'Brokerage A']), ['symbol' => 'TSTA']);
        $this->holding($this->account($user, ['name' => 'Retirement Account 1']), ['symbol' => 'tsta']);

        $this->get('/portfolio')->assertSee('Held in more than one account')->assertSee('TSTA</span> is in Brokerage A, Retirement Account 1', false);
    }

    public function test_another_users_account_and_holdings_are_out_of_reach(): void
    {
        $this->signIn();
        $theirs = $this->account(User::factory()->create(), ['name' => 'Someone Else']);
        $holding = $this->holding($theirs);

        $this->get("/portfolio/accounts/{$theirs->id}")->assertNotFound();
        $this->put("/portfolio/accounts/{$theirs->id}", ['name' => 'Mine now'])->assertNotFound();
        $this->delete("/portfolio/accounts/{$theirs->id}")->assertNotFound();
        $this->post("/portfolio/accounts/{$theirs->id}/holdings", ['sleeve' => 'S', 'asset_class' => 'stocks', 'name' => 'X', 'shares' => 1, 'price' => 1, 'target_pct' => 1])->assertNotFound();
        $this->put("/portfolio-holdings/{$holding->id}", ['sleeve' => 'S', 'asset_class' => 'stocks', 'name' => 'X', 'shares' => 1, 'price' => 1, 'target_pct' => 1])->assertNotFound();
        $this->delete("/portfolio-holdings/{$holding->id}")->assertNotFound();

        $this->assertSame('Someone Else', $theirs->fresh()->name);
        $this->assertNotNull($holding->fresh());
    }

    public function test_deleting_an_account_removes_its_holdings(): void
    {
        $user = $this->signIn();
        $account = $this->account($user);
        $this->holding($account);

        $this->delete("/portfolio/accounts/{$account->id}")->assertRedirect(route('portfolio.accounts'));
        $this->assertSame(0, PortfolioHolding::query()->count());
    }
}
