<?php

namespace Tests\Unit;

use App\Enums\HealthService;
use App\Models\HealthMember;
use App\Models\HealthScenario;
use App\Services\HealthPlanCostCalculator;
use App\Services\HealthScenarioRunner;
use App\Support\HealthScenarioOutcome;
use Tests\TestCase;
use Tests\Unit\Concerns\BuildsHealthModels;

/** What-if events on top of each year, worked by hand from plan terms. */
class HealthScenarioRunnerTest extends TestCase
{
    use BuildsHealthModels;

    private function event(HealthMember $member, array $items, string $name = 'Arm'): HealthScenario
    {
        return (new HealthScenario)->forceFill([
            'id' => 50, 'comparison_id' => 1, 'member_id' => $member->id, 'name' => $name, 'items' => $items, 'chance_pct' => null,
        ])->setRelation('member', $member);
    }

    private function outcome(array $plans, HealthMember $member, array $events): HealthScenarioOutcome
    {
        $comparison = $this->comparison();
        $comparison->setRelation('plans', collect($plans));
        $comparison->setRelation('members', collect([$member]));
        $comparison->setRelation('scenarios', collect($events));
        $calculator = new HealthPlanCostCalculator;

        return (new HealthScenarioRunner($calculator))->run($comparison, $calculator->compare($comparison));
    }

    public function test_an_event_finds_the_deductible_the_year_already_spent(): void
    {
        $member = $this->member();
        $member->setRelation('needs', collect([$this->need($member, 1000, [0, 1, 1])]));
        $deductible = $this->plan(['name' => 'Deductible']); // $1,000, then 20%, $3,000 maximum
        $copay = $this->plan(['name' => 'Copay', 'benefits' => [HealthService::EmergencyRoom->value => ['rule' => 'copay', 'copay' => 350, 'coinsurance_pct' => null]]]);
        $er = ['name' => 'ER', 'service' => 'emergency_room', 'unit_cost' => 2000, 'count' => 1];

        $outcome = $this->outcome([$deductible, $copay], $member, [$this->event($member, [$er])]);
        $levels = $outcome->events[0]['levels'];

        // A Low year spent nothing, so the ER visit meets the deductible and
        // then pays 20% of the rest; a Medium year already met it.
        $this->assertSame(1200.0, $levels['low'][$deductible->id]['extra']);
        $this->assertSame(400.0, $levels['medium'][$deductible->id]['extra']);
        $this->assertSame(1400.0, $levels['medium'][$deductible->id]['net']);
        $this->assertSame(350.0, $levels['medium'][$copay->id]['extra']);
        $this->assertSame(2000.0, $outcome->events[0]['billed']);

        // Cheapest is read on the whole year: 1,000 + 350 beats 1,000 + 400.
        $this->assertSame([$copay->id], $outcome->cheapest($outcome->events[0], 'medium'));
        $this->assertSame('Arm: Copay costs least, $350 more than your Medium year.', $outcome->sentence($outcome->events[0], 'medium'));
        $this->assertTrue($outcome->toArray()['events'][0]['levels']['medium']['cells'][$copay->id]['cheapest']);
    }

    public function test_an_event_stops_at_the_out_of_pocket_maximum(): void
    {
        $member = $this->member()->setRelation('needs', collect());
        $plan = $this->plan();

        $outcome = $this->outcome([$plan], $member, [$this->event($member, [
            ['name' => 'Surgery', 'service' => 'outpatient_surgery', 'unit_cost' => 25000, 'count' => 2],
        ], 'Surgery')]);

        $this->assertSame(3000.0, $outcome->events[0]['levels']['high'][$plan->id]['extra']);
        $this->assertSame(50000.0, $outcome->events[0]['billed']);
        // One plan: nothing to rank, so the sentence only says what it adds.
        $this->assertSame('Surgery: $3,000 more than your High year.', $outcome->sentence($outcome->events[0], 'high'));
        $this->assertFalse($outcome->toArray()['events'][0]['levels']['high']['cells'][$plan->id]['cheapest']);
    }

    public function test_an_events_needs_are_its_own_and_never_a_saved_needs(): void
    {
        $member = $this->member();
        $needs = $this->event($member, [
            ['name' => 'ER', 'service' => 'emergency_room', 'unit_cost' => 2000, 'count' => 1],
            ['name' => 'PT', 'service' => 'rehab_therapy', 'unit_cost' => 150, 'count' => 6],
        ])->needs();

        $this->assertSame([-5001, -5002], $needs->pluck('id')->all());
        $this->assertSame([6, 6, 6], [$needs[1]->low_count, $needs[1]->medium_count, $needs[1]->high_count]);
        $this->assertSame($member, $needs[0]->member);
        $this->assertSame(150.0, $needs[1]->unit_cost);
        $this->assertTrue($this->outcome([$this->plan()], $member->setRelation('needs', collect()), [])->isEmpty());
    }
}
