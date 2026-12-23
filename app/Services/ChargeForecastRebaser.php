<?php

namespace App\Services;

use App\Enums\ChargeStat;
use App\Models\DebtAccount;
use App\Support\ChargeDerivation;
use App\Support\ChargeObservation;

/**
 * Set a card's charge forecast to what its ledger shows it taking on now.
 *
 * What the debt modal saves when a reader opens it, leaves the dial at 100% and
 * presses Save, for the two nudges that offer that without the trip. All of it
 * and never a share: a percentage is the reader's own intention, and there is
 * nobody at a dial here to state one (the charge-basis rule in
 * App\Support\ChargeDerivation).
 */
class ChargeForecastRebaser
{
    /** The figure a rebase would write, or null where the modal would offer none either. */
    public function figure(?ChargeObservation $observation): ?float
    {
        if ($observation === null || ! $observation->isMeaningful() || $observation->isTransactor()) {
            return null;
        }

        // Zero is a card that has gone quiet in most months, and the modal reads a
        // zero basis as "no forecast": not a figure to put on a button.
        $figure = round($observation->median(), 2);

        return $figure > 0 ? $figure : null;
    }

    public function apply(DebtAccount $debt, ChargeObservation $observation): void
    {
        $derivation = ChargeDerivation::make(
            basis: $observation->median(),
            pct: 100,
            stat: ChargeStat::Median,
            months: $observation->months,
            observedOn: $observation->windowEnd,
            accountId: (int) $debt->account_id,
        );

        $debt->update([
            'monthly_charge' => $derivation->figure(),
            'charge_derivation' => $derivation->toArray(),
        ]);
    }
}
