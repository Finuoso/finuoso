<?php

namespace App\Support;

use App\Enums\AssetClass;

/**
 * What one retirement account holds, as a percentage split across AssetClass.
 *
 * **Percentages, never dollar figures, and that is a hard constraint rather than
 * a UI preference.** The affine-basis rule (docs/retirement-rules.md) lets a
 * milestone scale, move a fraction, add a constant or set a rate, and forbids
 * clamping or taking a min() of two state values. A dollar-denominated
 * allocation would have to be clamped against what the account holds in that
 * month, which depends on the contribution slider — and min() is not affine, so
 * the two live sliders would stop composing. A share means the same thing
 * wherever it lands. This is the same reason AllocationShift moves a percentage.
 *
 * Stored as JSON on retirement_accounts.allocation, and **read-tolerant by
 * construction** in the manner of RetirementSpendDerivation and
 * GuidanceSnapshot::fromArray(). A blob written by one release is read by the
 * next: unknown keys are dropped and missing ones read as zero, so adding a
 * fourth asset class later needs no migration and no backfill. A malformed blob
 * reads as *no allocation at all* rather than as an empty one — an account
 * whose JSON cannot be understood must fall back to its stated return, not
 * claim to hold nothing.
 *
 * Weights are normalized on construction rather than validated to exactly 100.
 * The form enforces the sum; this class is also fed by fromArray() reading
 * whatever is on disk, and a stored 99.99 from an old rounding must not make a
 * projection throw. Normalizing is the degrade that preserves the mix.
 */
final class PortfolioAllocation
{
    /**
     * @param  array<string, float>  $weights  keyed by AssetClass value, summing to 100
     */
    private function __construct(public readonly array $weights) {}

    public static function make(float $stocks, float $bonds, float $cash): self
    {
        return self::normalized([
            AssetClass::Stocks->value => $stocks,
            AssetClass::Bonds->value => $bonds,
            AssetClass::Cash->value => $cash,
        ]);
    }

    /**
     * Read a stored blob. Null when there is nothing usable to read — see the
     * class docblock on why that is not the same as an empty allocation.
     *
     * @param  array<string, mixed>|null  $data
     */
    public static function fromArray(?array $data): ?self
    {
        if ($data === null) {
            return null;
        }

        $weights = [];

        foreach (AssetClass::cases() as $class) {
            $value = $data[$class->value] ?? null;

            $weights[$class->value] = is_numeric($value) ? max(0.0, (float) $value) : 0.0;
        }

        return array_sum($weights) <= 0 ? null : self::normalized($weights);
    }

    /**
     * @param  array<string, float>  $weights
     */
    private static function normalized(array $weights): self
    {
        $total = array_sum($weights);

        if ($total <= 0) {
            // Nothing stated. An all-cash reading is the honest degrade: it is
            // the only mix that claims no growth the user did not describe.
            return new self([
                AssetClass::Stocks->value => 0.0,
                AssetClass::Bonds->value => 0.0,
                AssetClass::Cash->value => 100.0,
            ]);
        }

        $scaled = [];

        foreach ($weights as $key => $weight) {
            $scaled[$key] = round($weight / $total * 100, 2);
        }

        return new self($scaled);
    }

    public function weight(AssetClass $class): float
    {
        return $this->weights[$class->value] ?? 0.0;
    }

    /**
     * The weight as a fraction of one, which is what every blend wants.
     */
    public function share(AssetClass $class): float
    {
        return $this->weight($class) / 100;
    }

    /**
     * "90/10/0" — the shorthand the account table, the strategy preview and the
     * rebalance follow-up all print. One writer, so those three can never
     * describe the same mix differently.
     */
    public function shorthand(): string
    {
        return implode('/', array_map(
            fn (AssetClass $class) => (string) round($this->weight($class)),
            AssetClass::cases(),
        ));
    }

    public function equals(?self $other): bool
    {
        if ($other === null) {
            return false;
        }

        foreach (AssetClass::cases() as $class) {
            if (abs($this->weight($class) - $other->weight($class)) > 0.005) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return array<string, float>
     */
    public function toArray(): array
    {
        return $this->weights;
    }
}
