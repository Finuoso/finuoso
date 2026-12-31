<?php

namespace App\Bills;

use App\Enums\BillDateStatus;
use App\Enums\BillDirection;
use App\Enums\BillFrequency;
use App\Models\Bill;
use App\Models\BillDate;
use App\Models\Transaction;
use App\Support\MerchantNormalizer;
use Illuminate\Support\Carbon;

/**
 * What saving a broken-down deposit does to the reader's paychecks: keeps its
 * lines as one, and marks the payday it answered. Called inside the
 * transaction that saves the deposit, so a refused save writes none of it. The
 * paycheck rule in docs/bills-rules.md.
 */
class PaycheckRecorder
{
    /** Days a deposit may land either side of its payday: a weekend and a holiday. */
    private const SLACK_DAYS = 5;

    /**
     * A new paycheck out of this deposit. The deposit's own day is the first
     * payday, so nothing has to be asked but how often it comes.
     *
     * @param  list<array{category_id: int|null, amount: float}>  $lines
     */
    public function create(Transaction $deposit, array $lines, BillFrequency $frequency, ?int $secondDay): Bill
    {
        $paycheck = new Bill([
            'name' => mb_substr((string) $deposit->payee, 0, 60),
            'amount' => $deposit->amount,
            'frequency' => $frequency,
            'second_day' => $secondDay,
            'account_id' => $deposit->account_id,
        ]);
        $paycheck->forceFill([
            'direction' => BillDirection::In,
            'anchor_on' => $deposit->date,
            'merchant_key' => mb_substr(MerchantNormalizer::key((string) $deposit->payee), 0, 191) ?: null,
        ])->save();

        $this->writeLines($paycheck, $lines);

        return $paycheck;
    }

    /** @param  list<array{category_id: int|null, amount: float}>  $lines */
    public function replace(Bill $paycheck, Transaction $deposit, array $lines): void
    {
        $paycheck->update(['amount' => $deposit->amount]);
        $paycheck->lines()->delete();
        $this->writeLines($paycheck, $lines);
    }

    /**
     * Mark the payday this deposit answered. Nothing is marked for one that
     * lands near none, such as a bonus, or whose payday another deposit already
     * answered.
     */
    public function markReceived(Bill $paycheck, Transaction $deposit): void
    {
        if (BillDate::forUser()->where('transaction_id', $deposit->id)->exists()) {
            return;
        }

        $row = $this->payday($paycheck, $deposit->date);
        if ($row === null) {
            return;
        }

        $row->status = BillDateStatus::Paid;
        $row->amount = $deposit->amount;
        $row->paid_on = $deposit->date;
        $row->transaction_id = $deposit->id;
        $row->save();
    }

    /** The nearest payday no other deposit has answered, as its stored row or a new one. */
    private function payday(Bill $paycheck, Carbon $landed): ?BillDate
    {
        $schedule = $paycheck->schedule();
        // Never as far as halfway to the next payday, or a weekly deposit could
        // be taken for either of two.
        $slack = min(self::SLACK_DAYS, intdiv((int) floor(365 / $paycheck->frequency->perYear()) - 1, 2));
        $paycheck->load('dates');

        $rows = $paycheck->dates->keyBy(fn (BillDate $row) => $row->due_on->toDateString());
        foreach ([$schedule->before($landed), $schedule->onOrAfter($landed)] as $day) {
            if ($day !== null && ! $rows->has($day->toDateString())) {
                $rows->put($day->toDateString(), $paycheck->dates()->make(['due_on' => $day]));
            }
        }

        $away = fn (BillDate $row): int => (int) round(abs(($row->moved_to ?? $row->due_on)->diffInDays($landed)));

        return $rows
            ->filter(fn (BillDate $row) => $row->transaction_id === null && $away($row) <= $slack)
            ->sortBy($away)
            ->first();
    }

    /** @param  list<array{category_id: int|null, amount: float}>  $lines */
    private function writeLines(Bill $paycheck, array $lines): void
    {
        foreach (array_values($lines) as $order => $line) {
            $paycheck->lines()->create([
                'category_id' => $line['category_id'], 'amount' => $line['amount'], 'sort_order' => $order,
            ]);
        }
    }
}
