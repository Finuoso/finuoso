<?php

namespace App\Enums;

use App\Models\HealthMember;
use App\Models\HealthPlan;

/**
 * Which coverage level one plan is charged at, read from who is on it rather
 * than chosen — the "coverage tier is a count, not a setting" footing of the
 * adjudication rule, carried over to premiums. See the tier rule in
 * docs/health-insurance-rules.md.
 */
enum HealthCoverageTier: string
{
    case Employee = 'employee';
    case EmployeeSpouse = 'employee_spouse';
    case EmployeeChildren = 'employee_children';
    case Family = 'family';

    /**
     * The tier one plan covers these people at. The subscriber is the plan's
     * sponsor where it names one, else the first adult, else the first person;
     * every other adult is a spouse and every child a child.
     *
     * @param  iterable<HealthMember>  $members  in display order
     */
    public static function for(HealthPlan $plan, iterable $members): self
    {
        $members = collect($members)->values();
        $subscriber = self::subscriber($plan, $members);

        $spouses = $members->filter(fn (HealthMember $m) => $m->id !== $subscriber?->id && $m->role === HealthMemberRole::Adult)->count();
        $children = $members->filter(fn (HealthMember $m) => $m->id !== $subscriber?->id && $m->role === HealthMemberRole::Child)->count();

        return match (true) {
            $spouses === 0 && $children === 0 => self::Employee,
            $children === 0 => self::EmployeeSpouse,
            $spouses === 0 => self::EmployeeChildren,
            default => self::Family,
        };
    }

    /**
     * Whose coverage the others hang off: the sponsor when they are on the
     * plan, otherwise the first adult on it, otherwise its first person.
     *
     * @param  iterable<HealthMember>  $members
     */
    public static function subscriber(HealthPlan $plan, iterable $members): ?HealthMember
    {
        $members = collect($members)->values();

        return $members->firstWhere('id', $plan->sponsor_member_id)
            ?? $members->first(fn (HealthMember $m) => $m->role === HealthMemberRole::Adult)
            ?? $members->first();
    }

    public function label(): string
    {
        return match ($this) {
            self::Employee => 'Self only',
            self::EmployeeSpouse => 'Self + spouse',
            self::EmployeeChildren => 'Self + children',
            self::Family => 'Family',
        };
    }

    /**
     * The premium this tier costs under a plan, in the plan's own
     * premium_period. A blank tier reads the next one up — spouse or children
     * to family, family to the plan's one premium — so a plan entered with a
     * single figure charges it at every level, exactly as it did before tiers
     * existed.
     */
    public function premiumFor(HealthPlan $plan): float
    {
        $family = $plan->premium_family ?? $plan->premium_per_period;

        return (float) match ($this) {
            self::Employee => $plan->premium_per_period,
            self::EmployeeSpouse => $plan->premium_employee_spouse ?? $family,
            self::EmployeeChildren => $plan->premium_employee_children ?? $family,
            self::Family => $family,
        };
    }

    /** True when the plan covers an adult other than its subscriber — what a spousal surcharge is charged on. */
    public function coversSpouse(): bool
    {
        return $this === self::EmployeeSpouse || $this === self::Family;
    }
}
