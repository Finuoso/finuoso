<?php

namespace App\Support;

use App\Enums\BalanceReadingKind;
use App\Models\DebtAccount;
use App\Models\DebtBalanceReading;
use App\Services\CardChargeObserver;
use App\Services\DebtPayoffCalculator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Number;

/**
 * How far a debt has come between the reader's last two reported balances,
 * against what its minimum payments alone would have done over the same months.
 *
 * Read from DebtBalanceReading rather than the ledger, so it works for every
 * debt and every way a payment is made — which is the point: a card paid from
 * an account the app never sees is still a card being paid.
 *
 * **Against the minimums, not against the course.** The course is a cascading
 * whole-portfolio walk under settings that may have changed since the earlier
 * reading, and one debt's two readings cannot honestly rebuild what it promised
 * then. The minimum walk is the one baseline that can be rebuilt —
 * DebtPayoffCalculator::balanceAfterMonths(), the same walk /balances offers —
 * and it already prices in interest, promotions and modelled charges, so the
 * gap means money paid beyond what was required. Known approximation: the walk
 * uses the debt's *current* rate and minimum, so terms edited between the two
 * readings shift the comparison.
 *
 * **A linked card says what the ledger saw instead.** Its payments into the
 * card across the same window (CardChargeObserver::paymentsBetween()) are set
 * against its minimums for those months, *replacing* the walk's clause rather
 * than joining it: the walk prices in modelled charges and the payments do
 * not, so the two can disagree, and one debt showing both would be one line
 * arguing with itself. The balance movement still comes from the readings,
 * so "down $X" always agrees with the balance in the same row. Where payments
 * outran the drop, the line names what new charges and interest absorbed.
 *
 * Stated, never graded — the balance freshness rule's stance. Null whenever
 * there is no fair comparison: fewer than two readings, a latest reading the
 * app wrote rather than the reader (a baseline moves a balance without a
 * payment), or less than a whole month between them.
 */
final readonly class DebtProgress
{
    private function __construct(
        public Carbon $since,
        public float $paidDown,
        public float $beyondMinimums,
        public ?float $paid = null,
        public float $minimumsDue = 0.0,
    ) {}

    /** @param  Collection<int, DebtBalanceReading>  $readings  newest first */
    public static function of(
        DebtAccount $debt,
        Collection $readings,
        DebtPayoffCalculator $calculator,
        ?CardChargeObserver $observer = null,
    ): ?self {
        [$latest, $previous] = [$readings->get(0), $readings->get(1)];

        if ($latest === null || $previous === null || $latest->kind === BalanceReadingKind::Baseline) {
            return null;
        }

        $months = (int) floor($previous->read_on->diffInMonths($latest->read_on));

        if ($months < 1) {
            return null;
        }

        // The debt as it stood at the earlier reading, walked forward on its
        // minimums. A clone, so the stored row is never touched.
        $then = (clone $debt)->forceFill(['balance' => $previous->balance]);
        $expected = $calculator->balanceAfterMonths($then, $previous->read_on->copy(), $months);

        $paid = $observer !== null && $debt->account !== null
            ? $observer->paymentsBetween($debt->account, $previous->read_on, $latest->read_on)
            : null;

        return new self(
            $previous->read_on,
            round((float) $previous->balance - (float) $latest->balance, 2),
            round($expected - (float) $latest->balance, 2),
            $paid,
            round((float) $debt->minimum_payment * $months, 2),
        );
    }

    public function text(): string
    {
        $moved = $this->paidDown >= 0
            ? 'down '.Number::currency($this->paidDown)
            : 'up '.Number::currency(abs($this->paidDown));

        if ($this->paid !== null) {
            return 'Since '.$this->since->isoFormat('MMM D, YYYY').': '.$moved.'. '.$this->paidText();
        }

        $versus = match (true) {
            abs($this->beyondMinimums) < 1 => 'about what the minimums alone would have done',
            $this->beyondMinimums > 0 => Number::currency($this->beyondMinimums).' more than the minimums alone would have',
            default => Number::currency(abs($this->beyondMinimums)).' less than the minimums alone would have',
        };

        return 'Since '.$this->since->isoFormat('MMM D, YYYY').': '.$moved.', '.$versus.'.';
    }

    /** The ledger's half: what was paid in, against the minimums for those months. */
    private function paidText(): string
    {
        $gap = round($this->paid - $this->minimumsDue, 2);

        $versus = match (true) {
            abs($gap) < 1 => 'about its minimums',
            $gap > 0 => Number::currency($gap).' more than its minimums',
            default => Number::currency(abs($gap)).' less than its minimums',
        };

        $absorbed = round($this->paid - max(0.0, $this->paidDown), 2);

        return 'You paid '.Number::currency($this->paid).' into it, '.$versus
            .($absorbed >= 1
                ? ' — new charges and interest absorbed '.Number::currency($absorbed).' of it.'
                : '.');
    }
}
