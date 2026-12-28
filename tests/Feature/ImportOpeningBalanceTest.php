<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\SavingsGoal;
use App\Models\Transaction;
use App\Models\User;
use App\Support\GoalPace;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * The opening-balance rule (docs/bank-sync-rules.md) for the ledger's CSV
 * import: rows dated inside a ledger's starting balance lower it rather than
 * moving today's balance. BankOpeningBalanceTest is the feed's half.
 */
class ImportOpeningBalanceTest extends TestCase
{
    use RefreshDatabase;

    private const MAPPING = ['date' => 0, 'payee' => 1, 'amount' => 2];

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->travelTo(CarbonImmutable::parse('2026-12-27 12:00:00'));
        $this->user = $this->signIn();
    }

    private function ledgerOpenedToday(float $balance = 1000.00): Account
    {
        return Account::factory()->for($this->user)->create([
            'starting_balance' => $balance, 'started_on' => '2026-12-27',
        ]);
    }

    /** @param  list<array{string, string, float}>  $rows */
    private function preview(Account $account, array $rows): TestResponse
    {
        $lines = array_map(fn (array $row) => implode(',', $row), $rows);

        return $this->post("/accounts/{$account->id}/import/preview", [
            'file' => UploadedFile::fake()->createWithContent('bank.csv', "Date,Description,Amount\n".implode("\n", $lines)."\n"),
        ])->assertOk();
    }

    /**
     * @param  list<array{string, string, float}>  $rows
     * @param  ?list<int>  $checked  row indexes to import; every row when null
     */
    private function import(Account $account, array $rows, ?array $checked = null): void
    {
        $this->preview($account, $rows);
        $files = Storage::files('imports/'.$this->user->id);
        $this->assertCount(1, $files);

        $this->post("/accounts/{$account->id}/import", [
            'token' => basename($files[0], '.csv'),
            'mapping' => self::MAPPING,
            'rows' => array_fill_keys($checked ?? array_keys($rows), ['import' => 1]),
        ])->assertRedirect("/accounts/{$account->id}/ledger");
    }

    /** @return list<array{string, string, float}> one row a month, Dec 2025 to Dec 2026, -650.00 in all */
    private function thirteenMonths(): array
    {
        return array_map(
            fn (int $month) => [CarbonImmutable::parse('2025-12-15')->addMonths($month)->toDateString(), "Shop {$month}", -50.00],
            range(0, 12),
        );
    }

    public function test_older_rows_leave_todays_balance_and_move_the_opening_back(): void
    {
        $ledger = $this->ledgerOpenedToday();

        $this->import($ledger, $this->thirteenMonths());

        $ledger->refresh();
        $this->assertSame(13, $ledger->transactions()->count());
        $this->assertSame(1000.0, $ledger->currentBalance());
        $this->assertSame('1650.00', $ledger->starting_balance);
        $this->assertSame('2025-12-14', $ledger->started_on->toDateString());

        // The opening line under the oldest row names the figure and its new date.
        $this->get("/accounts/{$ledger->id}/ledger")->assertOk()
            ->assertSeeInOrder(['data-opening-balance', 'Dec 14, 2025', 'Opening balance', '$1,650.00'], false);
    }

    public function test_reeds_two_parking_rows_leave_balance_and_cleared_alone(): void
    {
        $ledger = $this->ledgerOpenedToday(45014.24);

        $this->import($ledger, [['2026-05-13', 'City Parking', -12.00], ['2026-05-13', 'Airport Parking', -12.00]]);

        $ledger->refresh();
        $this->assertSame(2, $ledger->transactions()->count());
        $this->assertSame(45014.24, $ledger->currentBalance());
        $this->assertSame(45014.24, $ledger->clearedBalance());
    }

    public function test_a_row_dated_on_the_opening_day_is_inside_it_and_a_later_one_moves_the_balance(): void
    {
        $ledger = Account::factory()->for($this->user)->create([
            'starting_balance' => 1000.00, 'started_on' => '2026-12-20',
        ]);

        $this->import($ledger, [
            ['2026-12-19', 'Before', -10.00],
            ['2026-12-20', 'On the day', -20.00],
            ['2026-12-21', 'After', -40.00],
        ]);

        $ledger->refresh();
        $this->assertSame(960.0, $ledger->currentBalance());
        $this->assertSame('1030.00', $ledger->starting_balance);
        $this->assertSame('2026-12-18', $ledger->started_on->toDateString());
    }

    public function test_only_later_rows_leave_the_opening_alone(): void
    {
        $ledger = Account::factory()->for($this->user)->create([
            'starting_balance' => 1000.00, 'started_on' => '2026-12-20',
        ]);

        $this->import($ledger, [['2026-12-21', 'After', -40.00]]);

        $ledger->refresh();
        $this->assertSame(960.0, $ledger->currentBalance());
        $this->assertSame('1000.00', $ledger->starting_balance);
        $this->assertSame('2026-12-20', $ledger->started_on->toDateString());
    }

    public function test_only_the_checked_rows_are_taken_out_of_the_opening(): void
    {
        $ledger = $this->ledgerOpenedToday();

        $this->import($ledger, [['2026-05-01', 'Skipped', -500.00], ['2026-06-01', 'Kept', -25.00]], checked: [1]);

        $ledger->refresh();
        $this->assertSame(1000.0, $ledger->currentBalance());
        $this->assertSame('1025.00', $ledger->starting_balance);
        $this->assertSame('2026-05-31', $ledger->started_on->toDateString());
    }

    public function test_a_linked_goals_pace_is_unchanged_by_older_rows(): void
    {
        $ledger = $this->ledgerOpenedToday();
        $goal = SavingsGoal::factory()->for($this->user)->create([
            'target_amount' => 5000, 'started_on' => '2026-12-27', 'target_date' => '2027-12-27',
        ]);
        $goal->accounts()->attach($ledger);
        $before = GoalPace::for($goal->fresh());
        $this->assertSame(4000.0, $before->remaining);

        $this->import($ledger, $this->thirteenMonths());

        $this->assertEquals($before, GoalPace::for($goal->fresh()));
    }

    public function test_a_backdated_row_typed_by_hand_still_moves_the_balance(): void
    {
        $ledger = $this->ledgerOpenedToday();

        $this->post("/accounts/{$ledger->id}/transactions", [
            'date' => '2026-05-13', 'payee' => 'Parking', 'direction' => 'outflow', 'amount' => '12.00',
        ])->assertSessionHasNoErrors()->assertRedirect();

        $ledger->refresh();
        $this->assertSame(1, $ledger->transactions()->count());
        $this->assertSame(988.0, $ledger->currentBalance());
        $this->assertSame('1000.00', $ledger->starting_balance);
    }

    /** As for a bank feed's row: deleting one takes its amount out, and the opening stays where it is. */
    public function test_deleting_an_absorbed_row_moves_the_balance_as_a_feeds_row_does(): void
    {
        $ledger = $this->ledgerOpenedToday(45014.24);
        $this->import($ledger, [['2026-05-13', 'City Parking', -12.00], ['2026-05-13', 'Airport Parking', -12.00]]);

        $this->delete('/transactions/'.Transaction::query()->where('payee', 'City Parking')->sole()->id)->assertRedirect();

        $ledger->refresh();
        $this->assertSame('45038.24', $ledger->starting_balance);
        $this->assertSame(45026.24, $ledger->currentBalance());
    }

    public function test_the_preview_says_which_rows_the_starting_balance_already_holds(): void
    {
        $ledger = Account::factory()->for($this->user)->create(['started_on' => '2026-12-20']);

        $html = $this->preview($ledger, [['2026-12-20', 'Inside', -20.00], ['2026-12-21', 'After', -40.00]])
            ->assertSee('Rows dated on or before Dec 20, 2026 are already counted in')
            ->getContent();
        $this->assertSame(1, substr_count($html, 'data-in-opening'));

        $this->preview($ledger, [['2026-12-21', 'After', -40.00], ['not a date', 'Broken', -1.00]])
            ->assertDontSee('data-opening-note', false)
            ->assertDontSee('data-in-opening', false);
    }
}
