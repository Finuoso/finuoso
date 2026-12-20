<?php

namespace Tests\Unit;

use App\Enums\AccountType;
use App\Models\Account;
use App\Models\Category;
use App\Models\Transaction;
use App\Models\TransactionSplit;
use App\Models\User;
use App\Services\CardChargeObserver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class CardChargeObserverTest extends TestCase
{
    use RefreshDatabase;

    private CardChargeObserver $observer;

    private User $user;

    private Carbon $today;

    protected function setUp(): void
    {
        parent::setUp();
        $this->observer = new CardChargeObserver;
        $this->user = $this->signIn();
        // Mid-month on purpose: the window must end at the last day of June and
        // never take a partial July, which is the trap this whole reading is
        // shaped around.
        $this->today = Carbon::create(2026, 7, 15);
    }

    private function card(float $startingBalance = 0): Account
    {
        return Account::factory()->for($this->user)->create([
            'type' => AccountType::CreditCard,
            'starting_balance' => $startingBalance,
        ]);
    }

    private function charge(Account $account, string $date, float $amount, array $extra = []): Transaction
    {
        return Transaction::factory()->for($this->user)->for($account)->create(
            ['date' => $date, 'amount' => $amount] + $extra,
        );
    }

    public function test_an_account_with_no_transactions_reads_as_no_observation(): void
    {
        // Not a forecast of zero: "we have not seen this card used" and "this
        // card costs nothing a month" are different claims, and only the second
        // is something to plan on.
        $this->assertNull($this->observer->observe($this->card(), $this->today));
    }

    public function test_it_averages_complete_months_only(): void
    {
        $card = $this->card();

        // Six complete months, $100 each. Feb–Jun plus January.
        foreach (['2026-01-10', '2026-02-10', '2026-03-10', '2026-04-10', '2026-05-10', '2026-06-10'] as $date) {
            $this->charge($card, $date, -100);
        }
        // July is in progress and must not count — read as a month it would
        // drag the average down by a sixth.
        $this->charge($card, '2026-07-02', -12);

        $observation = $this->observer->observe($card, $this->today);

        $this->assertCount(6, $observation->months);
        $this->assertSame('2026-01', $observation->months[0]['month']);
        $this->assertSame('2026-06', $observation->months[5]['month']);
        $this->assertSame(100.0, $observation->mean());
        $this->assertSame(100.0, $observation->median());
        $this->assertSame('2026-06-30', $observation->windowEnd);
    }

    public function test_a_quiet_month_counts_as_zero(): void
    {
        $card = $this->card();
        $this->charge($card, '2026-06-10', -600);

        $observation = $this->observer->observe($card, $this->today);

        // Dropping the five empty months would report $600/mo rather than
        // $100 — the denominator has to be the window, not the rows.
        $this->assertCount(6, $observation->months);
        $this->assertSame(100.0, $observation->mean());
        $this->assertSame(0.0, $observation->median());
    }

    public function test_transfers_are_excluded_and_refunds_net(): void
    {
        $card = $this->card();
        $this->charge($card, '2026-06-05', -300);
        // A refund reduces what the card took on that month.
        $this->charge($card, '2026-06-06', 50);
        // A payment arrives as a transfer leg and is not a refund.
        $this->charge($card, '2026-06-07', 400, ['transfer_id' => null]);

        $payment = $this->charge($card, '2026-06-08', 500);
        $payment->update(['transfer_id' => $payment->id]);

        $observation = $this->observer->observe($card, $this->today);
        $june = collect($observation->months)->firstWhere('month', '2026-06');

        // -300 + 50 + 400 = +150 net inflow, floored at zero. The $500 transfer
        // leg never entered the sum at all.
        $this->assertSame(0.0, $june['charged']);
    }

    public function test_a_month_of_net_refunds_floors_at_zero(): void
    {
        $card = $this->card();
        $this->charge($card, '2026-05-05', -100);
        $this->charge($card, '2026-05-06', 400);

        $observation = $this->observer->observe($card, $this->today);
        $may = collect($observation->months)->firstWhere('month', '2026-05');

        // A negative "charge" would read to the engine as an extra payment the
        // user did not make.
        $this->assertSame(0.0, $may['charged']);
    }

    public function test_the_median_ignores_one_big_month_and_the_mean_does_not(): void
    {
        $card = $this->card();
        foreach (['2026-01-10', '2026-02-10', '2026-04-10', '2026-05-10', '2026-06-10'] as $date) {
            $this->charge($card, $date, -100);
        }
        $this->charge($card, '2026-03-10', -3000);

        $observation = $this->observer->observe($card, $this->today);

        $this->assertSame(100.0, $observation->median());
        $this->assertSame(583.33, $observation->mean());
    }

    public function test_a_card_being_paid_down_is_not_a_transactor(): void
    {
        // Opens owing $3,000, charges $600 over the window, pays it down to
        // $1,000 — still carrying ten months of its own spending, so nothing
        // like a card cleared each cycle.
        $card = $this->card(-3000);
        foreach (['2026-02-10', '2026-04-10', '2026-06-10'] as $date) {
            $this->charge($card, $date, -200);
        }
        $this->charge($card, '2026-06-20', 2600);

        $observation = $this->observer->observe($card, $this->today);

        $this->assertFalse($observation->isTransactor());
        $this->assertSame(2000.0, $observation->reduction());
    }

    public function test_a_card_cleared_every_month_reads_as_a_transactor(): void
    {
        // Charges and payments match; the balance goes nowhere. Modeling
        // charges here could only ever report "never pays off".
        $card = $this->card(-500);
        foreach (['2026-01', '2026-02', '2026-03', '2026-04', '2026-05', '2026-06'] as $month) {
            $this->charge($card, $month.'-10', -400);
            $this->charge($card, $month.'-25', 400);
        }

        $observation = $this->observer->observe($card, $this->today);

        $this->assertTrue($observation->isTransactor());
        $this->assertSame(0.0, $observation->reduction());
        // These payments are plain inflows rather than transfer legs, so they
        // net their own months to zero and the net median is $0. That is
        // exactly why the transactor test reads gross: on the net figure this
        // card would look unused, and the app would say so to the one user it
        // most needs to recognize.
        $this->assertSame(0.0, $observation->median());
        $this->assertSame(2400.0, $observation->grossCharges);
        $this->assertTrue($observation->isMeaningful());
    }

    /**
     * The other side of the transactor test, and the reason it is not a test
     * on the balance being flat: a balance parked at $3,000 that never moves
     * belongs to somebody revolving a real debt, and "these payments never
     * clear this card" is the plain truth about it.
     */
    public function test_a_static_revolving_balance_is_not_a_transactor(): void
    {
        $card = $this->card(-3000);
        foreach (['2026-01', '2026-02', '2026-03', '2026-04', '2026-05', '2026-06'] as $month) {
            $this->charge($card, $month.'-10', -400);
            $this->charge($card, $month.'-25', 400);
        }

        $observation = $this->observer->observe($card, $this->today);

        $this->assertSame(0.0, $observation->reduction());
        $this->assertFalse($observation->isTransactor());
    }

    /**
     * A card being charged and not paid is the user this feature most needs to
     * model — the first version of the transactor test called them one and
     * declined to forecast, which was exactly backwards.
     */
    public function test_a_growing_balance_is_not_a_transactor(): void
    {
        $card = $this->card();
        foreach (['2026-01', '2026-02', '2026-03', '2026-04', '2026-05', '2026-06'] as $month) {
            $this->charge($card, $month.'-10', -400);
        }

        $observation = $this->observer->observe($card, $this->today);

        $this->assertSame(-2400.0, $observation->reduction());
        $this->assertFalse($observation->isTransactor());
        $this->assertSame(400.0, $observation->median());
    }

    public function test_trivial_charging_is_not_meaningful(): void
    {
        $card = $this->card();
        foreach (['2026-01', '2026-02', '2026-03', '2026-04', '2026-05', '2026-06'] as $month) {
            $this->charge($card, $month.'-10', -8);
        }

        $observation = $this->observer->observe($card, $this->today);

        $this->assertFalse($observation->isMeaningful());
    }

    public function test_top_categories_name_what_is_in_the_figure(): void
    {
        $card = $this->card();
        $groceries = Category::factory()->for($this->user)->create(['name' => 'Groceries']);
        // A fee, not interest: recognized interest is out of the figure, so
        // a fee is what this list is there to make findable.
        $fee = Category::factory()->for($this->user)->create(['name' => 'Annual Fee']);

        $this->charge($card, '2026-06-01', -300, ['category_id' => $groceries->id]);
        $this->charge($card, '2026-06-02', -40, ['category_id' => $fee->id]);
        $this->charge($card, '2026-06-03', -10);

        $observation = $this->observer->observe($card, $this->today);

        $this->assertSame('Groceries', $observation->topCategories[0]['name']);
        $this->assertSame(300.0, $observation->topCategories[0]['total']);
        $this->assertSame('Annual Fee', $observation->topCategories[1]['name']);
        $this->assertSame('Uncategorized', $observation->topCategories[2]['name']);
    }

    /**
     * A split charge contributes each split row's own category, not the
     * transaction's own (stale, no-longer-operative) category_id — same
     * reasoning as TransactionSummaryService.
     */
    public function test_top_categories_reads_split_rows_instead_of_a_split_transactions_own_category(): void
    {
        $card = $this->card();
        $groceries = Category::factory()->for($this->user)->create(['name' => 'Groceries']);
        $household = Category::factory()->for($this->user)->create(['name' => 'Household']);

        $costco = $this->charge($card, '2026-06-01', -100, ['category_id' => $groceries->id]);
        TransactionSplit::factory()->create([
            'transaction_id' => $costco->id, 'category_id' => $groceries->id, 'amount' => 60,
        ]);
        TransactionSplit::factory()->create([
            'transaction_id' => $costco->id, 'category_id' => $household->id, 'amount' => 40,
        ]);

        $observation = $this->observer->observe($card, $this->today);
        $totals = collect($observation->topCategories)->pluck('total', 'name');

        $this->assertSame(60.0, $totals['Groceries']);
        $this->assertSame(40.0, $totals['Household']);
    }

    public function test_drift_is_measured_in_both_directions(): void
    {
        $card = $this->card();
        foreach (['2026-01', '2026-02', '2026-03', '2026-04', '2026-05', '2026-06'] as $month) {
            $this->charge($card, $month.'-10', -400);
        }

        $observation = $this->observer->observe($card, $this->today);

        $this->assertFalse($observation->hasDriftedFrom(400));
        $this->assertFalse($observation->hasDriftedFrom(340));
        $this->assertTrue($observation->hasDriftedFrom(100));
        $this->assertTrue($observation->hasDriftedFrom(900));
    }

    public function test_another_users_transactions_never_enter_the_reading(): void
    {
        $card = $this->card();
        $intruder = User::factory()->create();
        Transaction::factory()->for($intruder)->for($card)->create([
            'date' => '2026-06-10', 'amount' => -5000,
        ]);
        $this->charge($card, '2026-06-10', -100);

        $observation = $this->observer->observe($card, $this->today);

        $this->assertSame(100.0, collect($observation->months)->firstWhere('month', '2026-06')['charged']);
    }

    // ---- Payments between two readings -------------------------------------

    public function test_payments_between_counts_transfer_legs_inside_the_window(): void
    {
        $card = $this->card();
        $in = $this->charge($card, '2026-05-01', 300);
        $in->update(['transfer_id' => $in->id]);
        $late = $this->charge($card, '2026-06-30', 200);
        $late->update(['transfer_id' => $late->id]);
        // On the earlier reading's own day: already counted in that balance.
        $edge = $this->charge($card, '2026-04-10', 999);
        $edge->update(['transfer_id' => $edge->id]);
        // A refund is a plain inflow, never a payment.
        $this->charge($card, '2026-05-20', 50);

        $this->assertSame(500.0, $this->observer->paymentsBetween(
            $card, Carbon::parse('2026-04-10'), Carbon::parse('2026-06-30'),
        ));
    }

    public function test_no_payment_transfers_reads_as_unknown_not_zero(): void
    {
        $card = $this->card();
        $this->charge($card, '2026-05-20', 400);

        $this->assertNull($this->observer->paymentsBetween(
            $card, Carbon::parse('2026-04-10'), Carbon::parse('2026-06-30'),
        ));
    }

    public function test_recognized_interest_is_left_out_and_reported(): void
    {
        // The engine charges interest from the APR, so a posted interest line
        // counted as a charge would be counted twice.
        $card = $this->card(-3000);
        $interest = Category::factory()->for($this->user)->create(['name' => 'Credit Card Interest']);

        foreach (['2026-04', '2026-05', '2026-06'] as $month) {
            $this->charge($card, $month.'-05', -300, ['payee' => 'Grocery Outlet']);
            $this->charge($card, $month.'-20', -45, ['payee' => 'INTEREST CHARGE ON PURCHASES']);
        }
        // By category, under a payee the lexicon does not know.
        $this->charge($card, '2026-06-25', -5, ['payee' => 'MONTHLY ADJ', 'category_id' => $interest->id]);

        $observation = $this->observer->observe($card, $this->today);

        $this->assertSame([300.0, 300.0, 300.0], array_slice($observation->values(), -3));
        $this->assertSame(900.0, $observation->grossCharges);
        $this->assertSame(140.0, $observation->interestLeftOut);
        $this->assertNotContains('Credit Card Interest', array_column($observation->topCategories, 'name'));
        $this->assertSame(140.0, $observation->toArray()['interest_left_out']);
    }

    public function test_the_balance_readings_still_count_interest(): void
    {
        // It really is on the balance.
        $card = $this->card(-1000);
        $this->charge($card, '2026-06-20', -50, ['payee' => 'PURCHASE INTEREST CHARGE']);

        $observation = $this->observer->observe($card, $this->today);

        $this->assertSame(1050.0, $observation->closingOwed);
        $this->assertSame(0.0, $observation->total());
    }

    public function test_an_interest_credit_is_not_interest_charged(): void
    {
        // A reversal is money back, netted against the month like any refund.
        $card = $this->card(-1000);
        $this->charge($card, '2026-06-05', -200, ['payee' => 'Hardware Store']);
        $this->charge($card, '2026-06-21', 30, ['payee' => 'INTEREST CHARGE REVERSAL']);

        $observation = $this->observer->observe($card, $this->today);

        $this->assertSame(0.0, $observation->interestLeftOut);
        $this->assertSame(170.0, $observation->months[array_key_last($observation->months)]['charged']);
    }
}
