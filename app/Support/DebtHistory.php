<?php

namespace App\Support;

use App\Enums\BalanceReadingKind;
use App\Models\Account;
use App\Models\DebtAccount;
use App\Models\DebtBalanceReading;
use App\Services\CardChargeObserver;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Number;

/**
 * How the debts have gone since the app first saw them — the debt Overview's
 * "How you've been doing" card, read from DebtBalanceReading.
 *
 * DebtProgress answers this for one debt between its last two readings; this
 * is the whole portfolio over its whole history, and keeps DebtProgress's
 * rules rather than inventing a second set:
 *
 * - **The series** is, for each month, every debt's latest reading on or
 *   before that month's end, summed — a debt carries its figure forward until
 *   the next one, and joins the line at its first reading. A close-out writes a
 *   Baseline reading of 0, so a finished debt leaves the line without this
 *   class having to know about closed_at.
 * - **Only reported movement is credited.** Between two consecutive readings
 *   of one debt, the change counts toward "your balances came down" only when
 *   the later one is Reported; a Baseline is the app moving the balance (a plan
 *   applied, a transfer, a close-out), which is not money paid. That movement
 *   is stated apart, never folded in. A debt's first reading is where it
 *   joined, not a payment either.
 * - **Linked cards** add what the ledger saw over the same window:
 *   CardChargeObserver::paymentsBetween() and chargesBetween(), both null
 *   rather than zero when the ledger shows nothing, and the clause is dropped
 *   then rather than printing a confident $0.
 *
 * Stated, never graded: it names the two things that move the line (what goes
 * in each month, what goes on the cards) and leaves the verdict to the reader.
 * Null with fewer than two reading days or under a month between the first and
 * the last — a line needs two points, and a fortnight is not a history.
 */
final readonly class DebtHistory
{
    /**
     * @param  list<array{month: string, label: string, total: float}>  $points
     * @param  list<string>  $paidOff
     */
    private function __construct(
        public Carbon $since,
        public array $points,
        public float $reportedChange,
        public float $appMoved,
        public array $paidOff,
        public ?float $paid,
        public ?float $charged,
    ) {}

    /**
     * @param  Collection<int, DebtBalanceReading>  $readings  every reading the user has, any order
     * @param  Collection<int, DebtAccount>  $closed  the user's closed debts
     * @param  Collection<int, Account>  $linkedAccounts  accounts open debts are linked to; empty with accounts off
     */
    public static function of(
        Collection $readings,
        Collection $closed,
        Collection $linkedAccounts,
        ?CardChargeObserver $observer = null,
        ?Carbon $today = null,
    ): ?self {
        $today ??= UserClock::today();

        $readings = $readings
            ->sortBy([
                fn ($a, $b) => $a->read_on <=> $b->read_on,
                fn ($a, $b) => $a->id <=> $b->id,
            ])
            ->values();

        $days = $readings->map(fn ($r) => $r->read_on->toDateString())->unique()->values();

        if ($days->count() < 2) {
            return null;
        }

        $since = $readings->first()->read_on->copy()->startOfDay();

        if ($since->diffInMonths($readings->last()->read_on) < 1) {
            return null;
        }

        $byDebt = $readings->groupBy('debt_account_id');

        $reported = 0.0;
        $app = 0.0;
        foreach ($byDebt as $chain) {
            $chain = $chain->values();
            for ($i = 1; $i < $chain->count(); $i++) {
                $delta = (float) $chain[$i - 1]->balance - (float) $chain[$i]->balance;
                if ($chain[$i]->kind === BalanceReadingKind::Reported) {
                    $reported += $delta;
                } else {
                    $app += $delta;
                }
            }
        }

        $points = [];
        $month = $since->copy()->startOfMonth();
        while ($month->lte($today)) {
            $end = $month->copy()->endOfMonth();
            $cutoff = $end->gt($today) ? $today->copy()->endOfDay() : $end;
            $total = 0.0;
            foreach ($byDebt as $chain) {
                $last = $chain->last(fn ($r) => $r->read_on->lte($cutoff));
                $total += $last ? (float) $last->balance : 0.0;
            }
            $points[] = ['month' => $month->format('Y-m'), 'label' => $month->isoFormat('MMM YYYY'), 'total' => round($total, 2)];
            $month->addMonth();
        }

        $paidOff = $closed
            ->filter(fn (DebtAccount $d) => $d->closed_at !== null && $d->closed_at->gte($since))
            ->sortBy('closed_at')
            ->pluck('name')
            ->values()
            ->all();

        $paid = null;
        $charged = null;
        if ($observer !== null) {
            foreach ($linkedAccounts->unique('id') as $account) {
                $p = $observer->paymentsBetween($account, $since, $today);
                $c = $observer->chargesBetween($account, $since, $today);
                if ($p !== null) {
                    $paid = round(($paid ?? 0.0) + $p, 2);
                }
                if ($c !== null) {
                    $charged = round(($charged ?? 0.0) + $c, 2);
                }
            }
        }

        return new self($since, $points, round($reported, 2), round($app, 2), $paidOff, $paid, $charged);
    }

    public function first(): float
    {
        return $this->points[0]['total'];
    }

    public function latest(): float
    {
        return $this->points[count($this->points) - 1]['total'];
    }

    /** @return list<float> */
    public function series(): array
    {
        return array_column($this->points, 'total');
    }

    /** The card's sentences, in order. Stated, never graded. */
    public function sentences(): array
    {
        $since = $this->since->isoFormat('MMMM YYYY');

        $lines = [sprintf(
            'Since %s, what you owe has gone from %s to %s.',
            $since,
            Number::currency($this->first()),
            Number::currency($this->latest()),
        )];

        $lines[] = match (true) {
            abs($this->reportedChange) < 1 => 'Between your updates, the balances you reported have held about level.',
            $this->reportedChange > 0 => 'Between your updates, the balances you reported came down '.Number::currency($this->reportedChange).'.',
            default => 'Between your updates, the balances you reported went up '.Number::currency(abs($this->reportedChange)).'.',
        };

        if (abs($this->appMoved) >= 1) {
            $lines[] = 'Another '.Number::currency(abs($this->appMoved)).' of movement came from plans applied, '
                .'transfers and close-outs, which is not counted as paid.';
        }

        if ($this->paidOff !== []) {
            $count = count($this->paidOff);
            $lines[] = sprintf(
                'You have finished %d %s: %s.',
                $count,
                $count === 1 ? 'debt' : 'debts',
                implode(', ', $this->paidOff),
            );
        }

        $card = array_filter([
            $this->paid !== null ? 'paid '.Number::currency($this->paid).' into them' : null,
            $this->charged !== null ? 'put '.Number::currency($this->charged).' of new charges on them' : null,
        ]);

        if ($card !== []) {
            $lines[] = 'On your linked cards you '.implode(' and ', $card).'.';
        }

        return $lines;
    }
}
