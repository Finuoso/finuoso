<?php

namespace Tests\Feature;

use App\Enums\BillDateStatus;
use App\Enums\BillDirection;
use App\Enums\BillFrequency;
use App\Enums\TransactionSource;
use App\Import\LedgerWriter;
use App\Models\Account;
use App\Models\Bill;
use App\Models\BillDate;
use App\Models\Category;
use App\Models\DashboardWidget;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The matching rule in docs/bills-rules.md: which transaction paid which due date. */
class BillMatchingTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Account $account;

    private Category $line;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-30 12:00:00');
        $this->user = $this->signIn();
        $this->account = Account::factory()->for($this->user)->create();
        $this->line = Category::factory()->for($this->user)->create();
    }

    private function bill(array $overrides = []): Bill
    {
        return Bill::factory()->for($this->user)->create($overrides + [
            'name' => 'Netflix', 'amount' => 15.99, 'amount_varies' => false, 'frequency' => BillFrequency::Monthly,
            'anchor_on' => '2026-12-20', 'category_id' => $this->line->id,
        ]);
    }

    private function pay(string $date, float $amount = -15.99, string $payee = 'NETFLIX.COM', array $extra = []): Transaction
    {
        return Transaction::factory()->for($this->user)->for($this->account)->create($extra + [
            'date' => $date, 'amount' => $amount, 'payee' => $payee,
        ]);
    }

    private function answer(Bill $bill): ?BillDate
    {
        return $bill->fresh()->agenda()->answered;
    }

    public function test_a_payment_marks_its_due_date_paid_and_is_left_as_it_is(): void
    {
        $bill = $this->bill();
        $paid = $this->pay('2026-12-22');

        $row = $this->answer($bill);
        $this->assertSame('2026-12-20', $row->due_on->toDateString());
        $this->assertSame(['15.99', '2026-12-22', $paid->id], [$row->amount, $row->paid_on->toDateString(), $row->transaction_id]);
        $this->assertSame('2027-01-20', $bill->fresh()->agenda()->current()->on->toDateString());
        $this->get('/bills')->assertSee('See it')->assertDontSee('Not marked paid');
    }

    public function test_what_does_not_look_like_the_payment_marks_nothing(): void
    {
        $bill = $this->bill();
        $this->pay('2026-12-22', -15.99, 'HULU');
        $this->pay('2026-12-22', 15.99);
        $this->pay('2026-12-22', -80);
        $this->pay('2026-12-10');
        $this->pay('2026-12-22', -15.99, 'NETFLIX.COM', ['user_id' => User::factory()->create()->id]);

        $this->assertNull($this->answer($bill));
    }

    public function test_a_price_rise_and_a_varying_bill_still_match(): void
    {
        $steady = $this->bill();
        $this->pay('2026-12-20', -17.99);
        $power = $this->bill(['name' => 'City Power', 'amount' => 100, 'amount_varies' => true]);
        $this->pay('2026-12-21', -240, 'CITY POWER 4471');

        $this->assertSame('17.99', $this->answer($steady)->amount);
        $this->assertSame('240.00', $this->answer($power)->amount);
        // The bill's own amount is the reader's to change.
        $this->assertSame('15.99', $steady->fresh()->amount);
    }

    public function test_one_transaction_pays_one_bill_and_one_date_takes_one(): void
    {
        $this->bill();
        $this->bill();
        $this->pay('2026-12-20');
        $this->assertSame(1, BillDate::query()->count());

        $this->pay('2026-12-21');
        $this->pay('2026-12-22');
        $this->assertSame(2, BillDate::query()->count());
    }

    public function test_an_import_matches_without_anyone_signed_in(): void
    {
        $bill = $this->bill();
        auth()->logout();
        app(LedgerWriter::class)->write($this->account, [
            ['date' => '2026-12-21', 'payee' => 'NETFLIX.COM', 'memo' => null, 'amount' => -15.99, 'category_id' => null],
        ], TransactionSource::Sync);

        $row = BillDate::query()->sole();
        $this->assertSame([$bill->id, $this->user->id], [$row->bill_id, $row->user_id]);
    }

    public function test_a_payment_corrected_later_keeps_its_date_in_step(): void
    {
        $bill = $this->bill();
        $paid = $this->pay('2026-12-22');
        $paid->update(['amount' => -16.99, 'date' => '2026-12-21', 'payee' => 'Something else']);

        $row = $this->answer($bill);
        $this->assertSame(['16.99', '2026-12-21', $paid->id], [$row->amount, $row->paid_on->toDateString(), $row->transaction_id]);
    }

    public function test_an_undone_match_is_not_made_again(): void
    {
        $bill = $this->bill();
        $paid = $this->pay('2026-12-22');

        $this->delete("/bills/{$bill->id}/dates/2026-12-20")->assertRedirect('/bills');
        $agenda = $bill->fresh()->agenda();
        $this->assertNull($agenda->answered);
        $this->assertSame(['2026-12-20', 15.99], [$agenda->unanswered->on->toDateString(), $agenda->unanswered->amount]);

        $paid->update(['payee' => 'NETFLIX.COM 2']);
        $this->pay('2026-12-23');
        $this->assertNull($this->answer($bill));

        // Changing the date back to what the schedule says keeps the memory of it.
        $this->put("/bills/{$bill->id}/dates/2026-12-20", ['status' => 'changed', 'moved_to' => '2026-12-20', 'amount' => '15.99'])->assertSessionHasNoErrors();
        $this->assertTrue(BillDate::query()->sole()->by_hand);

        // The reader may still answer it.
        $this->put("/bills/{$bill->id}/dates/2026-12-20", ['status' => 'paid', 'paid_on' => '2026-12-28', 'amount' => '15.99'])->assertSessionHasNoErrors();
        $this->assertSame(BillDateStatus::Paid, $this->answer($bill)->status);
    }

    public function test_skipped_paused_and_restarted_dates_are_left_alone(): void
    {
        $skipped = $this->bill();
        $this->put("/bills/{$skipped->id}/dates/2026-12-20", ['status' => 'skipped'])->assertSessionHasNoErrors();
        $this->pay('2026-12-20');
        $this->assertSame(BillDateStatus::Skipped, $this->answer($skipped)->status);

        $paused = $this->bill(['name' => 'Hulu']);
        $paused->pause();
        $this->pay('2026-12-20', -15.99, 'HULU');
        $this->assertNull($this->answer($paused));

        $paused->restart();
        $this->pay('2026-12-21', -15.99, 'HULU');
        $this->assertNull($this->answer($paused));
    }

    public function test_adding_a_bill_finds_a_payment_already_in_the_ledger(): void
    {
        $this->pay('2026-12-19', -13);
        $exact = $this->pay('2026-12-23');

        $this->post('/bills', ['name' => 'Video', 'merchant' => 'NETFLIX.COM', 'amount' => '15.99', 'frequency' => 'monthly', 'next_due_on' => '2026-12-20', 'category_id' => $this->line->id])
            ->assertSessionHasNoErrors();

        $bill = Bill::forUser()->sole();
        $this->assertSame('netflix', $bill->merchant_key);
        $this->assertSame($exact->id, $this->answer($bill)->transaction_id);
    }

    public function test_marking_paid_by_hand_finds_the_payment_and_learns_its_payee(): void
    {
        $bill = $this->bill(['name' => 'Car insurance', 'amount' => 120]);
        $paid = $this->pay('2026-12-21', -120, 'GEICO AUTO');

        $this->put("/bills/{$bill->id}/dates/2026-12-20", ['status' => 'paid', 'paid_on' => '2026-12-20', 'amount' => '120'])
            ->assertSessionHas('status', 'Marked paid. Matched to GEICO AUTO on Dec 21.');
        $this->assertSame($paid->id, $this->answer($bill)->transaction_id);
        $this->assertSame('geico auto', $bill->fresh()->merchant_key);

        $this->travelTo('2027-01-21 12:00:00');
        $this->pay('2027-01-20', -120, 'GEICO AUTO');
        $this->assertSame('2027-01-20', $this->answer($bill)->due_on->toDateString());
    }

    public function test_two_payments_that_could_be_it_are_not_guessed_between(): void
    {
        $bill = $this->bill(['name' => 'Rent', 'amount' => 120]);
        $this->pay('2026-12-21', -120, 'A');
        $this->pay('2026-12-20', -120, 'B');

        $this->put("/bills/{$bill->id}/dates/2026-12-20", ['status' => 'paid', 'paid_on' => '2026-12-20', 'amount' => '120'])
            ->assertSessionHas('status', 'Marked paid.');
        $this->assertNull($this->answer($bill)->transaction_id);
    }

    public function test_the_payee_field_is_kept_when_accounts_are_off(): void
    {
        $bill = $this->bill(['name' => 'Car insurance']);
        $bill->forceFill(['merchant_key' => 'geico auto'])->save();
        $form = ['name' => 'Car insurance', 'amount' => '15.99', 'frequency' => 'monthly', 'next_due_on' => $bill->nextDueOn()->toDateString(), 'category_id' => $this->line->id];

        $this->put("/bills/{$bill->id}", $form)->assertSessionHasNoErrors();
        $this->assertSame('geico auto', $bill->fresh()->merchant_key);

        $this->put("/bills/{$bill->id}", $form + ['merchant' => ''])->assertSessionHasNoErrors();
        $this->assertNull($bill->fresh()->merchant_key);
    }

    // Record payment

    public function test_record_payment_fills_the_form_and_answers_the_date_however_early(): void
    {
        $bill = $this->bill(['anchor_on' => '2027-01-20', 'account_id' => $this->account->id]);
        $this->get('/bills')->assertSee('Record payment');
        $this->get("/accounts/{$this->account->id}/ledger?bill={$bill->id}")->assertOk()
            ->assertSee('data-bill="'.$bill->id.'"', false)->assertSee('data-date="2026-12-30"', false);

        $this->post("/accounts/{$this->account->id}/transactions", ['date' => '2026-12-30', 'payee' => 'Netflix', 'amount' => '15.99', 'direction' => 'outflow', 'bill_id' => $bill->id])
            ->assertSessionHas('status', 'Transaction added, and Netflix marked paid.');
        $this->assertSame('2027-01-20', $this->answer($bill)->due_on->toDateString());
    }

    public function test_another_users_bill_cannot_be_recorded(): void
    {
        $theirs = Bill::factory()->create();
        $this->get("/accounts/{$this->account->id}/ledger?bill={$theirs->id}")->assertOk()->assertDontSee('recordBillPayment" data-bs-toggle', false);
        $this->postJson("/accounts/{$this->account->id}/transactions", ['date' => '2026-12-30', 'payee' => 'X', 'amount' => '1', 'direction' => 'outflow', 'bill_id' => $theirs->id])
            ->assertJsonValidationErrors('bill_id');
    }

    // Paychecks

    public function test_a_matched_payday_offers_the_breakdown_and_does_not_apply_it(): void
    {
        $paycheck = $this->bill(['name' => 'Acme Payroll', 'direction' => BillDirection::In, 'amount' => 3500, 'frequency' => BillFrequency::Biweekly, 'anchor_on' => '2026-12-18']);
        $paycheck->lines()->create(['category_id' => null, 'amount' => 4500]);
        $paycheck->lines()->create(['category_id' => $this->line->id, 'amount' => -1000]);
        $deposit = $this->pay('2026-12-18', 3600, 'ACME PAYROLL');

        $this->assertSame($deposit->id, $this->answer($paycheck)->transaction_id);
        $this->assertFalse($deposit->fresh()->isSplit());
        $this->get('/bills')->assertSee('Break it down');

        $deposit->splits()->create(['category_id' => null, 'amount' => 3600]);
        $this->get('/bills')->assertDontSee('Break it down');
    }

    public function test_a_bonus_marks_no_payday(): void
    {
        $paycheck = $this->bill(['name' => 'Acme Payroll', 'direction' => BillDirection::In, 'amount' => 3500, 'frequency' => BillFrequency::Biweekly, 'anchor_on' => '2026-12-18']);
        $this->pay('2026-12-19', 9000, 'ACME PAYROLL');

        $this->assertNull($this->answer($paycheck));
    }

    // Dashboard

    public function test_the_widget_lists_what_is_due_and_keeps_the_payday_apart(): void
    {
        DashboardWidget::factory()->for($this->user)->create(['type' => 'upcoming-bills', 'settings' => []]);
        $this->get('/dashboard')->assertOk()->assertSee('No bills yet.');

        $this->bill(['anchor_on' => '2027-01-05']);
        $this->bill(['name' => 'Car tax', 'frequency' => BillFrequency::Annual, 'anchor_on' => '2027-06-01']);
        $this->bill(['name' => 'Acme Payroll', 'direction' => BillDirection::In, 'amount' => 3500, 'anchor_on' => '2027-01-08']);

        $this->get('/dashboard')->assertOk()->assertSeeInOrder(['Netflix', 'Jan 5', 'Next payday', 'Jan 8', '$3,500'])->assertDontSee('Car tax');
    }
}
