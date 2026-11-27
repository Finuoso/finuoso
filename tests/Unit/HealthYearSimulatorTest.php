<?php

namespace Tests\Unit;

use App\Models\HealthCoverageAssignment;
use App\Models\HealthCoverageOption;
use App\Models\HealthScenario;
use App\Services\HealthPlanCostCalculator;
use App\Services\HealthYearSimulator;
use App\Support\HealthSimulationOutcome;
use Tests\TestCase;
use Tests\Unit\Concerns\BuildsHealthModels;

/**
 * The simulation: each person's year drawn between their own Low and High,
 * what-ifs joining at their chance, every plan costed on every draw.
 */
class HealthYearSimulatorTest extends TestCase
{
    use BuildsHealthModels;

    /** A plan that passes every billed dollar through: the year's cost is exactly its billed care. */
    private function passThrough(string $name = 'Plan')
    {
        return $this->plan(['name' => $name, 'deductible_individual' => 0, 'deductible_family' => 0, 'coinsurance_pct' => 100,
            'oop_max_individual' => 1000000, 'oop_max_family' => 1000000]);
    }

    private function simulate(array $plans, array $members, array $events = [], int $trials = 400, int $seed = 7): HealthSimulationOutcome
    {
        $comparison = $this->comparison();
        $comparison->setRelation('plans', collect($plans));
        $comparison->setRelation('members', collect($members));
        $comparison->setRelation('scenarios', collect($events));

        return (new HealthYearSimulator(new HealthPlanCostCalculator))->simulate($comparison, $trials, $seed);
    }

    public function test_the_three_counts_are_the_10th_50th_and_90th_percentiles(): void
    {
        $this->assertSame(2.0, HealthYearSimulator::countAt([2, 4, 8], 0.1));
        $this->assertSame(4.0, HealthYearSimulator::countAt([2, 4, 8], 0.5));
        $this->assertSame(8.0, HealthYearSimulator::countAt([2, 4, 8], 0.9));
        // Past both ends on the neighbouring slope, and never below none.
        $this->assertSame(1.5, HealthYearSimulator::countAt([2, 4, 8], 0.0));
        $this->assertSame(9.0, HealthYearSimulator::countAt([2, 4, 8], 1.0));
        $this->assertSame(0.0, HealthYearSimulator::countAt([0, 0, 4], 0.05));
    }

    public function test_a_mix_of_plans_is_simulated_on_the_same_draws_as_the_plans(): void
    {
        $alex = $this->member(0, 'Alex');
        $sam = $this->member(1, 'Sam');
        $alex->setRelation('needs', collect([$this->need($alex, 100, [1, 4, 12])]));
        $sam->setRelation('needs', collect([$this->need($sam, 50, [0, 2, 6])]));
        $a = $this->passThrough('A');
        $b = $this->passThrough('B');
        $option = (new HealthCoverageOption)->forceFill(['id' => 9, 'name' => 'Split']);
        $option->setRelation('assignments', collect([
            (new HealthCoverageAssignment)->forceFill(['member_id' => $alex->id, 'plan_id' => $a->id]),
            (new HealthCoverageAssignment)->forceFill(['member_id' => $sam->id, 'plan_id' => $b->id]),
        ]));
        $comparison = $this->comparison();
        $comparison->setRelation('plans', collect([$a, $b]));
        $comparison->setRelation('members', collect([$alex, $sam]));
        $comparison->setRelation('scenarios', collect());
        $comparison->setRelation('coverageOptions', collect([$option]));

        $outcome = (new HealthYearSimulator(new HealthPlanCostCalculator))->simulate($comparison, 300, 7);

        // Every dollar passes through each plan, so all three are the same
        // year on the same draws, to the cent.
        $this->assertSame('Split', $outcome->planNames[-9]);
        $this->assertSame($outcome->plans[$a->id]['mean'], $outcome->plans[-9]['mean']);
        $this->assertSame($outcome->plans[$a->id]['p90'], $outcome->plans[-9]['p90']);
    }

    public function test_the_same_seed_gets_the_same_answer(): void
    {
        $member = $this->member();
        $member->setRelation('needs', collect([$this->need($member, 100, [1, 4, 12])]));
        $plan = $this->passThrough();

        $this->assertEquals($this->simulate([$plan], [$member]), $this->simulate([$plan], [$member]));
        $this->assertNotEquals($this->simulate([$plan], [$member])->plans, $this->simulate([$plan], [$member], seed: 8)->plans);
    }

    public function test_one_count_at_every_level_has_no_spread_and_ties_split_the_wins(): void
    {
        $member = $this->member();
        $member->setRelation('needs', collect([$this->need($member, 250, 4)]));
        $a = $this->passThrough('A');
        $b = $this->passThrough('B');

        $outcome = $this->simulate([$a, $b], [$member]);

        foreach (['p10', 'p25', 'p50', 'p75', 'p90', 'mean'] as $figure) {
            $this->assertSame(1000.0, $outcome->plans[$a->id][$figure]);
        }
        $this->assertSame(0.5, $outcome->plans[$a->id]['wins']);
        $this->assertSame(1.0, $outcome->plans[$a->id]['wins'] + $outcome->plans[$b->id]['wins']);
    }

    public function test_a_certain_event_joins_every_year_and_one_without_a_chance_none(): void
    {
        $member = $this->member()->setRelation('needs', collect());
        $event = fn (?float $chance, int $id) => (new HealthScenario)->forceFill([
            'id' => $id, 'member_id' => $member->id, 'name' => "E{$id}", 'chance_pct' => $chance,
            'items' => [['name' => 'ER', 'service' => 'emergency_room', 'unit_cost' => 500, 'count' => 1]],
        ])->setRelation('member', $member);
        $plan = $this->passThrough();

        $certain = $this->simulate([$plan], [$member], [$event(100, 1), $event(null, 2)]);
        $this->assertSame(1, $certain->events);
        $this->assertSame(1.0, $certain->eventShare);
        $this->assertSame(500.0, $certain->plans[$plan->id]['p10']);

        $never = $this->simulate([$plan], [$member], [$event(0, 3)]);
        $this->assertSame(0, $never->events);
        $this->assertSame(0.0, $never->plans[$plan->id]['p90']);
    }

    public function test_one_persons_needs_move_together_and_two_peoples_do_not(): void
    {
        // The same care either on one person, whose bad year is bad for all
        // of it, or split over two people whose years are independent: the
        // one-person years spread wider.
        $alex = $this->member(0, 'Alex');
        $alex->setRelation('needs', collect([$this->need($alex, 100, [0, 5, 10]), $this->need($alex, 100, [0, 5, 10])]));
        $together = $this->simulate([$this->passThrough()], [$alex], trials: 1000);

        $sam = $this->member(0, 'Sam');
        $kim = $this->member(1, 'Kim');
        $sam->setRelation('needs', collect([$this->need($sam, 100, [0, 5, 10])]));
        $kim->setRelation('needs', collect([$this->need($kim, 100, [0, 5, 10])]));
        $apart = $this->simulate([$this->passThrough()], [$sam, $kim], trials: 1000);

        $spread = fn (HealthSimulationOutcome $o) => $o->plans[array_key_first($o->plans)]['p90'] - $o->plans[array_key_first($o->plans)]['p10'];
        $this->assertGreaterThan($spread($apart) * 1.2, $spread($together));
        // Both centre on the Medium year: ten visits at $100.
        $this->assertEqualsWithDelta(1000.0, $together->plans[array_key_first($together->plans)]['p50'], 100.0);
    }

    public function test_the_summary_names_the_usual_winner_against_the_next_best(): void
    {
        $outcome = HealthSimulationOutcome::make([
            1 => ['p10' => 3000, 'p25' => 3200, 'p50' => 3500, 'p75' => 4500, 'p90' => 5000, 'mean' => 3800, 'wins' => 0.64],
            2 => ['p10' => 4000, 'p25' => 4100, 'p50' => 4200, 'p75' => 4300, 'p90' => 4400, 'mean' => 4220, 'wins' => 0.36],
        ], [1 => 'HDHP', 2 => 'PPO'], 1000, 0, 0.0);

        $this->assertSame(
            'Across 1,000 simulated years HDHP costs least in 64% of them. On average it costs $420 less than PPO; in a bad year (1 in 10) $600 more.',
            $outcome->summary(),
        );
        $this->assertEquals($outcome, HealthSimulationOutcome::fromArray($outcome->toArray()));
        $this->assertNull(HealthSimulationOutcome::fromArray(['plans' => []]));
    }
}
