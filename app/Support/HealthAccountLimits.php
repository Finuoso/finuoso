<?php

namespace App\Support;

/**
 * One year of the IRS figures a health plan comparison is checked against.
 * Read from App\Support\Data\IrsHealthLimits; see there for where they come
 * from. The FSA pair is nullable because the IRS publishes it months after the
 * HSA figures — a year can be half known, and the half that is not is said so
 * rather than guessed.
 */
final readonly class HealthAccountLimits
{
    /** Set by statute (IRC §223(b)(3)), not indexed. */
    public const HSA_CATCH_UP = 1000.0;

    private function __construct(
        public int $year,
        public float $hsaSelf,
        public float $hsaFamily,
        public float $hdhpMinDeductibleSelf,
        public float $hdhpMinDeductibleFamily,
        public float $hdhpMaxOopSelf,
        public float $hdhpMaxOopFamily,
        public ?float $fsaMax,
        public ?float $fsaCarryover,
    ) {}

    /** @param array{hsa: array{0: float, 1: float}, hdhp_min_deductible: array{0: float, 1: float}, hdhp_max_oop: array{0: float, 1: float}, fsa?: array{0: float, 1: float}|null} $row */
    public static function make(int $year, array $row): self
    {
        return new self(
            $year,
            (float) $row['hsa'][0], (float) $row['hsa'][1],
            (float) $row['hdhp_min_deductible'][0], (float) $row['hdhp_min_deductible'][1],
            (float) $row['hdhp_max_oop'][0], (float) $row['hdhp_max_oop'][1],
            isset($row['fsa']) ? (float) $row['fsa'][0] : null,
            isset($row['fsa']) ? (float) $row['fsa'][1] : null,
        );
    }

    /** What may go into an HSA this year, employer money included. */
    public function hsaLimit(bool $family, bool $catchUp): float
    {
        return ($family ? $this->hsaFamily : $this->hsaSelf) + ($catchUp ? self::HSA_CATCH_UP : 0.0);
    }

    public function hdhpMinDeductible(bool $family): float
    {
        return $family ? $this->hdhpMinDeductibleFamily : $this->hdhpMinDeductibleSelf;
    }

    public function hdhpMaxOop(bool $family): float
    {
        return $family ? $this->hdhpMaxOopFamily : $this->hdhpMaxOopSelf;
    }
}
