<?php

namespace Tests\Feature;

use App\Models\PerformanceAccount;
use App\Models\PerformanceMonth;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The investment performance tool's pages and writes —
 * docs/investment-performance-rules.md. Every account name and figure is invented.
 */
class InvestmentPerformanceTest extends TestCase
{
    use RefreshDatabase;

    private int $year;

    protected function setUp(): void
    {
        parent::setUp();
        $this->year = (int) now()->year;
    }

    private function account(User $user, array $extra = []): PerformanceAccount
    {
        return PerformanceAccount::factory()->create(['user_id' => $user->id] + $extra);
    }

    private function month(PerformanceAccount $account, int $month, ?float $end, array $extra = []): PerformanceMonth
    {
        return PerformanceMonth::factory()->create([
            'user_id' => $account->user_id,
            'performance_account_id' => $account->id,
            'year' => $this->year,
            'month' => $month,
            'ending_balance' => $end,
        ] + $extra);
    }

    public function test_every_page_renders_with_nothing_and_with_figures(): void
    {
        $user = $this->signIn();

        $this->get('/investment-performance')->assertOk()->assertSee('No accounts yet');
        $this->get("/investment-performance/{$this->year}/months")->assertOk()->assertSee('No accounts yet');
        $this->get("/investment-performance/{$this->year}/accounts")->assertOk()->assertSee('Add an account');

        $account = $this->account($user, ['name' => 'Brokerage A', 'strategy' => 'Index funds']);
        $this->month($account, 1, 1155, ['starting_balance' => 1000, 'contributions' => 100]);
        $this->month($account, 2, 1270.5);

        $this->get('/investment-performance')->assertOk()
            ->assertSee('Brokerage A')->assertSee('Index funds')
            ->assertSee('$1,270.50')
            // Jan +5%, Feb +10%: chained, +15.5%.
            ->assertSee('+15.50%')
            ->assertSee('Year over year');
        $this->get("/investment-performance/{$this->year}/months?account={$account->id}")->assertOk()
            ->assertSee('Brokerage A in '.$this->year)
            ->assertSee('value="1155.00"', false)
            ->assertSee('+5.00%')->assertSee('+10.00%');
    }

    public function test_an_account_is_added_named_once_and_marked_a_benchmark(): void
    {
        $this->signIn();

        $this->post('/performance-accounts', ['name' => 'Model Portfolio', 'is_benchmark' => 1])
            ->assertRedirect()->assertSessionHas('status', 'Account added.');
        $this->assertTrue(PerformanceAccount::query()->where('name', 'Model Portfolio')->firstOrFail()->is_benchmark);

        $this->post('/performance-accounts', ['name' => 'Model Portfolio'])
            ->assertSessionHasErrors(['name' => 'You already have an account with that name.']);
    }

    public function test_saving_a_year_stores_months_carries_starts_and_drops_blank_months(): void
    {
        $user = $this->signIn();
        $account = $this->account($user);
        $stale = $this->month($account, 5, 999);

        $this->put("/investment-performance/{$this->year}/accounts/{$account->id}/months", [
            'months' => [
                1 => ['start' => '$1,000.00', 'contributions' => '100', 'end' => '1,155'],
                2 => ['end' => '1270.50', 'fees' => '2.50'],
                5 => ['start' => '', 'contributions' => '', 'fees' => '', 'withdrawals' => '', 'end' => ''],
            ],
        ])->assertRedirect(route('investment-performance.months', ['year' => $this->year, 'account' => $account->id]));

        $months = PerformanceMonth::query()->where('performance_account_id', $account->id)->orderBy('month')->get();
        $this->assertSame([1, 2], $months->pluck('month')->all());
        $this->assertSame('1000.00', $months[0]->starting_balance);
        $this->assertSame('1155.00', $months[0]->ending_balance);
        // February's start was left blank, so it is stored blank and carried.
        $this->assertNull($months[1]->starting_balance);
        $this->assertSame('2.50', $months[1]->fees);
        $this->assertNull(PerformanceMonth::query()->find($stale->id));

        // The carried start shows as the field's placeholder, not its value.
        $this->get("/investment-performance/{$this->year}/months?account={$account->id}")
            ->assertSee('placeholder="1,155.00"', false);
    }

    public function test_a_skipped_month_passes_its_deposit_to_the_next_start_and_the_next_year(): void
    {
        $user = $this->signIn();
        $account = $this->account($user);

        $this->put("/investment-performance/{$this->year}/accounts/{$account->id}/months", [
            'months' => [11 => ['start' => '1000', 'end' => '1000'], 12 => ['contributions' => '234']],
        ])->assertRedirect();

        // December itself starts at 1,000; January carries the deposit too.
        $this->get("/investment-performance/{$this->year}/months?account={$account->id}")->assertDontSee('1,234.00');
        $next = $this->year + 1;
        $this->get("/investment-performance/{$next}/months?account={$account->id}")->assertSee('placeholder="1,234.00"', false);

        $this->put("/investment-performance/{$this->year}/accounts/{$account->id}/months", [
            'months' => [10 => ['start' => '1000', 'end' => '1000'], 11 => ['contributions' => '234']],
        ])->assertRedirect();
        $this->get("/investment-performance/{$this->year}/months?account={$account->id}")->assertSee('placeholder="1,234.00"', false);
    }

    public function test_a_negative_figure_is_refused(): void
    {
        $user = $this->signIn();
        $account = $this->account($user);

        $this->put("/investment-performance/{$this->year}/accounts/{$account->id}/months", [
            'months' => [3 => ['end' => '-5']],
        ])->assertSessionHasErrors('months.3.end');

        $this->assertSame(0, PerformanceMonth::query()->count());
    }

    public function test_another_users_account_is_out_of_reach(): void
    {
        $this->signIn();
        $theirs = $this->account(User::factory()->create(), ['name' => 'Someone Else']);

        $this->put("/investment-performance/{$this->year}/accounts/{$theirs->id}/months", ['months' => [1 => ['end' => '1']]])->assertNotFound();
        $this->put("/performance-accounts/{$theirs->id}", ['name' => 'Mine now'])->assertNotFound();
        $this->delete("/performance-accounts/{$theirs->id}")->assertNotFound();
        $this->get("/investment-performance/{$this->year}/months?account={$theirs->id}")->assertNotFound();

        $this->assertSame('Someone Else', $theirs->fresh()->name);
    }

    public function test_the_overview_compares_with_the_benchmark_and_totals_the_accounts(): void
    {
        $user = $this->signIn();
        $a = $this->account($user, ['name' => 'Brokerage A', 'sort_order' => 1]);
        $b = $this->account($user, ['name' => 'Retirement Account 1', 'sort_order' => 2]);
        $mark = $this->account($user, ['name' => 'Model Portfolio', 'is_benchmark' => true, 'sort_order' => 3]);

        $this->month($a, 1, 1100, ['starting_balance' => 1000]);   // +10%
        $this->month($b, 1, 3000, ['starting_balance' => 3000]);   // 0%
        $this->month($mark, 1, 104, ['starting_balance' => 100]);  // +4%

        $this->get('/investment-performance')->assertOk()
            ->assertSee('vs Model Portfolio')
            ->assertSee('+6.00%')                 // Brokerage A against the benchmark
            ->assertSee('All accounts')
            ->assertSee('$4,100.00')              // the two accounts, not the benchmark
            ->assertSee('+2.50%');                // 4,100 / 4,000 - 1
    }

    public function test_archiving_keeps_history_and_deleting_removes_it(): void
    {
        $user = $this->signIn();
        $account = $this->account($user, ['name' => 'Closed Brokerage']);
        $this->month($account, 1, 500, ['starting_balance' => 500]);
        $other = $this->account($user, ['name' => 'Brokerage A']);

        $this->put("/performance-accounts/{$account->id}", ['archived' => 1])->assertSessionHas('status', 'Account archived.');
        $this->assertTrue($account->fresh()->isArchived());

        // Still on the year it has a month in, gone from the entry tab's choices.
        $this->get('/investment-performance')->assertSee('Closed Brokerage');
        $this->get("/investment-performance/{$this->year}/months?account={$other->id}")
            ->assertDontSee('account='.$account->id, false);
        $this->get('/investment-performance/'.($this->year + 1))->assertDontSee('Closed Brokerage');

        $this->delete("/performance-accounts/{$account->id}")->assertSessionHas('status', 'Account deleted.');
        $this->assertSame(0, PerformanceMonth::query()->count());
    }
}
