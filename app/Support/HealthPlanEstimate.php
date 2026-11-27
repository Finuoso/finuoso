<?php

namespace App\Support;

use App\Enums\HealthUsageLevel;

/**
 * What one plan costs over one plan year at one level of care — or in the
 * worst case, when $level is null. A coverage choice that splits the
 * household across plans is the same shape, its enrollments' estimates added
 * component by component (combine()), with the parts kept beside it.
 *
 * **The net figure is the sum of the receipt, never a second formula.**
 * receiptRows() lists every signed component and net() adds them up, so the
 * breakdown card the Overview prints and the number it ranks plans by cannot
 * disagree. Only cash that changes hands this plan year is counted: premiums
 * after the tax they save, the household's share of care, and what the
 * employer and the tax code put back. An HSA balance left at the end of the
 * year is the household's own money and is shown as carried forward, never
 * subtracted — see the HSA rule in docs/health-insurance-rules.md.
 */
final readonly class HealthPlanEstimate
{
    /**
     * @param  list<HealthNeedCost>  $lines
     * @param  list<self>  $parts  one per enrollment when this is a split choice's sum; empty otherwise
     */
    private function __construct(
        /** The plan, or for a combined estimate the coverage choice (HealthCoverageChoice::$id). */
        public int $planId,
        public ?HealthUsageLevel $level,
        /** True when two or more people are covered, so the family figures apply. */
        public bool $family,
        public float $premiums,
        public float $premiumTaxSavings,
        /** The household's share of covered care: deductible, copays, coinsurance, capped at the out-of-pocket maximum. */
        public float $medicalOop,
        /** Care the plan does not pay toward at all: uncovered services, dental, vision. */
        public float $outsidePlan,
        /** The dental and vision part of $outsidePlan, which a limited-purpose FSA may pay. */
        public float $outsideDentalVision,
        public float $hraReimbursed,
        public float $fsaUsed,
        public float $fsaCarried,
        public float $fsaForfeitedEmployer,
        public float $fsaForfeitedEmployee,
        public float $employerFsa,
        public float $employerHsa,
        public float $hsaEmployee,
        public float $hsaCarriedForward,
        public float $contributionTaxSavings,
        public ?int $deductibleMetMonth,
        public ?int $oopMaxMetMonth,
        public array $lines,
        /** The household's own HSA contribution that saved tax — what the shared family limit is checked against. */
        public float $hsaTaxAdvantaged = 0.0,
        /** Tax not saved because two HSAs together went past the family limit spouses share. */
        public float $hsaSharedLimitLost = 0.0,
        public array $parts = [],
    ) {}

    public static function make(mixed ...$args): self
    {
        foreach ($args as $key => $value) {
            if (is_float($value)) {
                $args[$key] = round($value, 2);
            }
        }

        return new self(...$args);
    }

    /**
     * A split choice's year: its enrollments' estimates added up, because
     * separate plans adjudicate separately. Family is true when any of them
     * is on family figures; the met months are left out, since "the
     * deductible" no longer names one thing. $hsaSharedLimitLost is the one
     * figure no single enrollment can know — see the accounts rule.
     *
     * @param  list<self>  $parts
     */
    public static function combine(int $choiceId, array $parts, float $hsaSharedLimitLost = 0.0): self
    {
        if (count($parts) === 1 && $hsaSharedLimitLost === 0.0) {
            $only = $parts[0];

            return new self(...['planId' => $choiceId] + get_object_vars($only));
        }

        $sum = fn (string $field) => array_sum(array_map(fn (self $part) => $part->{$field}, $parts));

        return self::make(
            planId: $choiceId,
            level: $parts[0]->level ?? null,
            family: collect($parts)->contains(fn (self $part) => $part->family),
            premiums: $sum('premiums'),
            premiumTaxSavings: $sum('premiumTaxSavings'),
            medicalOop: $sum('medicalOop'),
            outsidePlan: $sum('outsidePlan'),
            outsideDentalVision: $sum('outsideDentalVision'),
            hraReimbursed: $sum('hraReimbursed'),
            fsaUsed: $sum('fsaUsed'),
            fsaCarried: $sum('fsaCarried'),
            fsaForfeitedEmployer: $sum('fsaForfeitedEmployer'),
            fsaForfeitedEmployee: $sum('fsaForfeitedEmployee'),
            employerFsa: $sum('employerFsa'),
            employerHsa: $sum('employerHsa'),
            hsaEmployee: $sum('hsaEmployee'),
            hsaCarriedForward: $sum('hsaCarriedForward'),
            contributionTaxSavings: $sum('contributionTaxSavings'),
            deductibleMetMonth: null,
            oopMaxMetMonth: null,
            lines: array_merge([], ...array_map(fn (self $part) => $part->lines, $parts)),
            hsaTaxAdvantaged: $sum('hsaTaxAdvantaged'),
            hsaSharedLimitLost: $hsaSharedLimitLost,
            parts: $parts,
        );
    }

    /**
     * This estimate with $extra more of its FSA spent — on the costs of family
     * members on another plan, which an FSA pays as readily as its own
     * enrollee's. The leftover is carried over up to the plan's allowance and
     * the rest forfeited, employer money first, exactly as run() does it.
     */
    public function withFsaSpent(float $extra, float $carryoverAllowance): self
    {
        $unspent = max(0.0, $this->fsaCarried + $this->fsaForfeitedEmployer + $this->fsaForfeitedEmployee - $extra);
        $carried = min($unspent, $carryoverAllowance);
        $forfeited = $unspent - $carried;
        $employerPool = $this->employerFsa + $this->fsaForfeitedEmployer;
        $forfeitedEmployer = min($forfeited, $employerPool);

        return self::make(...[
            'fsaUsed' => $this->fsaUsed + $extra,
            'fsaCarried' => $carried,
            'fsaForfeitedEmployer' => $forfeitedEmployer,
            'fsaForfeitedEmployee' => $forfeited - $forfeitedEmployer,
            'employerFsa' => $employerPool - $forfeitedEmployer,
        ] + get_object_vars($this));
    }

    /** What is left for the household to pay after this plan's own accounts. */
    public function unreimbursed(): float
    {
        return max(0.0, $this->medicalOop + $this->outsidePlan - $this->hraReimbursed - $this->fsaUsed);
    }

    /**
     * Every signed component of the net cost, in reading order. A zero row is
     * left out unless it is one of the three every plan has.
     *
     * @return list<array{key: string, label: string, amount: float}>
     */
    public function receiptRows(): array
    {
        $rows = [
            ['key' => 'premiums', 'label' => 'Premiums', 'amount' => $this->premiums],
            ['key' => 'premium_tax', 'label' => 'Tax saved on premiums', 'amount' => -$this->premiumTaxSavings],
            ['key' => 'medical', 'label' => 'Your share of covered care', 'amount' => $this->medicalOop],
            ['key' => 'outside', 'label' => 'Care the plan does not cover', 'amount' => $this->outsidePlan],
            ['key' => 'hra', 'label' => 'Paid by the HRA', 'amount' => -$this->hraReimbursed],
            ['key' => 'employer_hsa', 'label' => 'Employer HSA contribution', 'amount' => -$this->employerHsa],
            ['key' => 'employer_fsa', 'label' => 'Employer FSA money', 'amount' => -$this->employerFsa],
            ['key' => 'account_tax', 'label' => 'Tax saved on HSA/FSA contributions', 'amount' => -$this->contributionTaxSavings],
            ['key' => 'hsa_shared_limit', 'label' => 'HSA tax saving past the shared family limit', 'amount' => $this->hsaSharedLimitLost],
            ['key' => 'forfeited', 'label' => 'FSA money forfeited', 'amount' => $this->fsaForfeitedEmployee],
        ];

        return array_values(array_filter(
            $rows,
            fn (array $row) => in_array($row['key'], ['premiums', 'premium_tax', 'medical'], true) || abs($row['amount']) >= 0.005,
        ));
    }

    /** What the plan year costs the household, all told. */
    public function net(): float
    {
        return round(array_sum(array_column($this->receiptRows(), 'amount')), 2);
    }

    /**
     * The household's share of care, person by person — what the per-person
     * chart stacks. Read from the receipt lines, so the people sum to
     * careCost() at any level; the worst case has no lines (it reads no
     * counts) and so no people.
     *
     * @return array<int, float> keyed by member id
     */
    public function byMember(): array
    {
        $paid = [];
        foreach ($this->lines as $line) {
            $paid[$line->memberId] = ($paid[$line->memberId] ?? 0.0) + $line->paid;
        }

        return array_map(fn (float $amount) => round($amount, 2), $paid);
    }

    /** Everything the household pays toward care, before any account reimburses it. */
    public function careCost(): float
    {
        return round($this->medicalOop + $this->outsidePlan, 2);
    }
}
