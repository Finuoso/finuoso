<?php

namespace Tests\Feature;

use App\Enums\AccountType;
use App\Models\Account;
use App\Models\SavingsGoal;
use App\Models\Transaction;
use App\Models\User;
use App\Services\TransferService;
use App\Support\GoalPace;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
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

    /** @return list<array{string, string, float}> one row a month, -$amount each */
    private function yearOf(int $year, float $amount): array
    {
        return array_map(
            fn (int $month) => [sprintf('%d-%02d-15', $year, $month), "Shop {$year}-{$month}", -$amount],
            range(1, 12),
        );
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

    /** @param  list<int>  $order */
    #[DataProvider('fileOrders')]
    public function test_a_file_per_year_keeps_todays_balance_in_either_order(array $order): void
    {
        $ledger = $this->ledgerOpenedToday();
        $files = [2024 => $this->yearOf(2024, 10.00), 2025 => $this->yearOf(2025, 20.00)];

        foreach ($order as $year) {
            $this->import($ledger, $files[$year]);

            $ledger->refresh();
            $this->assertSame(1000.0, $ledger->currentBalance(), "after {$year}");
            $this->assertSame(1000.0, $ledger->clearedBalance(), "after {$year}");
            $this->assertSame('2026-12-27', $ledger->balance_as_of->toDateString());
        }

        $this->assertSame(24, $ledger->transactions()->count());
        $this->assertSame('1360.00', $ledger->starting_balance);
        $this->assertSame('2024-01-14', $ledger->started_on->toDateString());
    }

    /** @return array<string, array{list<int>}> */
    public static function fileOrders(): array
    {
        return ['oldest first' => [[2024, 2025]], 'newest first' => [[2025, 2024]]];
    }

    public function test_a_row_left_unticked_and_imported_later_is_still_inside_the_balance(): void
    {
        $ledger = $this->ledgerOpenedToday();
        $rows = [['2026-05-01', 'First time', -25.00], ['2026-06-01', 'Second time', -500.00]];

        $this->import($ledger, $rows, checked: [0]);
        $this->import($ledger, $rows, checked: [1]);

        $this->assertSame(2, $ledger->transactions()->count());
        $this->assertSame(1000.0, $ledger->fresh()->currentBalance());
    }

    public function test_a_row_after_the_stated_day_moves_the_balance_once_older_files_are_in(): void
    {
        $ledger = Account::factory()->for($this->user)->create([
            'starting_balance' => 1000.00, 'started_on' => '2026-12-20',
        ]);
        $this->import($ledger, $this->yearOf(2024, 10.00));

        $this->import($ledger, [['2026-12-20', 'On the day', -20.00], ['2026-12-21', 'After', -40.00]]);

        $ledger->refresh();
        $this->assertSame(960.0, $ledger->currentBalance());
        $this->assertSame('2026-12-20', $ledger->balance_as_of->toDateString());
        $this->assertSame('2024-01-14', $ledger->started_on->toDateString(), 'later history never moves the start forward');
    }

    public function test_a_ledger_with_no_stated_day_uses_its_start_and_keeps_it(): void
    {
        // As restored from an export older than the column.
        $ledger = $this->ledgerOpenedToday();
        $ledger->update(['balance_as_of' => null]);

        $this->import($ledger, $this->yearOf(2024, 10.00));
        $this->import($ledger, $this->yearOf(2025, 20.00));

        $ledger->refresh();
        $this->assertSame(1000.0, $ledger->currentBalance());
        $this->assertSame('2026-12-27', $ledger->balance_as_of->toDateString());
    }

    public function test_renaming_the_ledger_between_files_keeps_the_day_its_balance_was_stated_for(): void
    {
        $ledger = $this->ledgerOpenedToday();
        $this->import($ledger, $this->yearOf(2024, 10.00));
        $ledger->refresh();

        // Edit Account posts the balance and the moved date back untouched.
        $edit = fn (array $changes) => $this->put("/accounts/{$ledger->id}", $changes + [
            'name' => $ledger->name, 'type' => $ledger->type->value, 'active' => 1,
            'starting_balance' => $ledger->starting_balance, 'started_on' => $ledger->started_on->toDateString(),
        ])->assertSessionHasNoErrors();
        $edit(['name' => 'Renamed']);
        $this->assertSame('2026-12-27', $ledger->fresh()->balance_as_of->toDateString());

        $this->import($ledger, $this->yearOf(2025, 20.00));
        $this->assertSame(1000.0, $ledger->fresh()->currentBalance());

        // A new figure is a new statement, for the date beside it.
        $ledger->refresh();
        $edit(['starting_balance' => '50.00']);
        $this->assertSame('2024-01-14', $ledger->fresh()->balance_as_of->toDateString());
        $edit(['started_on' => '2024-06-30']);
        $this->assertSame('2024-06-30', $ledger->fresh()->balance_as_of->toDateString());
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

    public function test_deleting_an_absorbed_row_leaves_todays_balance_alone(): void
    {
        $ledger = $this->ledgerOpenedToday(45014.24);
        $this->import($ledger, [['2026-05-13', 'City Parking', -12.00], ['2026-05-13', 'Airport Parking', -12.00]]);

        $this->delete('/transactions/'.Transaction::query()->where('payee', 'City Parking')->sole()->id)->assertRedirect();

        $ledger->refresh();
        $this->assertSame(1, $ledger->transactions()->count());
        $this->assertSame('45026.24', $ledger->starting_balance);
        $this->assertSame(45014.24, $ledger->currentBalance());
        $this->assertSame(45014.24, $ledger->clearedBalance());
    }

    public function test_an_import_deleted_and_imported_again_ends_where_it_began(): void
    {
        $ledger = $this->ledgerOpenedToday();
        $rows = [...$this->yearOf(2025, 20.00), ['2026-12-28', 'After', -40.00]];
        $this->import($ledger, $rows);
        $this->assertSame(960.0, $ledger->fresh()->currentBalance());

        // In bulk, and the row dated after the stated day takes its amount with it.
        $this->post("/accounts/{$ledger->id}/transactions/bulk", ['action' => 'delete', 'all' => 1])->assertSessionHasNoErrors();
        $this->assertSame(0, $ledger->transactions()->count());
        $this->assertSame('1000.00', $ledger->fresh()->starting_balance);

        $this->import($ledger, $rows);
        $this->assertSame(960.0, $ledger->fresh()->currentBalance());
    }

    public function test_deleting_a_row_that_was_never_in_the_starting_balance_still_moves_it(): void
    {
        $ledger = $this->ledgerOpenedToday();
        $typed = Transaction::factory()->for($this->user)->for($ledger)->create(['date' => '2026-05-13', 'amount' => -12.00]);
        $this->assertSame(988.0, $ledger->currentBalance());

        $this->delete("/transactions/{$typed->id}")->assertRedirect();

        $this->assertSame(1000.0, $ledger->fresh()->currentBalance());
        $this->assertSame('1000.00', $ledger->fresh()->starting_balance);
    }

    public function test_correcting_an_absorbed_rows_amount_leaves_todays_balance_alone(): void
    {
        $ledger = $this->ledgerOpenedToday();
        $this->import($ledger, [['2026-05-13', 'Parking', -12.00]]);
        $row = $ledger->transactions()->sole();

        $edit = fn (array $changes) => $this->put("/transactions/{$row->id}", $changes + [
            'date' => '2026-05-13', 'payee' => 'Parking', 'direction' => 'outflow', 'amount' => '12.00',
        ])->assertSessionHasNoErrors()->assertRedirect();

        $edit(['amount' => '15.00']);
        $this->assertSame('1015.00', $ledger->fresh()->starting_balance);
        $this->assertSame(1000.0, $ledger->fresh()->currentBalance());

        // An earlier date takes the start back with it.
        $edit(['amount' => '15.00', 'date' => '2026-04-02']);
        $this->assertSame('2026-04-01', $ledger->fresh()->started_on->toDateString());
        $this->assertSame(1000.0, $ledger->fresh()->currentBalance());

        // Past the stated day it is a row like any other, and stays one.
        $edit(['amount' => '20.00', 'date' => '2026-12-28']);
        $this->assertSame('1000.00', $ledger->fresh()->starting_balance);
        $this->assertSame(980.0, $ledger->fresh()->currentBalance());
        $this->assertFalse($row->fresh()->in_opening);
        $this->delete("/transactions/{$row->id}");
        $this->assertSame(1000.0, $ledger->fresh()->currentBalance());
    }

    public function test_a_card_owed_as_a_negative_balance_settles_the_same_way(): void
    {
        $card = Account::factory()->for($this->user)->create([
            'type' => AccountType::CreditCard, 'starting_balance' => -300.00, 'started_on' => '2026-12-27',
        ]);
        $this->import($card, [['2026-05-13', 'Charge', -50.00], ['2026-06-01', 'Payment', 80.00]]);
        $this->assertSame('-330.00', $card->fresh()->starting_balance);

        $card->transactions()->where('payee', 'Payment')->sole()->delete();

        $this->assertSame('-250.00', $card->fresh()->starting_balance);
        $this->assertSame(-300.0, $card->fresh()->currentBalance());
    }

    public function test_deleting_a_transfer_settles_only_the_leg_inside_a_starting_balance(): void
    {
        $ledger = $this->ledgerOpenedToday();
        $savings = Account::factory()->for($this->user)->create(['starting_balance' => 500.00]);
        $out = app(TransferService::class)->create($ledger, $savings, ['date' => '2026-05-13', 'amount' => 100.00]);
        $out->forceFill(['in_opening' => true])->save();
        $ledger->update(['starting_balance' => 1100.00]);

        $this->delete("/transactions/{$out->id}")->assertRedirect();

        $this->assertSame(0, Transaction::query()->count());
        $this->assertSame(1000.0, $ledger->fresh()->currentBalance());
        $this->assertSame(500.0, $savings->fresh()->currentBalance());
    }

    public function test_a_second_press_of_delete_gives_nothing_back_twice(): void
    {
        $ledger = $this->ledgerOpenedToday();
        $this->import($ledger, [['2026-05-13', 'Parking', -12.00]]);
        $first = $ledger->transactions()->sole();
        $second = $ledger->transactions()->sole();

        $first->delete();
        $second->delete();

        $this->assertSame('1000.00', $ledger->fresh()->starting_balance);
    }

    public function test_a_balance_stated_again_is_the_typed_figure_with_every_row_on_top(): void
    {
        $ledger = $this->ledgerOpenedToday();
        $this->import($ledger, $this->yearOf(2025, 20.00));

        $this->put("/accounts/{$ledger->id}", [
            'name' => $ledger->name, 'type' => $ledger->type->value, 'active' => 1,
            'starting_balance' => '500.00', 'started_on' => '2025-01-01',
        ])->assertSessionHasNoErrors();
        $this->assertSame(260.0, $ledger->fresh()->currentBalance());

        $ledger->transactions()->oldest('date')->first()->delete();
        $this->assertSame('500.00', $ledger->fresh()->starting_balance);
        $this->assertSame(280.0, $ledger->fresh()->currentBalance());
    }

    public function test_the_preview_says_which_rows_the_starting_balance_already_holds(): void
    {
        $ledger = Account::factory()->for($this->user)->create(['started_on' => '2026-12-20']);

        $html = $this->preview($ledger, [['2026-12-20', 'Inside', -20.00], ['2026-12-21', 'After', -40.00]])
            ->assertSee('Rows dated on or before Dec 20, 2026 are already counted in')
            ->getContent();
        $this->assertSame(1, substr_count($html, 'data-in-opening'));

        // Still that day once older rows have moved the ledger's start back.
        $ledger->update(['started_on' => '2024-01-14']);
        $this->preview($ledger, [['2026-12-20', 'Inside', -20.00]])
            ->assertSee('Rows dated on or before Dec 20, 2026 are already counted in');

        $this->preview($ledger, [['2026-12-21', 'After', -40.00], ['not a date', 'Broken', -1.00]])
            ->assertDontSee('data-opening-note', false)
            ->assertDontSee('data-in-opening', false);
    }
}
