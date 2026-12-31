<?php

namespace Tests\Feature;

use App\Enums\BillDateStatus;
use App\Enums\BillDirection;
use App\Enums\BillFrequency;
use App\Models\Account;
use App\Models\Bill;
use App\Models\BillDate;
use App\Models\BillLine;
use App\Models\Category;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The paycheck rule in docs/bills-rules.md: a broken-down deposit kept as a bill
 * whose money comes in, and used again on the next one.
 */
class PaycheckTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Account $account;

    private Category $salary;

    private Category $tax;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-30 12:00:00');
        $this->user = $this->signIn();
        $this->account = Account::factory()->for($this->user)->create();
        $this->salary = Category::factory()->income()->for($this->user)->create(['name' => 'Salary']);
        $this->tax = Category::factory()->for($this->user)->create(['name' => 'Payroll tax']);
    }

    /** A 3,500 deposit out of 4,500 of pay, as the split editor posts it. */
    private function form(array $overrides = []): array
    {
        return $overrides + [
            'date' => '2026-12-18', 'payee' => 'Employer', 'amount' => '3500.00', 'direction' => 'inflow', 'split_mode' => '1',
            'splits' => [
                ['category_id' => $this->salary->id, 'amount' => '4500.00'],
                ['category_id' => $this->tax->id, 'amount' => '1000.00', 'deduction' => '1'],
            ],
        ];
    }

    private function add(array $overrides = [])
    {
        return $this->postJson("/accounts/{$this->account->id}/transactions", $this->form($overrides));
    }

    private function saved(string $frequency = 'biweekly', array $overrides = []): Bill
    {
        $this->add($overrides + ['save_paycheck' => '1', 'paycheck_frequency' => $frequency])->assertRedirect();

        return Bill::forUser()->incoming()->sole();
    }

    // Saving one

    public function test_saving_a_deposit_as_a_paycheck_keeps_its_lines_and_answers_its_own_payday(): void
    {
        $paycheck = $this->saved();

        $this->assertSame('Employer', $paycheck->name);
        $this->assertSame('3500.00', $paycheck->amount);
        $this->assertSame(4500.0, $paycheck->gross());
        $this->assertSame([[$this->salary->id, '4500.00'], [$this->tax->id, '-1000.00']], $paycheck->lines->map(fn ($l) => [$l->category_id, $l->amount])->all());

        $answered = $paycheck->dates->sole();
        $this->assertSame('2026-12-18', $answered->due_on->toDateString());
        $this->assertSame($this->account->transactions()->sole()->id, $answered->transaction_id);
        $this->assertSame('2027-01-01', $paycheck->agenda()->next->on->toDateString());
    }

    public function test_breaking_a_deposit_down_saves_no_paycheck_unless_asked(): void
    {
        $this->add()->assertRedirect();

        $this->assertSame(0, Bill::query()->count());
    }

    public function test_a_refused_paycheck_saves_nothing(): void
    {
        $save = ['save_paycheck' => '1'];
        $this->add($save)->assertJsonValidationErrors('paycheck_frequency');
        $this->add($save + ['paycheck_frequency' => 'semimonthly'])->assertJsonValidationErrors('paycheck_second_day');
        // The 18th twice, then two days a short month makes one.
        $this->add($save + ['paycheck_frequency' => 'semimonthly', 'paycheck_second_day' => '18'])->assertJsonValidationErrors('paycheck_second_day');
        $this->add($save + ['date' => '2026-12-30', 'paycheck_frequency' => 'semimonthly', 'paycheck_second_day' => '31'])->assertJsonValidationErrors('paycheck_second_day');
        // Lines that do not come to the deposit.
        $this->add($save + ['paycheck_frequency' => 'monthly', 'splits' => [['amount' => '100']]])->assertJsonValidationErrors('splits');

        $this->assertSame(0, Transaction::query()->count());
        $this->assertSame(0, Bill::query()->count());
    }

    // Using it again

    public function test_using_a_paycheck_marks_the_nearest_payday_received_and_leaves_the_paycheck_alone(): void
    {
        $paycheck = $this->saved();
        // Due January 1, a holiday, and landed the day before.
        $this->travelTo('2027-01-02 12:00:00');
        $this->add(['date' => '2026-12-31', 'amount' => '3600.00', 'paycheck_id' => $paycheck->id, 'splits' => [
            ['category_id' => $this->salary->id, 'amount' => '4600.00'],
            ['category_id' => $this->tax->id, 'amount' => '1000.00', 'deduction' => '1'],
        ]])->assertRedirect();

        $answered = $paycheck->fresh()->agenda()->answered;
        $this->assertSame('2027-01-01', $answered->due_on->toDateString());
        $this->assertSame('3600.00', $answered->amount);
        $this->assertSame('2026-12-31', $answered->paid_on->toDateString());
        $this->assertSame('3500.00', $paycheck->fresh()->amount);
        $this->assertSame(1, Bill::query()->count());
    }

    public function test_a_raise_can_be_saved_onto_the_paycheck_it_came_from(): void
    {
        $paycheck = $this->saved();
        $this->travelTo('2027-01-02 12:00:00');
        $this->add(['date' => '2027-01-01', 'amount' => '4000.00', 'paycheck_id' => $paycheck->id, 'save_paycheck' => '1', 'splits' => [
            ['category_id' => $this->salary->id, 'amount' => '5200.00'],
            ['category_id' => $this->tax->id, 'amount' => '1200.00', 'deduction' => '1'],
        ]])->assertRedirect();

        $paycheck = Bill::forUser()->incoming()->sole();
        $this->assertSame('4000.00', $paycheck->amount);
        $this->assertSame(['5200.00', '-1200.00'], $paycheck->lines->pluck('amount')->all());
        $this->assertSame('2026-12-18', $paycheck->anchor_on->toDateString());
    }

    public function test_a_deposit_near_no_payday_marks_none_and_one_payday_takes_one_deposit(): void
    {
        $paycheck = $this->saved();
        // A bonus midway between two paydays, then a second deposit on an answered one.
        $this->add(['date' => '2026-12-25', 'paycheck_id' => $paycheck->id])->assertRedirect();
        $this->add(['date' => '2026-12-18', 'paycheck_id' => $paycheck->id])->assertRedirect();

        $this->assertSame(1, BillDate::query()->count());
    }

    public function test_saving_the_same_deposit_again_answers_no_second_payday(): void
    {
        $paycheck = $this->saved();
        $deposit = $this->account->transactions()->sole();

        $this->putJson("/transactions/{$deposit->id}", $this->form(['date' => '2026-12-30', 'paycheck_id' => $paycheck->id]))->assertRedirect();
        $this->assertSame(1, BillDate::query()->count());

        // Deleting it leaves the payday answered, and free of the deposit.
        $this->delete("/transactions/{$deposit->id}");
        $this->assertNull(BillDate::query()->sole()->transaction_id);
    }

    public function test_only_the_readers_own_paycheck_can_be_named(): void
    {
        $theirs = Bill::factory()->create(['direction' => BillDirection::In]);
        $bill = Bill::factory()->for($this->user)->create();

        foreach ([$theirs, $bill] as $other) {
            $this->add(['paycheck_id' => $other->id])->assertJsonValidationErrors('paycheck_id');
        }
    }

    public function test_the_ledger_offers_saved_paychecks_on_a_deposit_account_and_not_paused_ones(): void
    {
        $paycheck = $this->saved();
        $deposit = $this->account->transactions()->sole();

        $this->get("/accounts/{$this->account->id}/ledger")->assertOk()
            ->assertSee('data-use-paycheck="'.$paycheck->id.'"', false)
            ->assertSee('data-paycheck="'.$paycheck->id.'"', false)
            ->assertSee('Use my paycheck');

        $paycheck->pause();
        $this->get("/accounts/{$this->account->id}/ledger")->assertDontSee('data-use-paycheck', false);
        $this->assertNotNull($deposit);
    }

    // The bills page

    public function test_paychecks_have_their_own_card_and_are_in_no_total(): void
    {
        $this->get('/bills')->assertOk()->assertDontSee('Next payday');

        $this->saved();
        Bill::factory()->for($this->user)->create(['name' => 'Rent', 'amount' => 1000, 'frequency' => BillFrequency::Monthly, 'anchor_on' => '2027-01-05']);

        $this->get('/bills')->assertOk()
            ->assertSeeInOrder(['Rent', 'Total', '$12,000.00', 'Paychecks', 'Employer', 'Taken out: Payroll tax $1,000.00', 'Jan 1, 2027', '$4,500.00', '$3,500.00', 'every two weeks']);
    }

    public function test_editing_a_paycheck_changes_when_it_comes_and_never_its_figures(): void
    {
        $paycheck = $this->saved();

        $this->putJson("/bills/{$paycheck->id}", [
            'name' => 'Day job', 'frequency' => 'semimonthly', 'next_due_on' => '2027-01-15', 'second_day' => '31',
            'amount' => '1.00', 'category_id' => $this->tax->id,
        ])->assertRedirect()->assertSessionHas('status', 'Paycheck updated.');

        $paycheck->refresh();
        $this->assertSame('Day job', $paycheck->name);
        $this->assertSame('3500.00', $paycheck->amount);
        $this->assertNull($paycheck->category_id);
        $this->assertSame('2027-01-31', $paycheck->schedule()->onOrAfter($paycheck->anchor_on->copy()->addDay())->toDateString());
        // What had already arrived is kept.
        $this->assertSame(BillDateStatus::Paid, $paycheck->dates->sole()->status);
    }

    public function test_deleting_a_category_moves_a_paychecks_line_and_counts_it(): void
    {
        $paycheck = $this->saved();
        $other = Category::factory()->for($this->user)->create();

        $this->getJson("/categories/{$this->tax->id}/deletion-impact")->assertJsonPath('bills', 1);
        $this->deleteJson("/categories/{$this->tax->id}", ['replacement_category_id' => $other->id])->assertSuccessful();

        $this->assertSame($other->id, $paycheck->lines()->where('amount', '<', 0)->sole()->category_id);
    }

    public function test_deleting_a_paycheck_takes_its_lines_and_leaves_the_deposit(): void
    {
        $paycheck = $this->saved();
        $this->delete("/bills/{$paycheck->id}")->assertRedirect();

        $this->assertSame(0, BillLine::query()->count());
        $this->assertSame(2, $this->account->transactions()->sole()->splits()->count());
    }
}
