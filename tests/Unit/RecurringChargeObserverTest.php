<?php

namespace Tests\Unit;

use App\Enums\CashFlow;
use App\Enums\ChargeCadence;
use App\Models\Account;
use App\Models\Category;
use App\Models\Transaction;
use App\Models\TransactionSplit;
use App\Models\User;
use App\Services\RecurringChargeObserver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * The recurring-charge rule's reader: which repeating charges a budget line is
 * made of, and what it refuses to call one.
 */
class RecurringChargeObserverTest extends TestCase
{
    use RefreshDatabase;

    private RecurringChargeObserver $observer;

    private User $user;

    private Account $account;

    private Category $line;

    private Carbon $today;

    protected function setUp(): void
    {
        parent::setUp();
        $this->observer = new RecurringChargeObserver;
        $this->user = $this->signIn();
        $this->account = Account::factory()->for($this->user)->create();
        $this->line = Category::factory()->for($this->user)->create(['cash_flow' => CashFlow::Expense]);
        $this->today = Carbon::create(2026, 11, 16);
    }

    private function charge(string $date, float $amount, string $payee, array $extra = []): Transaction
    {
        // $extra first: array union keeps the left-hand value for a shared key.
        return Transaction::factory()->for($this->user)->for($this->account)->create($extra + [
            'date' => $date, 'amount' => $amount, 'payee' => $payee, 'category_id' => $this->line->id,
        ]);
    }

    /** @param  list<string>  $dates */
    private function series(array $dates, float $amount, string $payee): void
    {
        foreach ($dates as $date) {
            $this->charge($date, $amount, $payee);
        }
    }

    public function test_a_monthly_charge_is_read_with_its_typical_amount_and_last_date(): void
    {
        $this->series(['2026-07-03', '2026-08-03', '2026-09-03', '2026-10-03', '2026-11-03'], -50, 'Planet Fitness');

        $charges = $this->observer->forCategory($this->line, $this->today);

        $this->assertCount(1, $charges);
        $this->assertSame('Planet Fitness', $charges[0]->name);
        $this->assertSame(ChargeCadence::Monthly, $charges[0]->cadence);
        $this->assertSame(50.0, $charges[0]->typical);
        $this->assertSame(600.0, $charges[0]->annual());
        $this->assertSame('2026-11-03', $charges[0]->lastOn->toDateString());
        $this->assertFalse($charges[0]->lapsed);
        $this->assertSame(
            '$50.00 monthly, 5 charges since Jul 2026, last charged Nov 3, 2026',
            $charges[0]->sentence(),
        );
    }

    public function test_a_charge_that_stopped_says_none_since_and_never_cancelled(): void
    {
        $this->series(['2026-04-03', '2026-05-03', '2026-06-03', '2026-07-03', '2026-08-03'], -50, 'Planet Fitness');

        $charge = $this->observer->forCategory($this->line, $this->today)[0];

        $this->assertTrue($charge->lapsed);
        $this->assertStringEndsWith('last charged Aug 3, 2026, none since', $charge->sentence());
        $this->assertStringNotContainsStringIgnoringCase('cancel', $charge->sentence());
    }

    public function test_one_missed_month_is_not_yet_none_since(): void
    {
        // Last charged Oct 1; by Nov 16 a billing date sliding across a month
        // end would look the same, so the reading stays quiet.
        $this->series(['2026-08-01', '2026-09-01', '2026-10-01'], -15, 'Netflix');

        $this->assertFalse($this->observer->forCategory($this->line, $this->today)[0]->lapsed);
    }

    public function test_descriptor_variants_of_one_merchant_are_one_charge(): void
    {
        $this->charge('2026-08-03', -50, 'PLANET FITNESS #1234');
        $this->charge('2026-09-03', -50, 'PLANET FITNESS #0871');
        $this->charge('2026-10-03', -50, 'Planet Fitness');

        $charges = $this->observer->forCategory($this->line, $this->today);

        $this->assertCount(1, $charges);
        $this->assertSame(3, $charges[0]->count);
    }

    public function test_a_moving_amount_is_still_monthly_and_reads_as_about(): void
    {
        $this->charge('2026-08-12', -280, 'City Power & Water');
        $this->charge('2026-09-12', -310, 'City Power & Water');
        $this->charge('2026-10-12', -340, 'City Power & Water');

        $charge = $this->observer->forCategory($this->line, $this->today)[0];

        $this->assertSame(310.0, $charge->typical);
        $this->assertStringStartsWith('about $310.00 monthly', $charge->sentence());
    }

    public function test_quarterly_and_annual_charges_are_read(): void
    {
        $this->series(['2026-02-10', '2026-05-10', '2026-08-10', '2026-11-10'], -90, 'Water District');
        $this->series(['2025-09-20', '2026-09-20'], -120, 'Costco Membership');

        $byName = collect($this->observer->forCategory($this->line, $this->today))->keyBy('name');

        $this->assertSame(ChargeCadence::Quarterly, $byName['Water District']->cadence);
        $this->assertSame(360.0, $byName['Water District']->annual());
        $this->assertSame(ChargeCadence::Annual, $byName['Costco Membership']->cadence);
        $this->assertSame(120.0, $byName['Costco Membership']->annual());
    }

    public function test_what_does_not_repeat_on_a_cadence_is_not_reported(): void
    {
        // Two charges a month apart are a coincidence.
        $this->series(['2026-09-03', '2026-10-03'], -50, 'Yoga Studio');
        // A habit, not a commitment: the gaps are days, not months.
        $this->series(['2026-10-01', '2026-10-05', '2026-10-09', '2026-10-14', '2026-10-20'], -60, 'Grocery Mart');
        // Once.
        $this->charge('2026-06-01', -900, 'Appliance Depot');

        $this->assertSame([], $this->observer->forCategory($this->line, $this->today));
    }

    public function test_two_charges_on_one_day_are_one_occurrence(): void
    {
        $this->series(['2026-08-03', '2026-09-03', '2026-10-03'], -10, 'Cloud Storage');
        $this->charge('2026-10-03', -10, 'Cloud Storage');

        $charge = $this->observer->forCategory($this->line, $this->today)[0];

        $this->assertSame(3, $charge->count);
        $this->assertSame(10.0, $charge->typical);
    }

    public function test_a_split_counts_at_the_splits_own_amount(): void
    {
        $other = Category::factory()->for($this->user)->create(['cash_flow' => CashFlow::Expense]);

        foreach (['2026-08-05', '2026-09-05', '2026-10-05'] as $date) {
            // The parent's own category_id is dormant while split rows exist.
            $parent = $this->charge($date, -100, 'Telecom Bundle', ['category_id' => $other->id]);
            TransactionSplit::factory()->for($parent)->create(['category_id' => $this->line->id, 'amount' => 40]);
            TransactionSplit::factory()->for($parent)->create(['category_id' => $other->id, 'amount' => 60]);
        }

        $found = $this->observer->forCategories([$this->line->id, $other->id], $this->today);

        $this->assertSame(40.0, $found[$this->line->id][0]->typical);
        $this->assertSame(60.0, $found[$other->id][0]->typical);
    }

    public function test_transfers_inflows_and_income_lines_are_ignored(): void
    {
        $income = Category::factory()->for($this->user)->create(['cash_flow' => CashFlow::Income]);
        $savings = Account::factory()->for($this->user)->create();

        foreach (['2026-08-01', '2026-09-01', '2026-10-01'] as $date) {
            // A refund is not a charge.
            $this->charge($date, 25, 'Store Credit');
            // Income repeats, and is not what an item is for.
            $this->charge($date, -5, 'Payroll Fee', ['category_id' => $income->id]);
            // A categorized transfer leg.
            $out = $this->charge($date, -800, 'Transfer to Savings');
            $in = Transaction::factory()->for($this->user)->for($savings)->create([
                'date' => $date, 'amount' => 800, 'payee' => 'Transfer from Checking', 'transfer_id' => $out->id,
            ]);
            $out->update(['transfer_id' => $in->id]);
        }

        $this->assertSame([], $this->observer->forCategories([$this->line->id, $income->id], $this->today));
    }

    public function test_charges_older_than_the_window_are_not_read(): void
    {
        $this->series(['2025-03-03', '2025-04-03', '2025-05-03'], -50, 'Old Gym');

        $this->assertSame([], $this->observer->forCategory($this->line, $this->today));
    }

    public function test_a_finished_year_is_read_as_of_its_own_last_day(): void
    {
        $this->assertSame('2025-12-31', RecurringChargeObserver::asOfFor(2025, $this->today)->toDateString());
        $this->assertSame('2026-11-16', RecurringChargeObserver::asOfFor(2026, $this->today)->toDateString());
        $this->assertSame('2026-11-16', RecurringChargeObserver::asOfFor(2027, $this->today)->toDateString());

        // Read from 2025, a charge still running that December had not lapsed,
        // whatever happened afterwards.
        $this->series(['2025-10-03', '2025-11-03', '2025-12-03'], -50, 'Planet Fitness');
        $asOf = RecurringChargeObserver::asOfFor(2025, $this->today);

        $this->assertFalse($this->observer->forCategory($this->line, $asOf)[0]->lapsed);
        $this->assertTrue($this->observer->forCategory($this->line, $this->today)[0]->lapsed);
    }

    public function test_with_accounts_off_it_reads_nothing(): void
    {
        $this->series(['2026-08-03', '2026-09-03', '2026-10-03'], -50, 'Planet Fitness');
        $this->user->settings->fill(['accounts_enabled' => false])->save();
        $this->user->setRelation('settings', $this->user->settings()->first());

        $this->assertSame([], $this->observer->forCategory($this->line, $this->today));
    }

    public function test_another_users_line_reads_nothing(): void
    {
        $stranger = User::factory()->create();
        $theirs = Category::factory()->for($stranger)->create(['cash_flow' => CashFlow::Expense]);

        $this->assertSame([], $this->observer->forCategories([$theirs->id], $this->today));
    }

    public function test_charges_are_listed_largest_yearly_cost_first(): void
    {
        $this->series(['2026-08-03', '2026-09-03', '2026-10-03'], -15, 'Netflix');
        $this->series(['2026-08-04', '2026-09-04', '2026-10-04'], -50, 'Planet Fitness');

        $names = array_map(fn ($charge) => $charge->name, $this->observer->forCategory($this->line, $this->today));

        $this->assertSame(['Planet Fitness', 'Netflix'], $names);
    }
}
