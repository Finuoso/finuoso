<?php

namespace App\Support;

use App\Enums\FsaKind;
use App\Enums\HealthService;
use App\Models\HealthCareNeed;

/**
 * One plan and one household's needs, read once: the needs in claim order with
 * what each costs under this plan, the plan's terms and the comparison's tax
 * rates, all as plain values. HealthPlanCostCalculator::estimate() is
 * prepare() then run(); a caller that only changes counts — the simulation,
 * a thousand years of the same needs — prepares once and runs many times.
 * The counts are the one thing run() still reads off the needs themselves.
 *
 * Nothing here is arithmetic: it is the reading half of the one engine, so
 * the two halves cannot disagree about a figure.
 */
final readonly class HealthPreparedYear
{
    /**
     * @param  list<HealthCareNeed>  $needs  in claim order
     * @param  list<array{price: float, share: CostShare, member: int, id: int, memberName: string, name: string, service: HealthService}>  $facts  per need, same order
     */
    public function __construct(
        public int $planId,
        public array $needs,
        public array $facts,
        public float $premiums,
        public bool $premiumPreTax,
        public float $deductibleIndividual,
        public float $deductibleFamily,
        public bool $deductibleEmbedded,
        public float $deductibleEmbeddedIndividual,
        public float $oopMaxIndividual,
        public float $oopMaxFamily,
        public float $coinsurancePct,
        public float $hra,
        public FsaKind $fsaKind,
        public float $fsaElection,
        public float $fsaEmployer,
        public float $fsaCarryover,
        public bool $hsaEligible,
        public float $hsaEmployee,
        public float $hsaEmployer,
        public bool $hsaViaPayroll,
        public bool $hsaCatchUp,
        public float $payrollRate,
        public float $incomeRate,
    ) {}
}
