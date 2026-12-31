<?php

namespace App\Bills;

use App\Enums\BillDirection;
use App\Enums\BillFrequency;
use App\Support\RecurringCharge;
use Illuminate\Support\Carbon;

/** A repeating charge or deposit in the ledger that no bill covers yet. */
final readonly class BillSuggestion
{
    /** The next date, for the Add Bill dialog. */
    public Carbon $nextOn;

    public function __construct(
        public string $merchantKey,
        public BillDirection $direction,
        public RecurringCharge $charge,
        /** The latest price, or the usual figure where it moves. */
        public float $amount,
        public bool $varies,
        /** The two days of the month, mid-month first, for twice a month alone. @var array{0: int, 1: int}|null */
        public ?array $days,
        public ?int $categoryId,
        public int $accountId,
        public int $lastTransactionId,
        /** The first day the next one may fall on. */
        Carbon $after,
    ) {
        $this->nextOn = $this->schedule()->onOrAfter($after);
    }

    public function frequency(): BillFrequency
    {
        return BillFrequency::from($this->charge->cadence->value);
    }

    /** The day beside the next one, as the Add Bill dialog asks for it. */
    public function secondDay(): ?int
    {
        return $this->days === null ? null : $this->days[$this->nextOn->day === $this->days[0] ? 1 : 0];
    }

    /** A date the schedule can be counted from, no later than the last deposit's payday. */
    public function anchorOn(): Carbon
    {
        // The mid-month day, since a schedule reads the last of a short month
        // as the last of every month.
        return $this->days === null
            ? $this->charge->lastOn
            : $this->charge->lastOn->copy()->startOfMonth()->subMonth()->day($this->days[0]);
    }

    public function schedule(): BillSchedule
    {
        return new BillSchedule($this->anchorOn(), $this->frequency(), null, $this->days[1] ?? null);
    }

    public function isPaycheck(): bool
    {
        return $this->direction === BillDirection::In;
    }

    /** What makes it this suggestion, for refusing it. */
    public function identity(): string
    {
        return self::identityOf($this->merchantKey, $this->direction, $this->frequency());
    }

    public static function identityOf(string $merchantKey, BillDirection $direction, BillFrequency $frequency): string
    {
        return implode("\n", [$merchantKey, $direction->value, $frequency->value]);
    }
}
