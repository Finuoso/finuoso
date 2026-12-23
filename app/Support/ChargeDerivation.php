<?php

namespace App\Support;

use App\Enums\ChargeStat;
use Illuminate\Support\Carbon;

/**
 * How a debt's monthly charge figure was arrived at.
 *
 * Stored as JSON on debt_accounts.charge_derivation beside the figure itself,
 * the same figure-plus-working pair retirement spend uses
 * (RetirementSpendDerivation). The number alone would support neither of the
 * two things this feature needs: it could not be aged, so nothing could notice
 * the ledger had moved away from it — and, more sharply, it could not be
 * *revised* without compounding.
 *
 * **The charge-basis rule.** A percentage is stored with the figure it was
 * taken of, and re-basing is an explicit act. `basis` is what the ledger read
 * at commit time, `pct` is what the user chose of it, and `figure()` is their
 * product. Re-opening the modal shows the stored basis and the stored
 * percentage, so pressing Save again writes the same number it read.
 *
 * Without the stored basis, "40% of recent charges" would be re-evaluated
 * against a *fresh* observation every time the debt was saved: a user who set
 * 40% and then actually cut their spending would see the app trim another 40%
 * off the reduced figure, and again on the next save. The dial would eat
 * itself. Nothing here recomputes on its own; the ledger drifting away from
 * `basis` is what `debt-charges-drifted` exists to mention, and the user
 * re-bases by choosing to.
 *
 * **Read-tolerant by construction**, in the manner of GuidanceSnapshot::fromArray()
 * — unknown keys dropped, an unrecognized stat reading as the default, a
 * malformed blob reading as empty. A blob written by one release is read by the
 * next, and the modal that renders this must never 500 because an older shape
 * is on disk. That tolerance is also what lets the per-category worksheet land
 * later without a migration: it adds rows to this blob, and a figure saved by
 * the dial simply carries none.
 */
final class ChargeDerivation
{
    /**
     * @param  list<array{month: string, charged: float}>  $months
     */
    private function __construct(
        public readonly float $basis,
        public readonly int $pct,
        public readonly ChargeStat $stat,
        public readonly array $months,
        public readonly ?string $observedOn,
        public readonly ?int $accountId,
    ) {}

    /**
     * @param  list<array{month: string, charged: float}>  $months
     */
    public static function make(
        float $basis,
        int $pct,
        ChargeStat $stat,
        array $months = [],
        ?string $observedOn = null,
        ?int $accountId = null,
    ): self {
        return new self($basis, $pct, $stat, array_values($months), $observedOn, $accountId);
    }

    public static function empty(): self
    {
        return new self(0.0, 100, ChargeStat::Median, [], null, null);
    }

    /**
     * @param  array<string, mixed>|null  $data
     */
    public static function fromArray(?array $data): self
    {
        if (! is_array($data)) {
            return self::empty();
        }

        $months = [];

        foreach (is_array($data['months'] ?? null) ? $data['months'] : [] as $row) {
            if (! is_array($row) || ! isset($row['month'])) {
                continue;
            }

            $months[] = [
                'month' => (string) $row['month'],
                'charged' => round((float) ($row['charged'] ?? 0), 2),
            ];
        }

        $accountId = $data['account_id'] ?? null;

        return new self(
            basis: round((float) ($data['basis'] ?? 0), 2),
            // Clamped rather than trusted: the figure is this times the basis,
            // and a blob claiming 4,000% would put a number on screen that no
            // control in the app could have produced.
            pct: max(0, min(200, (int) ($data['pct'] ?? 100))),
            stat: ChargeStat::tryFrom((string) ($data['stat'] ?? '')) ?? ChargeStat::Median,
            months: $months,
            observedOn: isset($data['observed_on']) ? (string) $data['observed_on'] : null,
            accountId: is_numeric($accountId) ? (int) $accountId : null,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'basis' => round($this->basis, 2),
            'pct' => $this->pct,
            'stat' => $this->stat->value,
            'observed_on' => $this->observedOn,
            'account_id' => $this->accountId,
            'months' => array_map(fn (array $row) => [
                'month' => $row['month'],
                'charged' => round($row['charged'], 2),
            ], $this->months),
        ];
    }

    /**
     * The monthly figure this derivation resolves to — what the engine reads.
     *
     * Recomputed from basis and percentage rather than stored a second time,
     * for the reason RetirementSpendDerivation::total() recomputes from its
     * rows: a stored total can disagree with its own working, and then the
     * page shows a number that nothing on it adds up to.
     */
    public function figure(): float
    {
        return round($this->basis * $this->pct / 100, 2);
    }

    public function isEmpty(): bool
    {
        return $this->basis <= 0 && $this->months === [];
    }

    /** Whether the user asked for less than the card has actually been seeing. */
    public function isReduced(): bool
    {
        return $this->pct < 100;
    }

    public function isFrozen(): bool
    {
        return $this->pct === 0;
    }

    /**
     * How many months old the observation behind this figure is. Null when
     * there is no observation date to age — a hand-typed figure is not stale,
     * it is just a figure.
     */
    public function ageInMonths(?Carbon $today = null): ?int
    {
        if ($this->observedOn === null) {
            return null;
        }

        $today ??= UserClock::today();

        return max(0, (int) floor(Carbon::parse($this->observedOn)->startOfDay()->diffInMonths($today->copy()->startOfDay())));
    }
}
