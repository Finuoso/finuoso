<?php

namespace App\Bills;

use App\Enums\BillDirection;
use App\Enums\BillFrequency;
use App\Enums\CashFlow;
use App\Enums\ChargeCadence;
use App\Models\Account;
use App\Models\Bill;
use App\Models\Category;
use App\Models\RefusedBillSuggestion;
use App\Models\Transaction;
use App\Services\RecurringChargeObserver;
use App\Support\MerchantNormalizer;
use App\Support\TwiceAMonth;
use App\Support\UserClock;
use Illuminate\Support\Carbon;

/**
 * What repeats in the ledger and is not a bill or a paycheck yet. Offered and
 * never added by itself (the bill-suggestion rule in docs/bills-rules.md).
 *
 * A merchant is read across the whole ledger, whatever it was filed under, and
 * at what the bank took, so a split counts once and whole. Whether it repeats is
 * RecurringChargeObserver's to say, as it is for a budget line. Grouped in PHP
 * for that class's reason.
 */
class BillFinder
{
    /** Money that comes in on a cadence and is nobody's pay. */
    private const NOT_PAY = '/\b(?:interest|dividends?|refund|cash ?back|rewards?)\b/u';

    public function __construct(private readonly RecurringChargeObserver $observer) {}

    /**
     * Largest a year first. Empty with Accounts off, since Account::visible()
     * then matches nothing.
     *
     * @return list<BillSuggestion>
     */
    public function suggestions(?Carbon $today = null): array
    {
        $today ??= UserClock::today();
        $flows = Category::forUser()->toBase()->pluck('cash_flow', 'id');
        $covered = $this->covered();
        $refused = RefusedBillSuggestion::forUser()
            ->where(fn ($either) => $either->whereNull('until')->orWhere('until', '>', $today->toDateString()))->get()
            ->mapWithKeys(fn (RefusedBillSuggestion $row) => [
                BillSuggestion::identityOf($row->merchant_key, $row->direction, $row->frequency) => true,
            ]);

        $found = [];
        foreach ($this->merchants($today, $flows->all()) as $direction => $merchants) {
            $direction = BillDirection::from($direction);

            foreach ($merchants as $key => $rows) {
                $key = (string) $key;
                if ($this->isCovered($key, $covered[$direction->value])) {
                    continue;
                }

                $suggestion = $this->read($key, $direction, $rows, $today);
                if ($suggestion !== null && ! $refused->has($suggestion->identity())) {
                    $found[] = $suggestion;
                }
            }
        }

        usort($found, fn (BillSuggestion $a, BillSuggestion $b) => $b->charge->annual() <=> $a->charge->annual());

        return $found;
    }

    /** One suggestion as it stands now, or null once it is answered or no longer repeats. */
    public function find(string $merchantKey, BillDirection $direction, BillFrequency $frequency): ?BillSuggestion
    {
        $identity = BillSuggestion::identityOf($merchantKey, $direction, $frequency);

        return collect($this->suggestions())->first(fn (BillSuggestion $each) => $each->identity() === $identity);
    }

    /**
     * Rows by direction and merchant, oldest first.
     *
     * @param  array<int, int>  $flows  category id => cash flow
     * @return array<string, array<string, list<object>>>
     */
    private function merchants(Carbon $today, array $flows): array
    {
        $accounts = Account::visible()->get()->keyBy('id');
        $rows = Transaction::forUser()
            ->whereIn('account_id', $accounts->keys())
            ->whereNull('transfer_id')
            ->where('amount', '!=', 0)
            ->whereBetween('date', [
                $today->copy()->subMonthsNoOverflow((int) config('finuoso.recurring_charges.window_months'))->toDateString(),
                $today->toDateString(),
            ])
            ->orderBy('date')->orderBy('id')
            ->toBase()->get(['id', 'account_id', 'category_id', 'date', 'payee', 'amount']);

        $keys = [];
        $merchants = [BillDirection::Out->value => [], BillDirection::In->value => []];
        foreach ($rows as $row) {
            $payee = (string) $row->payee;
            $key = $keys[$payee] ??= mb_substr(MerchantNormalizer::key($payee), 0, 191);
            $in = (float) $row->amount > 0;
            $filed = $row->category_id === null ? null : ($flows[$row->category_id] ?? null);

            // Money onto a card or loan is a payment or a refund, and money in
            // that was filed as anything but income is not pay.
            if ($key === '' || ($in
                ? $accounts[$row->account_id]->type->isLiability() || preg_match(self::NOT_PAY, $key) === 1
                    || ($filed !== null && (int) $filed !== CashFlow::Income->value)
                : MerchantNormalizer::isCardPayment($payee))) {
                continue;
            }

            $row->date = substr((string) $row->date, 0, 10);
            $merchants[$in ? BillDirection::In->value : BillDirection::Out->value][$key][] = $row;
        }

        return $merchants;
    }

    /** @param  list<object>  $rows */
    private function read(string $key, BillDirection $direction, array $rows, Carbon $today): ?BillSuggestion
    {
        $byDate = [];
        foreach ($rows as $row) {
            $byDate[$row->date] = round(($byDate[$row->date] ?? 0.0) + abs((float) $row->amount), 2);
        }

        $paycheck = $direction === BillDirection::In;
        $charge = $this->observer->read($key, $byDate, $today, $paycheck);
        if ($charge === null || $charge->lapsed || ($paycheck && ! $charge->cadence->isPayday())) {
            return null;
        }

        $days = $charge->cadence === ChargeCadence::Semimonthly
            ? TwiceAMonth::days(array_map(fn (string $date) => Carbon::parse($date), array_keys($byDate)))
            : null;

        // One rise in price is not an amount that moves: the last three decide.
        $recent = array_slice(array_values($byDate), -3);
        $latest = end($recent);
        $varies = max($recent) - min($recent) > 0.02 * $latest;
        $last = $rows[array_key_last($rows)];

        return new BillSuggestion(
            merchantKey: $key,
            direction: $direction,
            charge: $charge,
            amount: $varies ? $charge->typical : $latest,
            varies: $varies,
            days: $days,
            after: $charge->lastOn->isSameDay($today) ? $today->copy()->addDay() : $today,
            categoryId: $this->usualCategory($rows),
            accountId: (int) $last->account_id,
            lastTransactionId: (int) $last->id,
        );
    }

    /** @param  list<object>  $rows */
    private function usualCategory(array $rows): ?int
    {
        $counts = array_count_values(array_filter(array_map(fn (object $row) => $row->category_id, $rows)));
        arsort($counts);

        return array_key_first($counts);
    }

    /**
     * The merchants the reader's bills and paychecks already stand for, stopped
     * ones included: one they ended is not offered back.
     *
     * @return array<string, list<string>>
     */
    private function covered(): array
    {
        $covered = [BillDirection::Out->value => [], BillDirection::In->value => []];
        foreach (Bill::forUser()->get() as $bill) {
            $covered[$bill->direction->value][] = $bill->merchant();
        }

        return $covered;
    }

    /** @param  list<string>  $covered */
    private function isCovered(string $key, array $covered): bool
    {
        return array_intersect(MerchantNormalizer::candidates($key), $covered) !== [];
    }
}
