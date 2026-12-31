<?php

namespace Tests\Feature;

use App\Enums\BillDateStatus;
use App\Enums\BillDirection;
use App\Enums\BillFrequency;
use App\Models\Account;
use App\Models\Bill;
use App\Models\BillDate;
use App\Models\Category;
use App\Models\Transaction;
use App\Models\User;
use App\Models\UserSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The bill rule (docs/bills-rules.md): a bill is an expectation, its due dates
 * are worked out rather than stored, and answering one is optional.
 */
class BillTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Category $category;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-30 12:00:00');
        $this->user = $this->signIn();
        $this->category = Category::factory()->for($this->user)->create(['name' => 'Streaming services']);
    }

    private function bill(array $attributes = []): Bill
    {
        return Bill::factory()->for($this->user)->create($attributes + [
            'name' => 'Netflix', 'amount' => 15.99, 'frequency' => BillFrequency::Monthly,
            'anchor_on' => '2027-01-05', 'category_id' => $this->category->id,
        ]);
    }

    private function payload(array $attributes = []): array
    {
        return $attributes + [
            'name' => 'Netflix', 'amount' => '15.99', 'frequency' => 'monthly',
            'next_due_on' => '2027-01-05', 'category_id' => $this->category->id,
        ];
    }

    private function next(Bill $bill): ?string
    {
        return $bill->fresh()->agenda()->next?->on->toDateString();
    }

    private function unanswered(Bill $bill): ?string
    {
        return $bill->fresh()->agenda()->unanswered?->on->toDateString();
    }

    // The page

    public function test_the_page_lists_bills_by_due_date_with_what_they_cost_a_year(): void
    {
        $this->bill();
        $this->bill(['name' => 'Car insurance', 'amount' => 600, 'frequency' => BillFrequency::Semiannual, 'anchor_on' => '2026-12-31']);

        $this->get('/bills')->assertOk()
            ->assertSeeInOrder(['Car insurance', 'Due tomorrow', '$1,200.00', 'Netflix', 'Due in 6 days', '$191.88', 'Total', '$1,391.88'])
            ->assertSee('about $115.99 a month');
    }

    public function test_paused_and_ended_bills_are_listed_apart_and_left_out_of_the_total(): void
    {
        $this->bill();
        $this->bill(['name' => 'Gym', 'amount' => 40, 'paused_at' => now()]);
        $this->bill(['name' => 'Old phone', 'amount' => 50, 'anchor_on' => '2026-01-05', 'ends_on' => '2026-11-30']);

        $this->get('/bills')->assertOk()
            ->assertSeeInOrder(['Netflix', 'Total', '$191.88', 'Paused and ended', 'Gym', 'paused Dec 30, 2026', 'Old phone', 'ended Nov 30, 2026']);
    }

    public function test_money_coming_in_is_in_no_total(): void
    {
        $this->bill();
        $this->bill(['name' => 'Employer', 'amount' => 3500, 'direction' => BillDirection::In]);

        $this->get('/bills')->assertOk()->assertSeeInOrder(['Total', '$191.88', 'Paychecks', 'Employer']);
    }

    public function test_a_bill_can_come_twice_a_month(): void
    {
        $twice = $this->payload(['frequency' => 'semimonthly', 'next_due_on' => '2027-01-01']);
        $this->postJson('/bills', $twice)->assertJsonValidationErrors('second_day');
        $this->postJson('/bills', $twice + ['second_day' => '1'])->assertJsonValidationErrors('second_day');

        $this->post('/bills', $twice + ['second_day' => '15'])->assertSessionHasNoErrors();
        $bill = Bill::forUser()->sole();
        $this->assertSame(383.76, $bill->annual());
        $this->travelTo('2027-01-02 12:00:00');
        $this->assertSame('2027-01-15', $this->next($bill));

        // Another frequency has no second day, posted or not.
        $this->put("/bills/{$bill->id}", $this->payload(['second_day' => '15']))->assertSessionHasNoErrors();
        $this->assertNull($bill->fresh()->second_day);
    }

    public function test_a_bill_is_escaped_into_the_edit_button(): void
    {
        $this->bill(['name' => '"><b>x</b>', 'note' => '" onclick="x']);

        $this->get('/bills')->assertOk()
            ->assertDontSee('<b>x</b>', false)
            ->assertDontSee('" onclick="x', false);
    }

    // Adding and editing

    public function test_adding_a_bill(): void
    {
        $account = Account::factory()->for($this->user)->create();

        $this->post('/bills', $this->payload([
            'amount' => '$1,015.99', 'amount_varies' => '1', 'account_id' => $account->id, 'note' => 'Shared plan',
        ]))->assertRedirect('/bills')->assertSessionHas('status', 'Bill added.');

        $bill = Bill::query()->sole();
        $this->assertSame($this->user->id, $bill->user_id);
        $this->assertSame(BillDirection::Out, $bill->direction);
        $this->assertSame('1015.99', $bill->amount);
        $this->assertTrue($bill->amount_varies);
        $this->assertSame($account->id, $bill->account_id);
        $this->assertSame('2027-01-05', $this->next($bill));
        $this->assertSame(0, Transaction::query()->count());
    }

    public function test_what_a_bill_may_not_be(): void
    {
        $income = Category::factory()->for($this->user)->income()->create();
        $foreign = Category::factory()->create();

        foreach ([
            'name' => '', 'amount' => '0', 'frequency' => 'daily', 'next_due_on' => 'soon', 'category_id' => '',
        ] as $field => $value) {
            $this->post('/bills', $this->payload([$field => $value]))->assertSessionHasErrors($field);
        }
        $this->post('/bills', $this->payload(['category_id' => $income->id]))->assertSessionHasErrors('category_id');
        $this->post('/bills', $this->payload(['category_id' => $foreign->id]))->assertSessionHasErrors('category_id');
        $this->post('/bills', $this->payload(['ends_on' => '2027-01-04']))->assertSessionHasErrors('ends_on');

        $this->assertSame(0, Bill::query()->count());
    }

    public function test_the_schedule_and_the_direction_cannot_be_posted(): void
    {
        $this->post('/bills', $this->payload([
            'direction' => 'in', 'anchor_on' => '2001-01-01', 'active_from' => '2001-01-01', 'paused_at' => '2001-01-01',
        ]))->assertSessionHasNoErrors();

        $bill = Bill::query()->sole();
        $this->assertSame(BillDirection::Out, $bill->direction);
        $this->assertSame('2027-01-05', $bill->anchor_on->toDateString());
        $this->assertNull($bill->active_from);
        $this->assertNull($bill->paused_at);
    }

    public function test_an_account_with_no_categories_can_still_add_a_bill(): void
    {
        $this->signIn();

        $this->get('/bills')->assertOk()->assertDontSee('id="billCategory"', false);
        $this->post('/bills', $this->payload(['category_id' => null]))->assertSessionHasNoErrors();
    }

    public function test_with_accounts_off_the_page_works_and_keeps_an_existing_link(): void
    {
        $account = Account::factory()->for($this->user)->create(['name' => 'Everyday']);
        $bill = $this->bill(['account_id' => $account->id]);
        UserSetting::query()->updateOrCreate(['user_id' => $this->user->id], ['accounts_enabled' => false]);
        $this->signIn($this->user->fresh());

        $this->get('/bills')->assertOk()->assertSee('Netflix')->assertDontSee('Everyday')->assertDontSee('id="billAccount"', false);
        $this->put("/bills/{$bill->id}", $this->payload(['account_id' => $account->id]))->assertSessionHasErrors('account_id');
        $this->put("/bills/{$bill->id}", $this->payload(['name' => 'Films']))->assertSessionHasNoErrors();

        $this->assertSame('Films', $bill->fresh()->name);
        $this->assertSame($account->id, $bill->fresh()->account_id);
    }

    public function test_an_edit_that_leaves_the_date_alone_keeps_the_day_of_the_month(): void
    {
        $this->travelTo('2027-02-10 12:00:00');
        $bill = $this->bill(['anchor_on' => '2026-08-31']);
        $this->assertSame('2027-02-28', $this->next($bill));

        $this->put("/bills/{$bill->id}", $this->payload(['next_due_on' => '2027-02-28', 'amount' => '17.99']))
            ->assertSessionHasNoErrors();

        $this->assertSame('17.99', $bill->fresh()->amount);
        $this->travelTo('2027-03-10 12:00:00');
        $this->assertSame('2027-03-31', $this->next($bill));
    }

    public function test_a_new_next_date_restarts_the_schedule_and_keeps_what_was_paid(): void
    {
        $bill = $this->bill(['anchor_on' => '2026-11-05']);
        foreach (['2026-11-05' => 'paid', '2026-12-05' => 'changed', '2027-01-05' => 'skipped'] as $day => $status) {
            BillDate::factory()->for($this->user)->for($bill)->create([
                'due_on' => $day, 'status' => $status, 'moved_to' => $status === 'changed' ? '2027-01-02' : null,
            ]);
        }

        $this->put("/bills/{$bill->id}", $this->payload(['next_due_on' => '2027-01-05', 'frequency' => 'quarterly']))
            ->assertSessionHasNoErrors();

        $this->assertSame(['2026-11-05'], $bill->fresh()->dates->map(fn ($date) => $date->due_on->toDateString())->all());
        $this->assertSame('2027-01-05', $this->next($bill));
        $this->assertNull($this->unanswered($bill));
    }

    // One due date

    public function test_marking_a_date_paid_moves_on_to_the_next(): void
    {
        $bill = $this->bill(['anchor_on' => '2026-12-28']);
        $this->assertSame('2026-12-28', $this->unanswered($bill));
        $this->get('/bills')->assertSee('Not marked paid')->assertSee('Then Jan 28, 2027');

        $this->put("/bills/{$bill->id}/dates/2026-12-28", ['status' => 'paid', 'amount' => '$16.50', 'paid_on' => '2026-12-29'])
            ->assertRedirect('/bills')->assertSessionHas('status', 'Marked paid.');

        $date = BillDate::query()->sole();
        $this->assertSame([$this->user->id, '16.50', '2026-12-29'], [$date->user_id, $date->amount, $date->paid_on->toDateString()]);
        $this->assertNull($this->unanswered($bill));
        $this->assertSame('2027-01-28', $this->next($bill));
        $this->get('/bills')->assertSee('Paid $16.50 on Dec 29, 2026')->assertDontSee('Not marked paid');
        $this->assertSame(0, Transaction::query()->count());
    }

    public function test_a_date_can_be_paid_early_or_skipped_and_undone(): void
    {
        $bill = $this->bill();

        $this->put("/bills/{$bill->id}/dates/2027-01-05", ['status' => 'skipped'])->assertSessionHasNoErrors();
        $this->assertSame('2027-02-05', $this->next($bill));

        $this->put("/bills/{$bill->id}/dates/2027-01-05", ['status' => 'paid', 'amount' => 15.99, 'paid_on' => '2026-12-30'])
            ->assertSessionHasNoErrors();
        $this->assertSame('2027-02-05', $this->next($bill));
        $this->assertSame(BillDateStatus::Paid, BillDate::query()->sole()->status);

        $this->delete("/bills/{$bill->id}/dates/2027-01-05")->assertRedirect('/bills');
        $this->assertSame('2027-01-05', $this->next($bill));
        $this->assertSame(0, BillDate::query()->count());
    }

    public function test_one_date_can_be_due_on_another_day_for_another_amount(): void
    {
        $bill = $this->bill();

        $this->put("/bills/{$bill->id}/dates/2027-01-05", ['status' => 'changed', 'moved_to' => '2027-01-09', 'amount' => 20])
            ->assertSessionHasNoErrors();

        $next = $bill->fresh()->agenda()->next;
        $this->assertSame(['2027-01-09', '2027-01-05', 20.0], [$next->on->toDateString(), $next->scheduled->toDateString(), $next->amount]);
        $this->get('/bills')->assertSee('moved from Jan 5')->assertSee('$20.00')->assertSee('$191.88');

        // Paid, then undone: it goes back to waiting on the new day.
        $this->put("/bills/{$bill->id}/dates/2027-01-05", ['status' => 'paid', 'amount' => 20, 'paid_on' => '2026-12-30']);
        $this->assertSame('2027-02-05', $this->next($bill));
        $this->delete("/bills/{$bill->id}/dates/2027-01-05");
        $this->assertSame('2027-01-09', $this->next($bill));

        // Put back to what the schedule says, there is nothing left to store.
        $this->put("/bills/{$bill->id}/dates/2027-01-05", ['status' => 'changed', 'moved_to' => '2027-01-05', 'amount' => '15.99']);
        $this->assertSame(0, BillDate::query()->count());
    }

    public function test_a_date_moved_past_the_one_after_it_is_not_lost(): void
    {
        $bill = $this->bill();
        $this->put("/bills/{$bill->id}/dates/2027-01-05", ['status' => 'changed', 'moved_to' => '2027-02-20', 'amount' => '15.99']);

        $this->assertSame('2027-02-05', $this->next($bill));
        $this->travelTo('2027-02-06 12:00:00');
        $this->assertSame('2027-02-20', $this->next($bill));
    }

    public function test_only_dates_on_the_schedule_can_be_answered(): void
    {
        $bill = $this->bill();
        $paid = ['status' => 'paid', 'amount' => 1, 'paid_on' => '2026-12-30'];

        $this->put("/bills/{$bill->id}/dates/2027-01-06", $paid)->assertNotFound();
        $this->put("/bills/{$bill->id}/dates/2026-12-05", $paid)->assertNotFound();
        $this->put("/bills/{$bill->id}/dates/2027-02-31", $paid)->assertNotFound();
        $this->delete("/bills/{$bill->id}/dates/2027-01-05")->assertNotFound();
        $this->put("/bills/{$bill->id}/dates/2027-01-05", ['paid_on' => '2026-12-31'] + $paid)->assertSessionHasErrors('paid_on');
        $this->put("/bills/{$bill->id}/dates/2027-01-05", ['status' => 'paid'])->assertSessionHasErrors(['amount', 'paid_on']);
    }

    public function test_only_the_latest_past_date_asks_for_an_answer(): void
    {
        $bill = $this->bill(['anchor_on' => '2025-01-05']);

        $this->assertSame('2026-12-05', $this->unanswered($bill));

        // Answering a later date settles the ones before it.
        $this->put("/bills/{$bill->id}/dates/2026-12-05", ['status' => 'skipped']);
        $this->assertNull($this->unanswered($bill));
    }

    // Pausing, ending and starting again

    public function test_a_bill_can_be_paused_and_started_again_without_asking_about_the_gap(): void
    {
        $bill = $this->bill(['anchor_on' => '2026-12-31']);
        $this->put("/bills/{$bill->id}/state", ['state' => 'paused'])->assertRedirect('/bills');
        $this->assertTrue($bill->fresh()->isPaused());

        $this->travelTo('2027-04-10 12:00:00');
        $this->put("/bills/{$bill->id}/state", ['state' => 'active']);

        $this->assertFalse($bill->fresh()->isPaused());
        $this->assertNull($this->unanswered($bill));
        $this->assertSame('2027-04-30', $this->next($bill));

        // From here on a date that goes by does ask, and the 31st is remembered.
        $this->travelTo('2027-05-02 12:00:00');
        $this->assertSame('2027-04-30', $this->unanswered($bill));
        $this->assertSame('2027-05-31', $this->next($bill));
    }

    public function test_ending_a_bill_leaves_no_date_not_even_one_moved_later(): void
    {
        $bill = $this->bill(['anchor_on' => '2026-12-30']);
        $this->put("/bills/{$bill->id}/dates/2026-12-30", ['status' => 'changed', 'moved_to' => '2027-01-03', 'amount' => '15.99']);

        $this->put("/bills/{$bill->id}/state", ['state' => 'ended']);
        $this->assertTrue($bill->fresh()->hasEnded());

        $this->put("/bills/{$bill->id}/state", ['state' => 'active']);
        $this->assertNull($bill->fresh()->ends_on);
        $this->assertSame('2026-12-30', $this->next($bill));
    }

    public function test_an_ended_bill_can_be_renamed_and_brought_back_by_its_end_date(): void
    {
        $bill = $this->bill(['anchor_on' => '2026-01-05', 'ends_on' => '2026-06-30']);
        $payload = $this->payload(['name' => 'Netflix (old)', 'next_due_on' => '2027-01-05']);

        $this->put("/bills/{$bill->id}", $payload + ['ends_on' => '2026-06-30'])->assertSessionHasNoErrors();
        $this->assertTrue($bill->fresh()->hasEnded());

        $this->put("/bills/{$bill->id}", $payload + ['ends_on' => ''])->assertSessionHasNoErrors();
        $this->assertSame('2027-01-05', $this->next($bill));
        $this->assertNull($this->unanswered($bill));
    }

    // Whose it is, and what it outlives

    public function test_another_users_bill_is_not_found(): void
    {
        $bill = Bill::factory()->create(['anchor_on' => '2027-01-05']);

        $this->put("/bills/{$bill->id}", $this->payload())->assertNotFound();
        $this->put("/bills/{$bill->id}/state", ['state' => 'ended'])->assertNotFound();
        $this->put("/bills/{$bill->id}/dates/2027-01-05", ['status' => 'skipped'])->assertNotFound();
        $this->delete("/bills/{$bill->id}")->assertNotFound();
        $this->assertModelExists($bill);
    }

    public function test_deleting_a_bill_takes_its_dates_and_deleting_its_account_does_not_take_it(): void
    {
        $account = Account::factory()->for($this->user)->create();
        $bill = $this->bill(['account_id' => $account->id]);
        BillDate::factory()->for($this->user)->for($bill)->create();

        $account->delete();
        $this->assertNull($bill->fresh()->account_id);

        $this->delete("/bills/{$bill->id}")->assertRedirect('/bills');
        $this->assertSame(0, BillDate::query()->count());
    }

    public function test_the_day_is_the_readers(): void
    {
        UserSetting::query()->updateOrCreate(['user_id' => $this->user->id], ['timezone' => 'America/New_York']);
        $this->signIn($this->user->fresh());
        $bill = $this->bill(['anchor_on' => '2026-12-30']);

        // Already the 31st in UTC, and still the evening of the 30th for them.
        $this->travelTo('2026-12-31 02:00:00');
        $this->get('/bills')->assertSee('Due today')->assertDontSee('Not marked paid');
        $this->assertSame('2026-12-30', $this->next($bill));
    }
}
