<?php

namespace App\Bills;

use App\Enums\BillDateStatus;
use App\Enums\BillDirection;
use App\Models\Account;
use App\Models\Bill;
use App\Models\BillDate;
use App\Models\Transaction;
use App\Support\MerchantNormalizer;
use App\Support\UserClock;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Which transaction paid which due date (the matching rule in
 * docs/bills-rules.md). Marks a date paid or received and links the two. It
 * never touches the transaction, so a matched payday is not broken down.
 *
 * Asked by Transaction's own saved hook, so a typed row, an import, a sync and
 * the phone all match alike. Bound per request, and remembers each owner's bills
 * for it, or a two-thousand-row import would ask for them two thousand times.
 */
class BillMatcher
{
    /** Days a payment may land either side of its due date: a weekend, a holiday, a slow bank. */
    private const BILL_DAYS = 7;

    private const PAYDAY_DAYS = 5;

    /** How far a steady bill may be from its amount and still be it: a price rise, not another purchase. */
    private const STEADY = 0.25;

    /** The same for a paycheck: hours and overtime. A bonus is past it. */
    private const PAY = 0.5;

    /** How many times over, or under, a bill whose amount varies may come. */
    private const VARYING = 3;

    /** How far back a bill that is new or changed looks for its payments. */
    private const LOOK_BACK_DAYS = 62;

    /** @var array<int, Collection<int, Bill>> owner => their bills that are not paused */
    private array $bills = [];

    public function forget(int $userId): void
    {
        unset($this->bills[$userId]);
    }

    /** A transaction was written, or its date, payee or amount changed. */
    public function transactionSaved(Transaction $transaction): void
    {
        $bills = $this->bills[(int) $transaction->user_id] ??= Bill::query()
            ->where('user_id', $transaction->user_id)->whereNull('paused_at')->get();
        if ($bills->isEmpty()) {
            return;
        }

        // A row just inserted has paid nothing, which spares an import the query.
        $linked = $transaction->wasRecentlyCreated && $transaction->getChanges() === [] ? null
            : BillDate::query()->where('transaction_id', $transaction->id)->first();
        if ($linked !== null) {
            // Still the payment the reader or an earlier match said it was; only
            // what it says has changed.
            $this->record($linked, $transaction);

            return;
        }

        if ($transaction->isTransfer() || $transaction->date->greaterThan(UserClock::today($transaction->user))) {
            return;
        }

        foreach ($bills as $bill) {
            if ($this->isPaymentOf($bill, $transaction) && ($row = $this->nearest($bill, $transaction->date)) !== null) {
                $this->record($row, $transaction);

                return;
            }
        }
    }

    /** A bill was added or its schedule changed: match what is already in the ledger, the closest amount first. */
    public function billSaved(Bill $bill): void
    {
        if ($bill->isPaused()) {
            return;
        }

        $this->unlinked($bill)
            ->where('date', '>=', UserClock::today()->subDays(self::LOOK_BACK_DAYS))
            ->get()
            ->filter(fn (Transaction $row) => $this->isPaymentOf($bill, $row))
            ->sortBy([
                fn (Transaction $a, Transaction $b) => $this->off($bill, $a) <=> $this->off($bill, $b),
                fn (Transaction $a, Transaction $b) => $a->date <=> $b->date,
            ])
            ->each(function (Transaction $row) use ($bill) {
                if (($date = $this->nearest($bill, $row->date)) !== null) {
                    $this->record($date, $row);
                    $bill->unsetRelation('dates');
                }
            });
    }

    /**
     * The reader marked a date paid by hand. Where exactly one transaction is
     * that payment, by its amount and day, link it, and keep its payee on a bill
     * that has none: "Car insurance" is not what the bank prints.
     */
    public function markedByHand(Bill $bill, BillDate $row): ?Transaction
    {
        if ($row->transaction_id !== null || $row->status !== BillDateStatus::Paid) {
            return null;
        }

        $found = $this->unlinked($bill)
            ->whereBetween('date', [$row->paid_on->copy()->subDays(3), $row->paid_on->copy()->addDays(3)])
            ->where('amount', $bill->isPaycheck() ? $row->amount : -(float) $row->amount)
            ->limit(2)->get();
        if ($found->count() !== 1) {
            return null;
        }

        $transaction = $found->sole();
        $row->forceFill(['transaction_id' => $transaction->id])->save();

        $key = $this->keyOf($transaction);
        if ($bill->merchant_key === null && $key !== '' && ! $this->names($bill, $transaction)) {
            $bill->forceFill(['merchant_key' => $key])->save();
        }

        return $transaction;
    }

    /**
     * The reader said this transaction pays this bill, so the date they were
     * shown is answered however far off it is.
     */
    public function pays(Bill $bill, Transaction $transaction): void
    {
        if (BillDate::query()->where('transaction_id', $transaction->id)->exists()) {
            return;
        }

        $due = $bill->unsetRelation('dates')->agenda()->current();
        if ($due !== null) {
            $this->record($this->row($bill, $due->scheduled), $transaction);
        }
    }

    /**
     * The nearest due date nothing has paid yet, as its stored row or a new one,
     * or null when none is near. $said is the reader naming the bill themselves,
     * which a match they undid does not stop.
     */
    public function nearest(Bill $bill, Carbon $landed, bool $said = false): ?BillDate
    {
        $bill->load('dates');
        $schedule = $bill->schedule();
        $slack = self::slackDays($bill);

        $rows = $bill->dates->keyBy(fn (BillDate $row) => $row->due_on->toDateString());
        foreach ([$schedule->before($landed), $schedule->onOrAfter($landed)] as $day) {
            if ($day !== null && ! $rows->has($day->toDateString())) {
                $rows->put($day->toDateString(), $bill->dates()->make(['due_on' => $day]));
            }
        }

        $away = fn (BillDate $row): int => (int) round(abs(($row->moved_to ?? $row->due_on)->diffInDays($landed)));

        return $rows
            ->filter(fn (BillDate $row) => $row->transaction_id === null && $away($row) <= $slack
                && ($said || (! $row->by_hand && $row->status !== BillDateStatus::Skipped
                    && ($bill->active_from === null || $row->due_on->greaterThanOrEqualTo($bill->active_from)))))
            ->sortBy($away)
            ->first();
    }

    /**
     * How many days from its due date a payment may land. Never as far as halfway
     * to the next one, or a weekly payment could be taken for either of two.
     */
    public static function slackDays(Bill $bill): int
    {
        return min($bill->isPaycheck() ? self::PAYDAY_DAYS : self::BILL_DAYS, intdiv((int) floor(365 / $bill->frequency->perYear()) - 1, 2));
    }

    public function record(BillDate $row, Transaction $transaction): void
    {
        $row->forceFill([
            'status' => BillDateStatus::Paid,
            'amount' => abs((float) $transaction->amount),
            'paid_on' => $transaction->date,
            'transaction_id' => $transaction->id,
        ]);
        // A sync has no session to take the owner from.
        $row->user_id ??= $transaction->user_id;
        $row->save();
    }

    private function row(Bill $bill, Carbon $day): BillDate
    {
        return $bill->dates->first(fn (BillDate $row) => $row->due_on->isSameDay($day))
            ?? $bill->dates()->make(['due_on' => $day]);
    }

    private function isPaymentOf(Bill $bill, Transaction $transaction): bool
    {
        if ((float) $transaction->amount === 0.0
            || ($bill->direction === BillDirection::In) !== ((float) $transaction->amount > 0)
            || ! $this->names($bill, $transaction)) {
            return false;
        }

        $amount = abs((float) $transaction->amount);
        if ($bill->amount_varies) {
            return $amount <= self::VARYING * (float) $bill->amount && $amount >= (float) $bill->amount / self::VARYING;
        }

        return $this->off($bill, $transaction) <= ($bill->isPaycheck() ? self::PAY : self::STEADY);
    }

    /** Whether the payee is this bill's, allowing for a town or a store number after it. */
    private function names(Bill $bill, Transaction $transaction): bool
    {
        $merchant = $bill->merchant();

        return $merchant !== '' && in_array($merchant, MerchantNormalizer::candidates($this->keyOf($transaction)), true);
    }

    private function keyOf(Transaction $transaction): string
    {
        return mb_substr(MerchantNormalizer::key((string) $transaction->payee), 0, 191);
    }

    /** How far the amount is from the bill's, as a share of it. */
    private function off(Bill $bill, Transaction $transaction): float
    {
        return (float) $bill->amount > 0.0
            ? round(abs(abs((float) $transaction->amount) - (float) $bill->amount) / (float) $bill->amount, 4)
            : 0.0;
    }

    /** The reader's own rows that pay nothing yet, going the bill's way. Web requests only. */
    private function unlinked(Bill $bill): Builder
    {
        return Transaction::forUser()
            ->whereIn('account_id', Account::visible()->select('id'))
            ->whereNull('transfer_id')
            ->where('amount', $bill->isPaycheck() ? '>' : '<', 0)
            ->where('date', '<=', UserClock::today())
            ->whereNotIn('id', BillDate::forUser()->whereNotNull('transaction_id')->select('transaction_id'));
    }
}
