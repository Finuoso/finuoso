<?php

namespace Tests\Feature;

use App\Bills\BillFinder;
use App\Bills\BillSuggestion;
use App\Enums\AccountType;
use App\Enums\BillDirection;
use App\Enums\BillFrequency;
use App\Models\Account;
use App\Models\Bill;
use App\Models\Category;
use App\Models\RefusedBillSuggestion;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** The bill-suggestion rule in docs/bills-rules.md. */
class BillSuggestionTest extends TestCase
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
        $this->account = Account::factory()->for($this->user)->create(['type' => AccountType::Checking]);
        $this->line = Category::factory()->for($this->user)->create(['name' => 'Subscriptions']);
    }

    /** @param  list<string>  $dates */
    private function ledger(array $dates, float|array $amounts, string $payee, array $extra = []): void
    {
        foreach ($dates as $i => $date) {
            Transaction::factory()->for($this->user)->for($extra['account'] ?? $this->account)->create([
                'date' => $date, 'payee' => $payee, 'amount' => is_array($amounts) ? $amounts[$i] : $amounts,
                'category_id' => array_key_exists('category_id', $extra) ? $extra['category_id'] : $this->line->id,
            ]);
        }
    }

    /** @return list<BillSuggestion> */
    private function found(): array
    {
        return app(BillFinder::class)->suggestions();
    }

    /** @return list<string> $count dates, $days apart, ending on $last */
    private function every(int $days, int $count, string $last = '2026-12-25'): array
    {
        return array_map(fn (int $i) => Carbon::parse($last)->subDays($days * $i)->toDateString(), range($count - 1, 0));
    }

    public function test_a_merchant_is_read_across_every_line_and_none(): void
    {
        $other = Category::factory()->for($this->user)->create();
        $this->ledger(['2026-10-05'], -15.99, 'NETFLIX.COM');
        $this->ledger(['2026-11-05'], -15.99, 'NETFLIX.COM', ['category_id' => $other->id]);
        $this->ledger(['2026-12-05'], -17.99, 'NETFLIX.COM', ['category_id' => null]);

        [$one] = $this->found();
        $this->assertSame('Netflix', $one->charge->name);
        $this->assertSame(BillFrequency::Monthly, $one->frequency());
        $this->assertSame('2027-01-05', $one->nextOn->toDateString());

        $this->get('/bills')->assertOk()->assertSee('Found in your ledger')->assertSee('data-merchant="netflix"', false);
    }

    public function test_a_price_that_rose_once_offers_the_new_one(): void
    {
        $this->ledger(['2026-08-05', '2026-09-05', '2026-10-05', '2026-11-05', '2026-12-05'], [-15.99, -15.99, -17.99, -17.99, -17.99], 'NETFLIX.COM');
        $this->ledger(['2026-10-09', '2026-11-09', '2026-12-09'], [-120, -160, -140], 'CITY POWER');

        $found = collect($this->found())->keyBy('merchantKey');
        $this->assertSame([17.99, false], [$found['netflix']->amount, $found['netflix']->varies]);
        $this->assertSame([140.0, true], [$found['city power']->amount, $found['city power']->varies]);
    }

    /** @return list<array{int, int, float|list<float>, BillFrequency|null}> */
    public static function cadences(): array
    {
        return [
            'a cleaner every two weeks' => [14, 6, -90.0, BillFrequency::Biweekly],
            'a weekly class' => [7, 8, -25.0, BillFrequency::Weekly],
            'a weekly shop' => [7, 8, [-81.2, -64.0, -120.5, -99.0, -71.3, -140.0, -88.8, -52.1], null],
            'car insurance twice a year' => [182, 3, [-610.0, -640.0, -655.0], BillFrequency::Semiannual],
            'two unlike visits half a year apart' => [182, 2, [-20.0, -340.0], null],
        ];
    }

    #[DataProvider('cadences')]
    public function test_short_cadences_and_twice_a_year_need_the_amount_to_hold(int $days, int $count, float|array $amounts, ?BillFrequency $expected): void
    {
        $this->ledger($this->every($days, $count), $amounts, 'SOME MERCHANT');

        $this->assertSame($expected, ($this->found()[0] ?? null)?->frequency());
    }

    public function test_card_payments_transfers_and_stopped_charges_are_not_suggested(): void
    {
        $dates = ['2026-10-05', '2026-11-05', '2026-12-05'];
        $this->ledger($dates, -500, 'CHASE CREDIT CRD AUTOPAY');
        $this->ledger(['2026-06-05', '2026-07-05', '2026-08-05'], -40, 'OLD GYM');
        $this->ledger($dates, 2.10, 'INTEREST PAYMENT');
        $card = Account::factory()->for($this->user)->create(['type' => AccountType::CreditCard]);
        $this->ledger($dates, 500, 'PAYMENT RECEIVED', ['account' => $card]);

        $this->assertSame([], $this->found());
    }

    // Paychecks

    /** @return list<array{list<string>, BillFrequency, string, int|null}> */
    public static function paydays(): array
    {
        return [
            'every other Friday' => [['2026-10-02', '2026-10-16', '2026-10-30', '2026-11-13', '2026-11-27', '2026-12-11', '2026-12-24'], BillFrequency::Biweekly, '2027-01-07', null],
            // The 15th and the last, moved off weekends.
            'the 15th and the last day' => [['2026-09-15', '2026-09-30', '2026-10-15', '2026-10-30', '2026-11-13', '2026-11-30', '2026-12-15'], BillFrequency::Semimonthly, '2026-12-31', 15],
            'the 1st and the 15th' => [['2026-09-01', '2026-09-15', '2026-10-01', '2026-10-15', '2026-10-30', '2026-11-13', '2026-12-01', '2026-12-15'], BillFrequency::Semimonthly, '2027-01-01', 15],
        ];
    }

    /** @param  list<string>  $dates */
    #[DataProvider('paydays')]
    public function test_a_repeating_deposit_is_a_paycheck(array $dates, BillFrequency $frequency, string $next, ?int $secondDay): void
    {
        $this->ledger($dates, 3500, 'ACME PAYROLL', ['category_id' => null]);

        [$one] = $this->found();
        $this->assertTrue($one->isPaycheck());
        $this->assertSame($frequency, $one->frequency());
        $this->assertSame($next, $one->nextOn->toDateString());
        $this->assertSame($secondDay, $one->secondDay());
        $this->assertStringContainsString('last received', $one->charge->sentence(true));
    }

    public function test_adding_a_paycheck_keeps_the_latest_deposit_as_one_line_and_marks_its_payday(): void
    {
        $salary = Category::factory()->income()->for($this->user)->create();
        $this->ledger(['2026-09-15', '2026-09-30', '2026-10-15', '2026-10-30', '2026-11-13', '2026-11-30', '2026-12-15'], 3500, 'ACME PAYROLL', ['category_id' => $salary->id]);

        $this->post('/bills/suggestions/paycheck', ['merchant' => 'acme payroll', 'frequency' => 'semimonthly'])
            ->assertRedirect('/bills')->assertSessionHas('status', 'Paycheck added.');

        $paycheck = Bill::forUser()->incoming()->sole();
        $this->assertSame('Acme Payroll', $paycheck->name);
        $this->assertSame([[$salary->id, '3500.00']], $paycheck->lines->map(fn ($l) => [$l->category_id, $l->amount])->all());
        $this->assertSame('2026-12-15', $paycheck->dates->sole()->due_on->toDateString());
        $this->assertSame('2026-12-31', $paycheck->agenda()->current()->on->toDateString());
        $this->assertSame([], $this->found());
    }

    public function test_a_deposit_filed_as_something_else_is_not_pay(): void
    {
        $this->ledger($this->every(14, 6), 90, 'ROOMMATE', ['category_id' => $this->line->id]);

        $this->assertSame([], $this->found());
    }

    // Answers

    public function test_a_bill_added_from_one_covers_its_merchant_whatever_it_is_called(): void
    {
        $this->ledger(['2026-10-05', '2026-11-05', '2026-12-05'], -120, 'GEICO *AUTO 800-841-3000');
        $key = $this->found()[0]->merchantKey;

        $this->post('/bills', ['name' => 'Car insurance', 'merchant' => $key, 'amount' => '120', 'frequency' => 'monthly', 'next_due_on' => '2027-01-05', 'category_id' => $this->line->id])
            ->assertSessionHasNoErrors();

        $bill = Bill::forUser()->sole();
        $this->assertSame($key, $bill->merchant_key);
        $this->assertSame([], $this->found());

        // Ended is an answer too.
        $bill->end();
        $this->assertSame([], $this->found());
    }

    public function test_a_bill_typed_by_hand_covers_a_merchant_of_its_name(): void
    {
        $this->ledger(['2026-10-05', '2026-11-05', '2026-12-05'], -15.99, 'NETFLIX.COM LOS GATOS');
        Bill::factory()->for($this->user)->create(['name' => 'Netflix']);

        $this->assertSame([], $this->found());
    }

    public function test_never_silences_one_frequency_until_it_is_forgotten(): void
    {
        $this->ledger(['2026-10-05', '2026-11-05', '2026-12-05'], -15.99, 'NETFLIX.COM');
        $refuse = ['merchant' => 'netflix', 'direction' => 'out', 'frequency' => 'monthly'];

        // Not this frequency, so there is nothing to refuse.
        $this->post('/bills/suggestions/refuse', ['frequency' => 'annual', 'answer' => 'never'] + $refuse);
        $this->assertCount(1, $this->found());

        $this->post('/bills/suggestions/refuse', $refuse + ['answer' => 'never'])->assertRedirect('/bills');
        $this->assertSame([], $this->found());
        $this->get('/settings/import-mappings')->assertSee('Bills Not Suggested')->assertSee('For good');

        $this->delete('/refused-bill-suggestions/'.RefusedBillSuggestion::sole()->id)->assertRedirect('/settings/import-mappings');
        $this->assertCount(1, $this->found());
    }

    public function test_not_now_comes_back(): void
    {
        $this->ledger(['2026-02-05', '2026-12-28'], -99, 'YEARLY THING');
        $this->ledger(['2026-10-05', '2026-11-05', '2026-12-05'], -15.99, 'NETFLIX.COM');
        $this->post('/bills/suggestions/refuse', ['merchant' => 'netflix', 'direction' => 'out', 'frequency' => 'monthly', 'answer' => 'later']);
        $this->assertSame([], $this->found());

        $this->travelTo('2027-03-31 12:00:00');
        $this->ledger(['2027-01-05', '2027-02-05', '2027-03-05'], -15.99, 'NETFLIX.COM');
        $this->assertCount(1, $this->found());
    }

    public function test_nothing_is_suggested_from_another_ledger_or_with_accounts_off(): void
    {
        $this->ledger(['2026-10-05', '2026-11-05', '2026-12-05'], -15.99, 'NETFLIX.COM');
        $theirs = RefusedBillSuggestion::query()->forceCreate(['user_id' => User::factory()->create()->id, 'merchant_key' => 'x', 'direction' => BillDirection::Out, 'frequency' => BillFrequency::Monthly, 'name' => 'X']);
        $this->delete("/refused-bill-suggestions/{$theirs->id}")->assertNotFound();

        $this->user->settings()->updateOrCreate([], ['accounts_enabled' => false]);
        $this->user->unsetRelation('settings');
        $this->get('/bills')->assertOk()->assertDontSee('Found in your ledger');
    }
}
