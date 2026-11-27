<?php

namespace Tests\Feature;

use App\Enums\AccountType;
use App\Models\Account;
use App\Models\DebtAccount;
use App\Models\SavingsGoal;
use App\Models\Transaction;
use App\Models\User;
use App\Services\StaleFigureReview;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class BalanceReviewTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->signIn();
    }

    private function debt(array $attributes = []): DebtAccount
    {
        return DebtAccount::factory()->for($this->user)->create($attributes + [
            'balance' => 9000, 'apr_pct' => 12, 'minimum_payment' => 250,
        ]);
    }

    /** Back-date the row without touching it through the model's timestamps. */
    private function aged(DebtAccount|SavingsGoal $record, int $months): DebtAccount|SavingsGoal
    {
        $record->newQuery()->whereKey($record->id)
            ->update(['updated_at' => Carbon::now()->subMonths($months)]);

        return $record->fresh();
    }

    private function linkedCard(float $owed): Account
    {
        $account = Account::factory()->for($this->user)->create([
            'type' => AccountType::CreditCard, 'starting_balance' => 0,
        ]);
        Transaction::factory()->for($this->user)->for($account)->create(['amount' => -$owed]);

        return $account;
    }

    public function test_the_page_lists_debts_and_manual_goals(): void
    {
        $this->debt(['name' => 'Car Loan']);
        SavingsGoal::factory()->for($this->user)->create(['name' => 'Roof Fund']);

        $this->get('/balances')
            ->assertOk()
            ->assertSee('Car Loan')
            ->assertSee('Roof Fund')
            ->assertSee('Only ticked rows are saved.', false);
    }

    /**
     * Both tables stack below md (the table-stack rule): the figure cells' 12rem
     * floor left a debt's name ~100px on a phone, and Minimum payment was d-none
     * there, so it could not be edited on one at all.
     */
    public function test_both_tables_stack_on_a_phone_and_keep_the_minimum_payment(): void
    {
        $this->debt(['name' => 'Car Loan']);
        SavingsGoal::factory()->for($this->user)->create(['name' => 'Roof Fund']);

        $html = $this->get('/balances')->assertOk()->getContent();

        $this->assertSame(2, substr_count($html, 'table-stack'));
        $this->assertSame(2, substr_count($html, 'confirm-col stack-lead'));
        $this->assertStringContainsString('class="text-end balance-review-minimum" data-label="Minimum payment"', $html);
        $this->assertStringNotContainsString('d-sm-table-cell', $html);
        $this->assertStringNotContainsString('min-width: 12rem', $html);
    }

    public function test_a_linked_goal_is_left_out_because_its_figure_is_live(): void
    {
        $goal = SavingsGoal::factory()->for($this->user)->create(['name' => 'Linked Pot']);
        $account = Account::factory()->for($this->user)->create(['type' => AccountType::Savings]);
        $goal->accounts()->attach($account);

        $this->get('/balances')->assertOk()->assertDontSee('Linked Pot');
    }

    public function test_a_debt_at_its_target_is_left_out(): void
    {
        // Finished by the reader's own instruction — debt-paid-off owns it, and
        // a balance typed under a stored target would break lt:balance.
        $this->debt(['name' => 'Frozen Card', 'balance' => 500, 'balance_target' => 500]);
        $this->debt(['name' => 'Live Card']);

        $this->get('/balances')->assertOk()->assertSee('Live Card')->assertDontSee('Frozen Card');
    }

    public function test_closed_records_are_left_out(): void
    {
        $this->debt(['name' => 'Old Card', 'closed_at' => Carbon::now()]);

        $this->get('/balances')->assertOk()->assertDontSee('Old Card');
    }

    public function test_saving_writes_both_sides(): void
    {
        $debt = $this->debt();
        $goal = SavingsGoal::factory()->for($this->user)->create(['current_amount' => 100]);

        $this->put('/balances', [
            'debts' => [$debt->id => ['confirm' => '1', 'balance' => '7,412.50', 'minimum_payment' => '$230']],
            'goals' => [$goal->id => ['confirm' => '1', 'current_amount' => '1,250']],
        ])->assertRedirect('/balances');

        $this->assertSame('7412.50', $debt->fresh()->balance);
        $this->assertSame('230.00', $debt->fresh()->minimum_payment);
        $this->assertSame('1250.00', $goal->fresh()->current_amount);
    }

    public function test_an_unchanged_debt_is_still_marked_as_checked(): void
    {
        // The whole point of the screen, and the answer an autosaving grid
        // could never express.
        $debt = $this->aged($this->debt(), 6);
        $was = $debt->updated_at;

        $this->put('/balances', [
            'debts' => [$debt->id => ['confirm' => '1', 'balance' => '9000', 'minimum_payment' => '250']],
        ])->assertRedirect('/balances');

        $this->assertTrue($debt->fresh()->updated_at->greaterThan($was));
    }

    public function test_an_unchanged_ongoing_goal_is_not_marked_as_checked(): void
    {
        // RevisitSavingsGoalRule reads an ongoing goal's updated_at to mean
        // "has the reader revisited this *target*", which confirming a balance
        // does not answer.
        $goal = SavingsGoal::factory()->ongoing()->for($this->user)->create(['current_amount' => 400]);
        $goal = $this->aged($goal, 14);
        $was = $goal->updated_at;

        $this->put('/balances', [
            'goals' => [$goal->id => ['confirm' => '1', 'current_amount' => '400']],
        ])->assertRedirect('/balances');

        $this->assertSame($was->toDateTimeString(), $goal->fresh()->updated_at->toDateTimeString());
    }

    public function test_an_unchanged_dated_goal_is_marked_as_checked(): void
    {
        // goal-balance-stale reads a dated goal's updated_at as "is this
        // balance still right", so a ticked row is the answer.
        $goal = SavingsGoal::factory()->for($this->user)->create(['current_amount' => 400]);
        $goal = $this->aged($goal, 14);
        $was = $goal->updated_at;

        $this->put('/balances', [
            'goals' => [$goal->id => ['confirm' => '1', 'current_amount' => '400']],
        ])->assertRedirect('/balances');

        $this->assertTrue($goal->fresh()->updated_at->greaterThan($was));
    }

    public function test_an_unticked_row_is_neither_written_nor_touched(): void
    {
        $ticked = $this->aged($this->debt(['name' => 'Car Loan']), 6);
        $unticked = $this->aged($this->debt(['name' => 'Store Card']), 6);
        $was = $unticked->updated_at;

        $this->put('/balances', [
            'debts' => [
                $ticked->id => ['confirm' => '1', 'balance' => '8000', 'minimum_payment' => '250'],
                $unticked->id => ['balance' => '1234', 'minimum_payment' => '99'],
            ],
        ])->assertRedirect('/balances')->assertSessionHas('status', '1 figure confirmed.');

        $this->assertSame('8000.00', $ticked->fresh()->balance);
        $this->assertSame('9000.00', $unticked->fresh()->balance);
        $this->assertSame($was->toDateTimeString(), $unticked->fresh()->updated_at->toDateTimeString());
        $this->assertSame(0, $unticked->balanceReadings()->count());
    }

    public function test_an_unticked_row_cannot_fail_the_form(): void
    {
        $ticked = $this->debt();
        $unticked = $this->debt();

        $this->put('/balances', [
            'debts' => [
                $ticked->id => ['confirm' => '1', 'balance' => '8000', 'minimum_payment' => '250'],
                $unticked->id => ['balance' => 'nonsense', 'minimum_payment' => ''],
            ],
        ])->assertRedirect('/balances')->assertSessionHasNoErrors();

        $this->assertSame('8000.00', $ticked->fresh()->balance);
    }

    public function test_nothing_ticked_writes_nothing_and_says_so(): void
    {
        $debt = $this->aged($this->debt(), 6);
        $was = $debt->updated_at;

        $this->put('/balances', [
            'debts' => [$debt->id => ['balance' => '100', 'minimum_payment' => '50']],
        ])->assertRedirect('/balances')
            ->assertSessionHas('status', 'Nothing was confirmed — tick the rows you checked.');

        $this->assertSame('9000.00', $debt->fresh()->balance);
        $this->assertSame($was->toDateTimeString(), $debt->fresh()->updated_at->toDateTimeString());
    }

    public function test_every_row_renders_an_unticked_confirm_box(): void
    {
        $debt = $this->debt();
        $goal = SavingsGoal::factory()->for($this->user)->create();

        $this->get('/balances')
            ->assertOk()
            ->assertSee("debts[{$debt->id}][confirm]", false)
            ->assertSee("goals[{$goal->id}][confirm]", false)
            ->assertDontSee('data-confirm-row checked', false)
            ->assertSee('Only ticked rows are saved.');
    }

    public function test_a_linked_debts_posted_balance_is_discarded_for_the_ledger(): void
    {
        $account = $this->linkedCard(3210.45);
        $debt = $this->debt(['account_id' => $account->id, 'balance' => 9000]);

        $this->put('/balances', [
            'debts' => [$debt->id => ['confirm' => '1', 'balance' => '1', 'minimum_payment' => '250']],
        ])->assertRedirect('/balances');

        $this->assertSame('3210.45', $debt->fresh()->balance);
    }

    public function test_a_minimum_above_the_balance_is_refused_on_its_own_row(): void
    {
        $debt = $this->debt();

        $this->put('/balances', [
            'debts' => [$debt->id => ['confirm' => '1', 'balance' => '400', 'minimum_payment' => '900']],
        ])->assertSessionHasErrors("debts.{$debt->id}.minimum_payment");

        $this->assertSame('9000.00', $debt->fresh()->balance);
    }

    public function test_a_balance_under_a_stored_target_is_refused(): void
    {
        $debt = $this->debt(['balance' => 9000, 'balance_target' => 2000]);

        $this->put('/balances', [
            'debts' => [$debt->id => ['confirm' => '1', 'balance' => '1500', 'minimum_payment' => '250']],
        ])->assertSessionHasErrors("debts.{$debt->id}.balance");

        $this->assertSame('9000.00', $debt->fresh()->balance);
    }

    public function test_a_rejected_row_writes_none_of_the_others(): void
    {
        $good = $this->debt(['balance' => 5000]);
        $bad = $this->debt(['balance' => 400]);

        $this->put('/balances', [
            'debts' => [
                $good->id => ['confirm' => '1', 'balance' => '4000', 'minimum_payment' => '250'],
                $bad->id => ['confirm' => '1', 'balance' => '400', 'minimum_payment' => '900'],
            ],
        ])->assertSessionHasErrors();

        $this->assertSame('5000.00', $good->fresh()->balance);
    }

    public function test_another_users_row_is_ignored_rather_than_refused(): void
    {
        $mine = $this->debt();
        $theirs = DebtAccount::factory()->for(User::factory())->create(['balance' => 1000]);

        $this->put('/balances', [
            'debts' => [
                $mine->id => ['confirm' => '1', 'balance' => '8000', 'minimum_payment' => '250'],
                $theirs->id => ['confirm' => '1', 'balance' => '1', 'minimum_payment' => '1'],
            ],
        ])->assertRedirect('/balances');

        $this->assertSame('8000.00', $mine->fresh()->balance);
        $this->assertSame('1000.00', $theirs->fresh()->balance);
    }

    public function test_the_page_works_with_accounts_switched_off(): void
    {
        // An unlinked debt and a manual goal both exist with the ledger off,
        // and those readers have no other source of truth at all.
        $this->user->settings()->create(['accounts_enabled' => false]);
        $this->debt(['name' => 'Personal Loan']);

        $this->get('/balances')->assertOk()->assertSee('Personal Loan');
    }

    public function test_an_unlinked_debt_is_offered_the_projection_and_a_linked_one_the_ledger(): void
    {
        $review = app(StaleFigureReview::class);

        $fresh = $this->debt(['name' => 'Fresh']);
        $stale = $this->aged($this->debt(['name' => 'Stale']), 6);
        $account = $this->linkedCard(2500);
        $this->debt(['name' => 'Linked', 'account_id' => $account->id]);

        $rows = collect($review->debtRows())->keyBy('name');

        // Under a month elapsed: nothing honest to say.
        $this->assertNull($rows['Fresh']['suggestion']);
        $this->assertSame('projected', $rows['Stale']['basis']);
        $this->assertNotNull($rows['Stale']['suggestion']);
        $this->assertSame('ledger', $rows['Linked']['basis']);
        $this->assertSame(2500.0, $rows['Linked']['suggestion']);

        unset($fresh, $stale);
    }

    /**
     * Below `sm` the minimum-payment column is hidden by CSS, never omitted from
     * the markup — a `display: none` field still posts, which is what keeps a
     * phone-width save from failing `required` on a control nobody can see. The
     * ledger filter ladder rule records the same reasoning for the same reason.
     */
    public function test_every_debt_renders_both_fields_at_every_width(): void
    {
        $debt = $this->debt(['name' => 'Car Loan']);

        $this->get('/balances')
            ->assertOk()
            ->assertSee("debts[{$debt->id}][balance]", false)
            ->assertSee("debts[{$debt->id}][minimum_payment]", false);
    }

    public function test_the_page_needs_a_signed_in_user(): void
    {
        auth()->logout();

        $this->get('/balances')->assertRedirect('/login');
    }
}
