<?php

namespace App\Bills;

use App\Enums\BillDateStatus;
use App\Models\Account;
use App\Models\Bill;
use App\Models\BillDate;
use App\Models\Transaction;
use App\Support\CurrentUser;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * What there is to say about the reader's bills: one to be reminded of, one
 * whose payment has not turned up, and one that costs more than it did. Read by
 * the three bill guidance rules and by the bills page.
 *
 * **A bill is in one list at most**, in that order, which is what keeps the
 * rules from ever saying two things about one bill (the volume rule in
 * docs/guidance-framework.md).
 */
class BillWatch
{
    /**
     * @return array{
     *     due: Collection<int, array{bill: Bill, on: DueDate, trial: bool}>,
     *     unseen: Collection<int, array{bill: Bill, on: DueDate, last: BillDate}>,
     *     risen: Collection<int, array{bill: Bill, price: float, paid: BillDate}>
     * }
     */
    public function read(Carbon $today): array
    {
        $found = ['due' => collect(), 'unseen' => collect(), 'risen' => collect()];

        $bills = Bill::forUser()->outgoing()->whereNull('paused_at')->with('dates.transaction')->orderBy('name')->get();
        foreach ($bills as $bill) {
            $agenda = $bill->agenda($today);

            // Nothing left to come, so nothing to do about it.
            if ($agenda->next === null) {
                continue;
            }

            if (self::isReminderDue($bill, $agenda, $today)) {
                $found['due']->push(['bill' => $bill, 'on' => $agenda->next, 'trial' => $bill->onTrial($agenda)]);
            } elseif (($last = $this->lastSeen($bill, $agenda, $today)) !== null) {
                $found['unseen']->push(['bill' => $bill, 'on' => $agenda->unanswered, 'last' => $last]);
            } elseif (($price = self::newPrice($bill, $agenda)) !== null) {
                $found['risen']->push(['bill' => $bill, 'price' => $price, 'paid' => $agenda->answered]);
            }
        }

        $found['due'] = $found['due']->sortBy(fn (array $row) => $row['on']->on->toDateString())->values();

        return $found;
    }

    /**
     * Whether the reader asked to hear about this date by now. A bill that comes
     * monthly or oftener speaks for its trial and never again, or it would be a
     * card on the dashboard for part of every month.
     */
    private static function isReminderDue(Bill $bill, BillAgenda $agenda, Carbon $today): bool
    {
        return $bill->remind_days !== null
            && ($bill->onTrial($agenda) || $bill->frequency->isSeldom())
            && $today->diffInDays($agenda->next->on) <= $bill->remind_days;
    }

    /**
     * The last payment the ledger holds for a bill whose latest one it does not,
     * or null when there is nothing to say.
     *
     * Three things must hold, or it would speak whenever a sync stopped: the
     * ledger has paid this bill before, the date is further gone than a payment
     * may land, and the account it is paid from has newer transactions than that.
     */
    public function lastSeen(Bill $bill, BillAgenda $agenda, Carbon $today): ?BillDate
    {
        $missing = $agenda->unanswered;
        $last = $bill->dates->filter(fn (BillDate $row) => $row->transaction !== null)->sortBy('due_on')->last();
        if ($missing === null || $last === null || ! CurrentUser::accountsEnabled()
            // The reader undid a match for this date, so they have seen it.
            || $bill->dates->contains(fn (BillDate $row) => $row->by_hand && $row->due_on->isSameDay($missing->scheduled))) {
            return null;
        }

        $newer = Transaction::forUser()
            ->whereIn('account_id', Account::visible()->select('id'))
            ->where('account_id', $bill->account_id ?? $last->transaction->account_id)
            ->where('date', '>', $missing->on->copy()->addDays(BillMatcher::slackDays($bill)))
            ->where('date', '<=', $today)
            ->exists();

        return $newer ? $last : null;
    }

    /**
     * What the bill was last paid at, when that is a price rise. One whose amount
     * varies has no price, and a cent of rounding is not one.
     */
    public static function newPrice(Bill $bill, BillAgenda $agenda): ?float
    {
        $paid = $agenda->answered;
        if ($bill->isPaycheck() || $bill->amount_varies || $paid?->status !== BillDateStatus::Paid) {
            return null;
        }

        $price = round((float) $paid->amount, 2);
        $rise = round($price - (float) $bill->amount, 2);

        return $rise >= config('finuoso.guidance.bills.rise_floor')
            && $rise >= (float) $bill->amount * config('finuoso.guidance.bills.rise_pct') / 100
                ? $price : null;
    }
}
