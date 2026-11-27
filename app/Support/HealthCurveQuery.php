<?php

namespace App\Support;

use App\Enums\HealthService;
use App\Enums\HealthUsageLevel;
use App\Models\HealthComparison;

/**
 * Which break-even curve to draw: what grows along the axis while everything
 * else holds still. Three drivers, because "how much care" is not one question
 * — see the curve-drivers rule in docs/health-insurance-rules.md.
 *
 *  - **care**: the household's own care walked from none through Low, Medium
 *    and High and on past every plan's maximum — every claim real, so a copay
 *    is charged per visit and the three estimates sit on the lines. Optionally
 *    one person's care, with everyone else held at Medium.
 *  - **bill**: one extra bill on top of a year (or of nothing, which is the
 *    spreadsheet's chart), charged as one service or on the plan's headline
 *    terms, shared by everyone or on one person.
 *  - **need**: one need's count from none upward, everything else at Medium.
 */
final readonly class HealthCurveQuery
{
    public const CARE = 'care';

    public const BILL = 'bill';

    public const NEED = 'need';

    /** The services an extra bill may be charged as: the big-ticket rows a bad year is made of. */
    public const BILL_SERVICES = [
        HealthService::InpatientStay,
        HealthService::OutpatientSurgery,
        HealthService::EmergencyRoom,
        HealthService::Imaging,
        HealthService::Specialist,
    ];

    private function __construct(
        public string $driver,
        /** care: whose care walks (null = everyone); bill: who bears it (null = shared evenly). */
        public ?int $memberId = null,
        public ?int $needId = null,
        /** bill: the service it is charged as; null = the plan's headline terms. */
        public ?HealthService $service = null,
        /** bill: the year it lands on top of; null = no other care. */
        public ?HealthUsageLevel $base = null,
    ) {}

    public static function care(?int $memberId = null): self
    {
        return new self(self::CARE, memberId: $memberId);
    }

    public static function bill(?HealthService $service = null, ?int $memberId = null, ?HealthUsageLevel $base = null): self
    {
        return new self(self::BILL, memberId: $memberId, service: $service, base: $base);
    }

    public static function need(int $needId): self
    {
        return new self(self::NEED, needId: $needId);
    }

    /**
     * What the Overview opens on: the household's own care, unless it holds no
     * covered care to walk — then the spreadsheet's one bill, which needs none.
     */
    public static function defaultFor(HealthComparison $comparison): self
    {
        return self::hasCareToWalk($comparison, null) ? self::care() : self::bill();
    }

    /** True when someone (or the one person named) expects covered care in a High year. */
    public static function hasCareToWalk(HealthComparison $comparison, ?int $memberId): bool
    {
        return $comparison->members
            ->filter(fn ($member) => $memberId === null || $member->id === $memberId)
            ->flatMap->needs
            ->contains(fn ($need) => $need->service->coveredByMedicalPlan() && $need->high_count > 0 && (float) $need->unit_cost > 0);
    }

    /** An extra bill's service, as the picker and the caption name it. */
    public static function serviceLabel(HealthService $service): string
    {
        return match ($service) {
            HealthService::InpatientStay => 'A hospital stay',
            HealthService::OutpatientSurgery => 'Outpatient surgery',
            HealthService::EmergencyRoom => 'An emergency-room visit',
            HealthService::Imaging => 'Imaging (CT, MRI)',
            default => 'Specialist care',
        };
    }

    /** @return array{driver: string, member: ?int, need: ?int, service: ?string, base: ?string} */
    public function toArray(): array
    {
        return [
            'driver' => $this->driver,
            'member' => $this->memberId,
            'need' => $this->needId,
            'service' => $this->service?->value,
            'base' => $this->base?->value,
        ];
    }
}
