<?php

namespace Tests\Feature;

use App\Enums\AccountType;
use App\Enums\BillDateStatus;
use App\Enums\BillFrequency;
use App\Enums\GoalTargetSource;
use App\Guidance\Nudge;
use App\Models\Account;
use App\Models\Bill;
use App\Models\Category;
use App\Models\SavingsGoal;
use App\Models\Transaction;
use App\Models\User;
use App\Services\GuidanceEvaluator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** The bill-reminder, not-seen and price rules, and a goal that saves for a bill (docs/bills-rules.md). */
class BillWatchTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Category $line;

    private Account $checking;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-11-16 12:00:00');
        $this->user = $this->signIn();
        $this->line = Category::factory()->for($this->user)->create(['name' => 'Insurance']);
        $this->checking = Account::factory()->for($this->user)->create(['type' => AccountType::Checking]);
    }

    private function bill(array $overrides = []): Bill
    {
        return Bill::factory()->for($this->user)->create($overrides + [
            'name' => 'Netflix', 'amount' => 15.99, 'amount_varies' => false, 'frequency' => BillFrequency::Monthly,
            'anchor_on' => '2026-08-05', 'category_id' => $this->line->id,
        ]);
    }

    private function pay(string $payee, float $amount, string $date): Transaction
    {
        return Transaction::factory()->create(['account_id' => $this->checking->id, 'user_id' => $this->user->id,
            'payee' => $payee, 'amount' => -$amount, 'date' => $date, 'category_id' => null]);
    }

    private function nudge(string $key): ?Nudge
    {
        return app(GuidanceEvaluator::class)->refresh($this->user)->showing()->firstWhere('key', $key);
    }

    public function test_a_yearly_bill_speaks_as_many_days_ahead_as_was_asked(): void
    {
        $bill = $this->bill(['name' => 'Car insurance', 'amount' => 1200, 'frequency' => BillFrequency::Annual, 'anchor_on' => '2026-12-01']);
        $this->assertNull($this->nudge('bill-reminder'), 'nobody asked');

        $bill->update(['remind_days' => 14]);
        $this->assertNull($this->nudge('bill-reminder'), 'fifteen days off');

        $this->travelTo('2026-11-17 12:00:00');
        $nudge = $this->nudge('bill-reminder');
        $this->assertSame('Bill due Dec 1: Car insurance', $nudge->title);
        $this->assertStringNotContainsStringIgnoringCase('email', $nudge->body);

        // Answered, so quiet until the next one it was asked about.
        $this->putJson('/guidance/bill-reminder', ['action' => 'dismiss'])->assertOk();
        $this->assertNull($this->nudge('bill-reminder'));
        $this->bill(['name' => 'Domain', 'frequency' => BillFrequency::Annual, 'anchor_on' => '2026-11-20', 'remind_days' => 7]);
        $this->assertSame('2 bills are due soon, the first on Nov 20', $this->nudge('bill-reminder')->title);

        $this->put("/bills/{$bill->id}/dates/2026-12-01", ['status' => 'skipped'])->assertRedirect();
        $this->assertSame('Bill due Nov 20: Domain', $this->nudge('bill-reminder')->title);
    }

    public function test_a_monthly_bill_speaks_for_its_trial_and_not_after_it(): void
    {
        $this->post('/bills', ['name' => 'Streaming', 'amount' => '14.99', 'frequency' => 'monthly', 'next_due_on' => '2026-11-18',
            'trial' => '1', 'remind_days' => '3', 'category_id' => $this->line->id])->assertRedirect();
        $bill = Bill::sole();

        $this->assertSame('Free trial ends Nov 18: Streaming', $this->nudge('bill-reminder')->title);
        $this->get('/bills')->assertSee('Free trial');

        $this->travelTo('2026-12-17 12:00:00');
        $this->assertNull($this->nudge('bill-reminder'));
        $this->assertFalse($bill->fresh()->onTrial($bill->fresh()->agenda()));

        // Saved for a monthly bill that is no trial, it could never speak.
        $this->put("/bills/{$bill->id}", ['name' => 'Streaming', 'amount' => '14.99', 'frequency' => 'monthly', 'next_due_on' => '2026-12-18',
            'remind_days' => '3', 'category_id' => $this->line->id])->assertRedirect();
        $this->assertNull($bill->fresh()->remind_days);
    }

    public function test_a_bill_is_not_seen_only_once_the_account_has_moved_past_it(): void
    {
        $this->bill();
        $this->assertNull($this->nudge('bill-not-seen'), 'never paid from the ledger');

        $this->pay('NETFLIX.COM', 15.99, '2026-10-05');
        $this->travelTo('2026-11-20 12:00:00');
        $this->assertNull($this->nudge('bill-not-seen'), 'the sync has stopped');

        $this->pay('Grocer', 40, '2026-11-12');
        $this->assertNull($this->nudge('bill-not-seen'), 'it may still be on its way');

        $this->pay('Grocer', 40, '2026-11-13');
        $nudge = $this->nudge('bill-not-seen');
        $this->assertSame('Bill not seen since Oct 5: Netflix', $nudge->title);
        $this->assertStringContainsString('Netflix', $nudge->body, 'the suggestions page has no title to name it');
        $this->assertStringNotContainsStringIgnoringCase('cancel', $nudge->body);
        $this->get('/bills')->assertSee('No payment for this one in your ledger');

        $this->user->settings()->updateOrCreate([], ['accounts_enabled' => false]);
        $this->user->unsetRelation('settings');
        $this->get('/bills')->assertOk()->assertDontSee('No payment for this one in your ledger');
    }

    public function test_a_price_rise_is_offered_and_taken(): void
    {
        $bill = $this->bill();
        $this->pay('NETFLIX.COM', 17.99, '2026-11-05');

        $nudge = $this->nudge('bill-price-rose');
        $this->assertSame('Bill went up to $17.99: Netflix', $nudge->title);
        $this->assertStringContainsString('$24.00 more a year', $nudge->body);
        $this->assertSame('15.99', $bill->fresh()->amount, 'it never follows a payment by itself');

        $this->put("/bills/{$bill->id}/price", ['amount' => '99.00'])->assertRedirect();
        $this->assertSame('15.99', $bill->fresh()->amount);

        $this->postJson('/guidance/bill-price-rose/act', ['token' => $nudge->action->token])->assertOk();
        $this->assertSame('17.99', $bill->fresh()->amount);
        $this->assertNull($this->nudge('bill-price-rose'));
    }

    public function test_the_page_takes_the_new_price_too(): void
    {
        $bill = $this->bill();
        $this->pay('NETFLIX.COM', 17.99, '2026-11-05');

        $this->get('/bills')->assertSee('Last paid')->assertSee(route('bills.price', $bill), false);
        $this->put("/bills/{$bill->id}/price", ['amount' => '17.99'])->assertRedirect();
        $this->assertSame('17.99', $bill->fresh()->amount);

        $other = Bill::factory()->for(User::factory())->create();
        $this->put("/bills/{$other->id}/price", ['amount' => '1.00'])->assertNotFound();
    }

    public function test_a_payment_dated_today_is_found_on_either_database(): void
    {
        $this->pay('NETFLIX.COM', 15.99, '2026-11-16');
        $this->post('/bills', ['name' => 'Netflix', 'amount' => '15.99', 'frequency' => 'monthly', 'next_due_on' => '2026-11-16', 'category_id' => $this->line->id])->assertRedirect();
        $this->assertSame('2026-11-16', Bill::sole()->dates()->sole()->paid_on->toDateString());

        // Marked by hand, three days before the bank's date for it.
        $this->pay('GEICO *AUTO', 90, '2026-11-15');
        $bill = $this->bill(['name' => 'Car insurance', 'amount' => 90, 'anchor_on' => '2026-11-12']);
        $this->put("/bills/{$bill->id}/dates/2026-11-12", ['status' => 'paid', 'amount' => '90', 'paid_on' => '2026-11-12'])->assertRedirect();
        $this->assertNotNull($bill->dates()->sole()->transaction_id);
    }

    public function test_a_varying_bill_and_a_few_cents_are_no_price_rise(): void
    {
        $this->bill(['name' => 'Water', 'amount_varies' => true, 'amount' => 60]);
        $this->bill(['name' => 'Netflix', 'amount' => 15.99]);
        $this->pay('Water', 80, '2026-11-05');
        $this->pay('NETFLIX.COM', 16.20, '2026-11-05');

        $this->assertNull($this->nudge('bill-price-rose'));
    }

    public function test_one_bill_is_never_in_two_nudges(): void
    {
        $bill = $this->bill(['name' => 'Hosting', 'amount' => 100, 'frequency' => BillFrequency::Quarterly, 'anchor_on' => '2026-08-20', 'remind_days' => 7]);
        $this->pay('Hosting', 110, '2026-08-20');
        $this->assertSame(BillDateStatus::Paid, $bill->dates()->sole()->status);

        $this->assertNotNull($this->nudge('bill-reminder'));
        $this->assertNull($this->nudge('bill-price-rose'));
    }

    public function test_an_account_with_no_bills_hears_nothing(): void
    {
        foreach (['bill-reminder', 'bill-not-seen', 'bill-price-rose'] as $key) {
            $this->assertNull($this->nudge($key));
        }
    }

    public function test_a_goal_takes_its_target_and_date_from_a_bill(): void
    {
        $bill = $this->bill(['name' => 'Car insurance', 'amount' => 1200, 'frequency' => BillFrequency::Annual, 'anchor_on' => '2027-03-15']);
        $this->bill();

        $this->get('/savings-goals')->assertOk()->assertSee('<option value="'.$bill->id.'">Car insurance</option>', false)->assertDontSee('>Netflix</option>', false);
        $this->getJson('/savings-goals/target-estimate?target_source=next_bill&target_params[bill_id]='.$bill->id)
            ->assertOk()->assertJsonPath('amount', 1200)->assertJsonPath('due_on', '2027-03-15');

        $this->post('/savings-goals', ['name' => 'Insurance', 'target_amount' => '1200', 'target_date' => '2027-03-15', 'current_amount' => '100',
            'target_source' => 'next_bill', 'target_params' => ['bill_id' => $bill->id]])->assertRedirect()->assertSessionHasNoErrors();
        $goal = SavingsGoal::sole();
        $this->assertSame(GoalTargetSource::NextBill, $goal->target_source);
        $this->assertNull($this->nudge('goal-target-drifted'));

        // A small rise is under every other recipe's floor. A price is exact.
        $bill->update(['amount' => 1240]);
        $this->assertStringContainsString('aiming lower', $this->nudge('goal-target-drifted')->title);
        $this->put("/savings-goals/{$goal->id}/target")->assertRedirect();
        $this->assertSame(['1240.00', '2027-03-15', '2026-11-16'], [$goal->refresh()->target_amount, $goal->target_date->toDateString(), $goal->started_on->toDateString()]);

        // Paid, so the goal is offered next year's and starts over.
        $this->travelTo('2027-03-15 12:00:00');
        $this->put("/bills/{$bill->id}/dates/2027-03-15", ['status' => 'paid', 'amount' => '1240', 'paid_on' => '2027-03-15'])->assertRedirect();
        $this->assertSame('Your Insurance savings goal has a new due date', $this->nudge('goal-target-drifted')->title);
        $this->get('/savings-goals')->assertSee('Next due Mar 15, 2028');
        $this->put("/savings-goals/{$goal->id}/target")->assertRedirect();
        $this->assertSame(['2028-03-15', '2027-03-15'], [$goal->refresh()->target_date->toDateString(), $goal->started_on->toDateString()]);
        $this->assertNull($this->nudge('goal-target-drifted'));

        // A deleted bill leaves the goal as it is, and says nothing.
        $bill->delete();
        $this->assertNull($this->nudge('goal-target-drifted'));
        $this->get('/savings-goals')->assertOk();
    }

    public function test_a_goal_cannot_save_for_somebody_elses_bill(): void
    {
        $other = Bill::factory()->for(User::factory())->create(['frequency' => BillFrequency::Annual]);

        $this->post('/savings-goals', ['name' => 'Insurance', 'target_amount' => '1200', 'target_date' => '2027-03-15', 'current_amount' => '0',
            'target_source' => 'next_bill', 'target_params' => ['bill_id' => $other->id]])->assertSessionHasErrors('target_params.bill_id');
        $this->getJson('/savings-goals/target-estimate?target_source=next_bill&target_params[bill_id]='.$other->id)->assertJsonPath('available', false);
    }
}
