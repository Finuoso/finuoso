<?php

namespace App\Support;

use App\Enums\FsaKind;
use App\Models\HealthComparison;
use App\Models\HealthCoverageAssignment;
use App\Models\HealthCoverageOption;
use App\Models\HealthMember;
use App\Models\HealthPlan;

/**
 * One way the household could enroll — what a comparison's results rank. Every
 * plan is one, "everyone on this plan", derived and never stored; each stored
 * coverage option is another, a mix such as "Alex on Acme, Sam and the kids on
 * Beta". See the coverage-option rule in docs/health-insurance-rules.md.
 *
 * **The id is an int either way**: a plan's choice takes the plan's id and a
 * stored option's takes its id negated — the what-if needs' negative-id
 * precedent — so every int-keyed grid, curve and simulation keeps its keys.
 *
 * A stored option can stop describing anything the household could actually
 * do: a person added since, a sponsor left off their own employer's plan, a
 * healthcare FSA added beside the other plan's HSA. It is still listed, with
 * its problems, and never ranked.
 */
final readonly class HealthCoverageChoice
{
    /**
     * @param  list<HealthEnrollment>  $enrollments  in plan order
     * @param  list<string>  $problems  why this choice is not one the household could make; empty when it is
     */
    private function __construct(
        public int $id,
        public string $name,
        public array $enrollments,
        public ?HealthPlan $plan,
        public array $problems,
        public ?string $note = null,
    ) {}

    /**
     * Every choice in a comparison, keyed by id: one per plan in plan order,
     * then the stored options in theirs. The one place that decides what the
     * results rank. $plans substitutes the plans to read (the charts pass
     * copies that read decimals as floats); the comparison's own by default.
     *
     * @param  iterable<HealthPlan>|null  $plans
     * @return array<int, self>
     */
    public static function forComparison(HealthComparison $comparison, ?iterable $plans = null): array
    {
        $plans = collect($plans ?? $comparison->plans)->keyBy('id');
        $members = $comparison->members->values();

        $choices = [];
        foreach ($plans as $plan) {
            $choices[$plan->id] = self::everyone($plan, $members);
        }

        $options = $comparison->relationLoaded('coverageOptions') ? $comparison->coverageOptions : collect();
        foreach ($options as $option) {
            $choice = self::fromOption($option, $plans->all(), $members->all());
            $choices[$choice->id] = $choice;
        }

        return $choices;
    }

    /**
     * Everyone on one plan — the choice each plan stands for.
     *
     * @param  iterable<HealthMember>  $members
     */
    public static function everyone(HealthPlan $plan, iterable $members): self
    {
        return new self($plan->id, $plan->name, [HealthEnrollment::of($plan, $members)], $plan, []);
    }

    /**
     * @param  array<int, HealthPlan>  $plans  keyed by id
     * @param  list<HealthMember>  $members
     */
    public static function fromOption(HealthCoverageOption $option, array $plans, array $members): self
    {
        $planOf = [];
        foreach ($option->assignments as $assignment) {
            /** @var HealthCoverageAssignment $assignment */
            $planOf[$assignment->member_id] = $assignment->plan_id;
        }

        $enrollments = [];
        foreach ($plans as $planId => $plan) {
            $on = array_values(array_filter($members, fn (HealthMember $member) => ($planOf[$member->id] ?? null) === $planId));
            if ($on !== []) {
                $enrollments[] = HealthEnrollment::of($plan, $on);
            }
        }

        return new self(-$option->id, $option->name, $enrollments, null, self::problems($enrollments, $members), $option->note);
    }

    /**
     * What makes a mix of plans impossible, in the reader's words. The same
     * three are refused when an option is saved (HealthCoverageOptionController);
     * here they catch an option that a later edit elsewhere broke.
     *
     * @param  list<HealthEnrollment>  $enrollments
     * @param  list<HealthMember>  $members
     * @return list<string>
     */
    public static function problems(array $enrollments, array $members): array
    {
        $problems = [];

        $covered = array_merge([], ...array_map(fn (HealthEnrollment $e) => $e->memberIds(), $enrollments));
        foreach ($members as $member) {
            if (! in_array($member->id, $covered, true)) {
                $problems[] = ($member->isYou() ? 'You are' : "{$member->name} is").' not on any plan in this option.';
            }
        }

        $byId = collect($members)->keyBy('id');
        foreach ($enrollments as $enrollment) {
            $sponsor = $enrollment->plan->sponsor_member_id;
            if ($sponsor !== null && ! $enrollment->covers($sponsor) && $byId->has($sponsor)) {
                $who = $byId[$sponsor];
                $problems[] = "{$enrollment->plan->name} is offered through {$who->possessive()} employer, so it can only cover others if "
                    .($who->isYou() ? 'you are' : "{$who->name} is").' on it too.';
            }
        }

        // A healthcare FSA pays a spouse's and children's costs as well as the
        // employee's, so it disqualifies anyone in the family from an HSA —
        // whichever plan they are on.
        foreach ($enrollments as $fsa) {
            if (($fsa->plan->fsa_kind ?? FsaKind::None) !== FsaKind::General || ! $fsa->plan->hasFsa()) {
                continue;
            }
            foreach ($enrollments as $hsa) {
                if ($hsa !== $fsa && $hsa->hasHsa()) {
                    $problems[] = "{$fsa->plan->name}'s healthcare FSA would pay the family's costs too, which rules out the HSA on {$hsa->plan->name}.";
                }
            }
        }

        return $problems;
    }

    /** True for "everyone on one plan"; false for a stored mix. */
    public function isWholeHousehold(): bool
    {
        return $this->plan !== null;
    }

    public function isValid(): bool
    {
        return $this->problems === [];
    }

    /** The stored option's id, or null for a plan's own choice. */
    public function optionId(): ?int
    {
        return $this->id < 0 ? -$this->id : null;
    }

    public function hasHsa(): bool
    {
        return collect($this->enrollments)->contains(fn (HealthEnrollment $e) => $e->hasHsa());
    }

    public function hasFsa(): bool
    {
        return collect($this->enrollments)->contains(fn (HealthEnrollment $e) => $e->plan->hasFsa());
    }

    public function carriesFsaOver(): bool
    {
        return collect($this->enrollments)->contains(fn (HealthEnrollment $e) => $e->plan->hasFsa() && (float) $e->plan->fsa_carryover > 0);
    }

    public function hasHra(): bool
    {
        return collect($this->enrollments)->contains(fn (HealthEnrollment $e) => (float) $e->plan->hra_amount > 0);
    }

    /** "Alex: Acme PPO (self only) · Sam and Kit: Beta HDHP (self + children)". */
    public function describe(): string
    {
        return implode(' · ', array_map(fn (HealthEnrollment $e) => $e->describe(), $this->enrollments));
    }
}
