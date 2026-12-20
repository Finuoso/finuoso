<?php

namespace App\Support;

use App\Enums\ChargeStat;

/**
 * What a linked card's ledger actually shows, over the last N complete months.
 *
 * A reading, never a commitment: nothing here is stored, and the engine never
 * sees it. The user turns one of these into a stored figure by choosing a claim
 * and a percentage in the edit-debt modal, which is what produces a
 * ChargeDerivation. Re-reading the ledger later produces a *new* observation,
 * which is compared against the stored derivation rather than replacing it —
 * see the charge-basis rule.
 *
 * `charged` per month is the card's own net new spending: negative non-transfer
 * amounts summed and negated, with refunds (positive non-transfer amounts)
 * netted against them and the month floored at zero. Transfers are excluded
 * because that is how a card payment is recorded, and a payment is not a charge.
 * Recognized interest is excluded too, and totalled in `interestLeftOut`,
 * because the payoff engine charges interest from the APR (CardChargeObserver).
 *
 * **Whether the balance is actually falling is a separate question from how much
 * is charged**, and it is the one that decides whether a forecast is offered at
 * all — see isTransactor().
 */
final class ChargeObservation
{
    /**
     * @param  list<array{month: string, label: string, charged: float}>  $months
     * @param  list<array{name: string, total: float}>  $topCategories
     */
    private function __construct(
        public readonly int $accountId,
        public readonly array $months,
        public readonly float $grossCharges,
        public readonly float $openingOwed,
        public readonly float $closingOwed,
        public readonly array $topCategories,
        public readonly string $windowStart,
        public readonly string $windowEnd,
        public readonly float $interestLeftOut,
    ) {}

    /**
     * @param  list<array{month: string, label: string, charged: float}>  $months
     * @param  list<array{name: string, total: float}>  $topCategories
     */
    public static function make(
        int $accountId,
        array $months,
        float $grossCharges,
        float $openingOwed,
        float $closingOwed,
        array $topCategories,
        string $windowStart,
        string $windowEnd,
        float $interestLeftOut = 0.0,
    ): self {
        return new self(
            $accountId,
            array_values($months),
            round($grossCharges, 2),
            round($openingOwed, 2),
            round($closingOwed, 2),
            array_values($topCategories),
            $windowStart,
            $windowEnd,
            round($interestLeftOut, 2),
        );
    }

    /** @return list<float> */
    public function values(): array
    {
        return array_map(fn (array $row) => (float) $row['charged'], $this->months);
    }

    public function figureFor(ChargeStat $stat): float
    {
        return $stat->of($this->values());
    }

    public function median(): float
    {
        return $this->figureFor(ChargeStat::Median);
    }

    public function mean(): float
    {
        return $this->figureFor(ChargeStat::Mean);
    }

    public function total(): float
    {
        return round(array_sum($this->values()), 2);
    }

    public function low(): float
    {
        return $this->months === [] ? 0.0 : round(min($this->values()), 2);
    }

    public function high(): float
    {
        return $this->months === [] ? 0.0 : round(max($this->values()), 2);
    }

    /** How much the balance actually came down across the window. */
    public function reduction(): float
    {
        return round($this->openingOwed - $this->closingOwed, 2);
    }

    /**
     * Whether enough is happening on this card for any of this to be worth
     * saying. A card seeing $8 a month is not a card being charged on, and a
     * forecast, a control and a nudge about it would all be noise.
     *
     * Measured on **gross** spending rather than on the net figure the forecast
     * uses, because the two disagree exactly where it matters: a card charged
     * $400 and paid off $400 every month nets to zero, and calling that "barely
     * used" would be the most confidently wrong thing this feature could say
     * about the very user it most needs to recognize. Gross says there is
     * something here; isTransactor() then says what it is.
     */
    public function isMeaningful(): bool
    {
        if ($this->months === []) {
            return false;
        }

        $floor = (float) config('finuoso.debt.min_meaningful_charge');

        return $this->median() >= $floor
            || $this->grossCharges / count($this->months) >= $floor;
    }

    /**
     * Whether this card is being *used* rather than paid down.
     *
     * Decided on **balance trend, not payment classification**. Payments are
     * usually the legs of a transfer and so are excluded from `charged`
     * already, but they need not be — a user may record one as a plain inflow,
     * and then no rule about signs and transfers separates a payment from a
     * refund. The balance has no such ambiguity: it is what it is on both
     * dates, and if it has not moved while thousands of dollars went across the
     * card, that card is a spending account with a grace period.
     *
     * It matters because modeling charges on such a card reports "never pays
     * off" — arithmetically true, and useless to somebody who clears it every
     * month by design. So the observer declines to forecast rather than
     * offering a figure that can only produce that answer. The finding is shown
     * with its evidence rather than silently applied, and the dollar field
     * stays editable, so this narrows what the app *offers* without deciding
     * anything the user cannot overrule.
     */
    public function isTransactor(): bool
    {
        if ($this->months === [] || $this->grossCharges <= 0) {
            return false;
        }

        // **The test is "does the balance clear each cycle", not "is the
        // balance flat".** A flat balance was the first definition and it was
        // wrong in both directions. It called a *growing* balance a transactor
        // — someone charging and not paying, who is the user this feature most
        // needs to model, not decline. And it called a static $3,000 revolving
        // balance one too, when "these payments never clear this card" is the
        // plain truth about that account and worth saying.
        //
        // A real transactor carries about one cycle of spending and no more:
        // they charge it, the statement arrives, they pay it in full. So the
        // reading is what is *owed* against what a month costs. Gross, not net,
        // because a payment entered as a plain inflow rather than a transfer
        // nets its own month to zero and would leave nothing to compare.
        $perMonth = $this->grossCharges / count($this->months);

        return $this->closingOwed <= $perMonth * (float) config('finuoso.debt.transactor_cycle_multiple');
    }

    /**
     * Whether a stored figure has drifted far enough from this reading to be
     * worth mentioning. Both directions: a figure that is too high is as wrong
     * as one that is too low, and someone who cut their spending has earned the
     * smaller number as much as someone who did not has earned the warning.
     */
    public function hasDriftedFrom(float $stored): bool
    {
        // A transactor's net figure is near zero by construction, so comparing
        // a stored forecast against it would report a huge drop in spending
        // from somebody who has not changed a thing.
        if (! $this->isMeaningful() || $this->isTransactor()) {
            return false;
        }

        $observed = $this->median();
        $tolerance = max(
            $observed * (float) config('finuoso.debt.charge_drift_ratio'),
            (float) config('finuoso.debt.min_meaningful_charge'),
        );

        return abs($observed - $stored) > $tolerance;
    }

    /**
     * The shape the edit-debt modal reads. Plain scalars and arrays throughout,
     * since this crosses to the browser as JSON.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'account_id' => $this->accountId,
            'months' => $this->months,
            'median' => $this->median(),
            'mean' => $this->mean(),
            'low' => $this->low(),
            'high' => $this->high(),
            'total' => $this->total(),
            'gross_charges' => $this->grossCharges,
            'opening_owed' => $this->openingOwed,
            'closing_owed' => $this->closingOwed,
            'reduction' => $this->reduction(),
            'window_start' => $this->windowStart,
            'window_end' => $this->windowEnd,
            'top_categories' => $this->topCategories,
            'interest_left_out' => $this->interestLeftOut,
            'meaningful' => $this->isMeaningful(),
            'transactor' => $this->isTransactor(),
        ];
    }
}
