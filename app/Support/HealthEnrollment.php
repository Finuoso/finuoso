<?php

namespace App\Support;

use App\Enums\HealthCoverageTier;
use App\Models\HealthMember;
use App\Models\HealthPlan;

/**
 * One plan and the people on it, within a coverage choice. Separate plans
 * adjudicate separately — their own deductibles, maximums, premium and
 * accounts — which is why a choice's year is the sum of its enrollments'.
 */
final readonly class HealthEnrollment
{
    /** @param list<HealthMember> $members in display order */
    public function __construct(
        public HealthPlan $plan,
        public array $members,
        public HealthCoverageTier $tier,
    ) {}

    /** @param iterable<HealthMember> $members */
    public static function of(HealthPlan $plan, iterable $members): self
    {
        $members = collect($members)->values()->all();

        return new self($plan, $members, HealthCoverageTier::for($plan, $members));
    }

    /** @return list<int> */
    public function memberIds(): array
    {
        return array_map(fn (HealthMember $member) => $member->id, $this->members);
    }

    public function covers(int $memberId): bool
    {
        return in_array($memberId, $this->memberIds(), true);
    }

    public function hasHsa(): bool
    {
        return $this->plan->hsa_eligible && $this->plan->hasHsa();
    }

    /** "Alex and Kit: Acme PPO (self + children)". */
    public function describe(): string
    {
        $names = array_map(fn (HealthMember $member) => $member->name, $this->members);
        $who = count($names) <= 2 ? implode(' and ', $names) : implode(', ', array_slice($names, 0, -1)).' and '.end($names);

        return "{$who}: {$this->plan->name} (".mb_strtolower($this->tier->label()).')';
    }
}
