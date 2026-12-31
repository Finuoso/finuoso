<?php

namespace App\Support;

use App\Enums\ChargeCadence;
use Illuminate\Support\Carbon;
use Illuminate\Support\Number;

/**
 * One repeating charge found in a budget line's ledger.
 *
 * A reading, never a verdict — the ChargeObservation stance. It states what
 * the ledger shows (who, how often, how much, when last) and stops. In
 * particular `lapsed` is **wording**, not a judgement: "none since" is a fact
 * about the ledger, while "cancelled" would be a claim about the world that
 * the same data makes equally well for a skipped month, a changed card or an
 * account that simply stopped syncing. The reader decides which it is.
 *
 * Never stored. A budget item made from one carries the name, the annual
 * figure and this sentence as its note, and nothing that ties it back here.
 */
final readonly class RecurringCharge
{
    public function __construct(
        public string $name,
        public ChargeCadence $cadence,
        public float $typical,
        public float $low,
        public float $high,
        public int $count,
        public Carbon $firstOn,
        public Carbon $lastOn,
        public bool $lapsed,
    ) {}

    /** What a year of it costs — the figure a budget item is offered at. */
    public function annual(): float
    {
        return round($this->typical * $this->cadence->perYear(), 2);
    }

    /**
     * Where the figure came from, in one line: the source sentence every
     * surface prints beside it, and the note an item made from it keeps. $received
     * is for money coming in, which App\Bills\BillFinder reads the same way.
     */
    public function sentence(bool $received = false): string
    {
        $amount = Number::currency($this->typical);
        if (abs($this->high - $this->low) >= 0.01) {
            $amount = 'about '.$amount;
        }

        return sprintf(
            $received ? '%s %s, %d deposits since %s, last received %s%s' : '%s %s, %d charges since %s, last charged %s%s',
            $amount,
            $this->cadence->label(),
            $this->count,
            $this->firstOn->format('M Y'),
            $this->lastOn->format('M j, Y'),
            $this->lapsed ? ', none since' : '',
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'cadence' => $this->cadence->value,
            'typical' => Money::plain($this->typical),
            'amount' => Money::plain($this->annual()),
            'last_on' => $this->lastOn->toDateString(),
            'lapsed' => $this->lapsed,
            'sentence' => $this->sentence(),
        ];
    }
}
