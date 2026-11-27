<?php

namespace App\Support;

use App\Enums\CostShareRule;
use Illuminate\Support\Number;

/**
 * One row of a plan's benefits table: the rule, and the copay or coinsurance
 * it needs. A null coinsurance means "the plan's own rate" rather than zero —
 * most rows say "Deductible then 20%" with the same 20% as the plan headline,
 * and storing that figure twenty times would let one row quietly disagree
 * after the headline is edited.
 */
final readonly class CostShare
{
    private function __construct(
        public CostShareRule $rule,
        public ?float $copay,
        public ?float $coinsurancePct,
    ) {}

    public static function make(CostShareRule $rule, ?float $copay = null, ?float $coinsurancePct = null): self
    {
        return new self(
            $rule,
            $rule->usesCopay() ? max(0.0, (float) $copay) : null,
            $rule->usesCoinsurance() && $coinsurancePct !== null ? min(100.0, max(0.0, $coinsurancePct)) : null,
        );
    }

    /** The coinsurance this row charges, as a fraction, given the plan's own rate. */
    public function coinsuranceRate(float $planPct): float
    {
        return ($this->coinsurancePct ?? $planPct) / 100;
    }

    /** The row in words, as an SBC would print it: "$40 copay", "Deductible, then 20%". */
    public function describe(float $planPct): string
    {
        $copay = Number::currency((float) $this->copay, precision: fmod((float) $this->copay, 1.0) === 0.0 ? 0 : 2);
        $rate = rtrim(rtrim(number_format($this->coinsurancePct ?? $planPct, 2), '0'), '.').'%';

        return match ($this->rule) {
            CostShareRule::NoCharge => 'No charge',
            CostShareRule::Copay => $copay.' copay',
            CostShareRule::Coinsurance => $rate.' coinsurance',
            CostShareRule::DeductibleThenCopay => 'Deductible, then '.$copay.' copay',
            CostShareRule::DeductibleThenCoinsurance => 'Deductible, then '.$rate,
            CostShareRule::NotCovered => 'Not covered',
        };
    }

    /** True when this row says exactly what the default would. */
    public function equals(self $other): bool
    {
        return $this->rule === $other->rule
            && $this->copay === $other->copay
            && $this->coinsurancePct === $other->coinsurancePct;
    }

    /** @return array{rule: string, copay: ?float, coinsurance_pct: ?float} */
    public function toArray(): array
    {
        return ['rule' => $this->rule->value, 'copay' => $this->copay, 'coinsurance_pct' => $this->coinsurancePct];
    }
}
