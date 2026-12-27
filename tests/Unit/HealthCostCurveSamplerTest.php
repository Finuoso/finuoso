<?php

namespace Tests\Unit;

use App\Enums\HealthService;
use App\Enums\HealthUsageLevel;
use App\Models\HealthMember;
use App\Models\HealthPlan;
use App\Services\HealthCostCurveSampler;
use App\Services\HealthPlanCostCalculator;
use App\Support\HealthCostCurve;
use App\Support\HealthCurveQuery;
use Tests\TestCase;
use Tests\Unit\Concerns\BuildsHealthModels;

/**
 * The break-even chart: every point is the calculator's own net figure for a
 * year holding one bill, so these cases are worked by hand from plan terms.
 */
class HealthCostCurveSamplerTest extends TestCase
{
    use BuildsHealthModels;

    private HealthPlanCostCalculator $calculator;

    private HealthCostCurveSampler $sampler;

    protected function setUp(): void
    {
        parent::setUp();
        $this->calculator = new HealthPlanCostCalculator;
        $this->sampler = new HealthCostCurveSampler($this->calculator);
    }

    /**
     * @param  list<HealthPlan>  $plans
     * @param  list<HealthMember>  $members  each with its needs set
     */
    private function sample(array $plans, array $members, array $attributes = [], ?HealthCurveQuery $query = null): ?HealthCostCurve
    {
        $comparison = $this->comparison($attributes);
        $comparison->setRelation('plans', collect($plans));
        $comparison->setRelation('members', collect($members));

        return $this->sampler->curve($comparison, $this->calculator->compare($comparison), $query ?? HealthCurveQuery::bill());
    }

    private function withNeeds(HealthMember $member, array $needs = []): HealthMember
    {
        return $member->setRelation('needs', collect($needs));
    }

    private function last(array $values): float
    {
        return $values[array_key_last($values)];
    }

    /** The plan's cost at one point on the axis, which the sampler always includes. */
    private function at(HealthCostCurve $curve, HealthPlan $plan, float $billed): float
    {
        $index = array_search($billed, $curve->xs, true);
        $this->assertNotFalse($index, "{$billed} is not a sampled point");

        return $curve->series[$plan->id][$index];
    }

    public function test_a_household_of_one_draws_the_deductible_the_coinsurance_and_the_cap(): void
    {
        $plan = $this->plan(); // $1,000 deductible, 20%, $3,000 maximum
        $curve = $this->sample([$plan], [$this->withNeeds($this->member())]);

        // The maximum is reached at 1,000 + 2,000 / 20% = $11,000 of care,
        // and that knee is a sampled point so the line's corner is exact.
        $this->assertSame(0.0, $this->at($curve, $plan, 0.0));
        $this->assertSame(3000.0, $this->at($curve, $plan, 11000.0));
        $this->assertSame(3000.0, $this->last($curve->series[$plan->id]));
        $this->assertGreaterThan(11000.0, $this->last($curve->xs));
    }

    public function test_the_start_of_the_axis_is_sampled_densely_enough_to_zoom_into(): void
    {
        $plan = $this->plan(); // $1,000 deductible, 20%, $3,000 maximum
        $curve = $this->sample([$plan], [$this->withNeeds($this->member())]);

        // The browser zooms to a reach and draws a log axis from these points
        // alone; the even samples put only four in the first tenth.
        $top = $this->last($curve->xs);
        $early = array_filter($curve->xs, fn (float $x) => $x > 0 && $x <= $top / 10);
        $this->assertGreaterThanOrEqual(15, count($early));

        // Still the calculator's own figures: the deductible's bend is a line
        // through the samples either side of it.
        $this->assertSame(0.0, $this->at($curve, $plan, 0.0));
        $this->assertSame(3000.0, $this->at($curve, $plan, 11000.0));
    }

    public function test_a_money_axis_offers_round_reaches_ending_on_its_top(): void
    {
        $plan = $this->plan();
        $curve = $this->sample([$plan], [$this->withNeeds($this->member())]);
        $top = $this->last($curve->xs);
        $reaches = $curve->reaches();

        $this->assertSame(1000.0, $reaches[0]);
        $this->assertSame($top, $this->last($reaches));
        $sorted = $reaches;
        sort($sorted);
        $this->assertSame($sorted, $reaches);
        $this->assertSame(array_values(array_unique($reaches)), $reaches);
        foreach (array_slice($reaches, 0, -1) as $stop) {
            $this->assertLessThan($top * 0.95, $stop);
        }
        $this->assertSame($reaches, $curve->toArray()['reaches']);
    }

    public function test_the_bill_is_charged_on_headline_terms_not_the_benefits_table(): void
    {
        // A $40 specialist copay would make the curve nearly flat; a bill with
        // no service waits for the deductible like any other.
        $plan = $this->plan(['benefits' => [HealthService::Specialist->value => ['rule' => 'copay', 'copay' => 40, 'coinsurance_pct' => null]]]);
        $curve = $this->sample([$plan], [$this->withNeeds($this->member())]);

        $this->assertSame(3000.0, $this->at($curve, $plan, 11000.0));
    }

    public function test_the_cheapest_plan_is_named_along_the_axis_to_the_dollar(): void
    {
        // A: $1,200 of premiums, 20% from the first dollar, capped at $2,000.
        // B: no premium, $3,000 deductible that is also its maximum.
        $a = $this->plan(['name' => 'PPO', 'premium_per_period' => 100, 'deductible_individual' => 0, 'oop_max_individual' => 2000]);
        $b = $this->plan(['name' => 'HDHP', 'deductible_individual' => 3000, 'oop_max_individual' => 3000, 'coinsurance_pct' => 0]);
        $curve = $this->sample([$a, $b], [$this->withNeeds($this->member())]);

        // B until B = 1,200 + 0.2B (B = 1,500); A until 1,200 + 0.2B = 3,000
        // (B = 9,000); B again once it has stopped at its maximum.
        $this->assertSame([
            ['plans' => [$b->id], 'from' => 0.0, 'to' => 1500.0],
            ['plans' => [$a->id], 'from' => 1500.0, 'to' => 9000.0],
            ['plans' => [$b->id], 'from' => 9000.0, 'to' => null],
        ], $curve->regions);
        $this->assertSame(
            'HDHP costs least up to $1,500 of billed care, then PPO from there to $9,000, then HDHP beyond that.',
            $curve->summary(),
        );
        $this->assertContains(1500.0, $curve->xs);
        $this->assertContains(9000.0, $curve->xs);
    }

    public function test_one_person_stops_at_their_own_maximum_and_the_family_at_its(): void
    {
        $plan = $this->plan(); // $3,000 a person, $6,000 a family, embedded
        $members = [$this->withNeeds($this->member(0, 'A')), $this->withNeeds($this->member(1, 'B'))];

        $this->assertSame(6000.0, $this->last($this->sample([$plan], $members)->series[$plan->id]));
        $this->assertSame(3000.0, $this->last($this->sample([$plan], $members, [], HealthCurveQuery::bill(memberId: $members[0]->id))->series[$plan->id]));
    }

    public function test_an_aggregate_deductible_falls_wholly_on_the_one_person(): void
    {
        $members = [$this->withNeeds($this->member(0, 'A')), $this->withNeeds($this->member(1, 'B'))];
        $embedded = $this->plan(['name' => 'Embedded']);
        $aggregate = $this->plan(['name' => 'Aggregate', 'deductible_embedded' => false]);
        $curve = $this->sample([$embedded, $aggregate], $members, [], HealthCurveQuery::bill(memberId: $members[0]->id));

        // $2,000 on one person: embedded, they meet their own $1,000 and pay
        // 20% of the rest; aggregate, the whole $2,000 family deductible.
        $index = collect($curve->xs)->search(fn (float $x) => $x >= 2000.0);
        $x = $curve->xs[$index];
        $this->assertSame(round(1000 + 0.2 * ($x - 1000), 2), $curve->series[$embedded->id][$index]);
        $this->assertSame(min($x, 2000 + 0.2 * ($x - 2000)), $curve->series[$aggregate->id][$index]);
        $this->assertGreaterThan($curve->series[$embedded->id][$index], $curve->series[$aggregate->id][$index]);
    }

    public function test_care_outside_the_plan_is_held_at_medium_on_every_point(): void
    {
        // $200 of dental a year: the plan with a limited-purpose FSA pays it
        // pre-tax, so at no billed care it costs $40 less than the one without.
        $member = $this->member();
        $this->withNeeds($member, [$this->need($member, 100, [0, 2, 5], ['service' => HealthService::Dental])]);
        $fsa = $this->plan(['name' => 'With FSA', 'fsa_kind' => 'limited', 'fsa_election' => 200]);
        $none = $this->plan(['name' => 'Without']);
        $curve = $this->sample([$fsa, $none], [$member], ['federal_rate_pct' => 20]);

        $this->assertSame(160.0, $curve->series[$fsa->id][0]);
        $this->assertSame(200.0, $curve->series[$none->id][0]);
    }

    public function test_the_dots_are_the_results_tables_own_figures(): void
    {
        $member = $this->member();
        $this->withNeeds($member, [
            $this->need($member, 500, [1, 2, 4]),
            $this->need($member, 100, [0, 1, 1], ['service' => HealthService::Vision]),
        ]);
        $plan = $this->plan();
        $comparison = $this->comparison();
        $comparison->setRelation('plans', collect([$plan]));
        $comparison->setRelation('members', collect([$member]));
        $result = $this->calculator->compare($comparison);

        $markers = $this->sampler->curve($comparison, $result, HealthCurveQuery::bill())->markers[$plan->id];

        // Placed at the covered care billed — the vision is outside the plan.
        $this->assertSame(['x' => 1000.0, 'y' => $result->estimate($plan->id, 'medium')->net()], $markers['medium']);
        $this->assertSame(2000.0, $markers['high']['x']);
    }

    public function test_the_dots_stay_off_one_persons_curve(): void
    {
        // They are the whole household's year; one person's curve is not.
        $members = [$this->withNeeds($this->member(0, 'A')), $this->withNeeds($this->member(1, 'B'))];

        $this->assertNotSame([], $this->sample([$this->plan()], $members)->markers);
        $this->assertSame([], $this->sample([$this->plan()], $members, [], HealthCurveQuery::bill(memberId: $members[0]->id))->markers);
        $this->assertSame([], $this->sample([$this->plan()], $members, [], HealthCurveQuery::bill(base: HealthUsageLevel::Medium))->markers);
    }

    public function test_nothing_is_drawn_without_plans_or_people(): void
    {
        $this->assertNull($this->sample([$this->plan()], []));
        $this->assertNull($this->sample([], [$this->withNeeds($this->member())]));
        // Nobody expects covered care, so there is no care of their own to walk.
        $this->assertNull($this->sample([$this->plan()], [$this->withNeeds($this->member())], [], HealthCurveQuery::care()));
        $this->assertNull($this->sample([$this->plan()], [$this->withNeeds($this->member())], [], HealthCurveQuery::need(999)));
    }

    public function test_your_own_care_puts_the_three_estimates_on_the_lines(): void
    {
        $member = $this->member();
        $this->withNeeds($member, [
            $this->need($member, 200, [1, 3, 6]),
            $this->need($member, 100, [0, 1, 2], ['service' => HealthService::Dental]),
        ]);
        $copay = $this->plan(['name' => 'Copay', 'premium_per_period' => 50,
            'benefits' => [HealthService::Specialist->value => ['rule' => 'copay', 'copay' => 40, 'coinsurance_pct' => null]]]);
        $deductible = $this->plan(['name' => 'Deductible']);
        $comparison = $this->comparison();
        $comparison->setRelation('plans', collect([$copay, $deductible]));
        $comparison->setRelation('members', collect([$member]));
        $result = $this->calculator->compare($comparison);

        $curve = $this->sampler->curve($comparison, $result, HealthCurveQuery::care());

        foreach ([$copay, $deductible] as $plan) {
            foreach (['low' => 200.0, 'medium' => 600.0, 'high' => 1200.0] as $level => $billed) {
                $dot = $curve->markers[$plan->id][$level];
                $this->assertSame($billed, $dot['x']);
                $this->assertSame($result->estimate($plan->id, $level)->net(), $dot['y'], "{$plan->name} {$level}");
                $this->assertSame($dot['y'], $this->at($curve, $plan, $billed));
            }
        }
        // Every visit is a real claim: the copay plan charges $40 a visit
        // where the spreadsheet's bill would have waited for its deductible.
        $this->assertSame(600.0 + 6 * 40 + 200, $this->at($curve, $copay, 1200.0));
        $this->assertSame(HealthCostCurve::MONEY, $curve->unit);
        $this->assertGreaterThan(1200.0, $this->last($curve->xs));
    }

    public function test_one_persons_care_walks_while_everyone_else_stays_at_medium(): void
    {
        $a = $this->member(0, 'Alex');
        $b = $this->member(1, 'Sam');
        $this->withNeeds($a, [$this->need($a, 300, [0, 1, 2])]);
        $this->withNeeds($b, [$this->need($b, 500, [1, 2, 4])]);
        $plan = $this->plan();
        $comparison = $this->comparison();
        $comparison->setRelation('plans', collect([$plan]));
        $comparison->setRelation('members', collect([$a, $b]));
        $result = $this->calculator->compare($comparison);

        $curve = $this->sampler->curve($comparison, $result, HealthCurveQuery::care($b->id));

        // The axis is the household's billed care, so the one dot is the
        // household's Medium year at the household's Medium bills: Alex's $300
        // and Sam's $1,000.
        $this->assertSame(['medium'], array_keys($curve->markers[$plan->id]));
        $this->assertSame(['x' => 1300.0, 'y' => $result->estimate($plan->id, 'medium')->net()], $curve->markers[$plan->id]['medium']);
        // At none of Sam's care, Alex's Medium year: $300 under the deductible,
        // and the axis starts there rather than at $0.
        $this->assertSame(300.0, $curve->xs[0]);
        $this->assertSame(300.0, $curve->series[$plan->id][0]);
        $this->assertSame('of billed care', $curve->noun);
        $this->assertSame("Everyone else at Medium, none of Sam's care", $curve->origin);
        // Sam's own three estimates, where they land on the household's axis.
        $this->assertSame([
            ['x' => 800.0, 'label' => 'Low'],
            ['x' => 1300.0, 'label' => 'Medium'],
            ['x' => 2300.0, 'label' => 'High'],
        ], $curve->marks);
        // No round reach stop inside the empty start of the axis.
        $this->assertGreaterThan(300.0 * 1.05, $curve->reaches()[0]);
    }

    public function test_a_persons_medium_dot_is_the_households(): void
    {
        // Two plans that price the same visits differently, so a dot in the
        // wrong place would show: a per-visit copay against a deductible.
        $a = $this->member(0, 'Alex');
        $b = $this->member(1, 'Sam');
        $this->withNeeds($a, [$this->need($a, 300, [0, 2, 5])]);
        $this->withNeeds($b, [
            $this->need($b, 500, [1, 2, 4]),
            $this->need($b, 100, [0, 1, 2], ['service' => HealthService::Dental]),
        ]);
        $copay = $this->plan(['name' => 'Copay', 'premium_per_period' => 50,
            'benefits' => [HealthService::Specialist->value => ['rule' => 'copay', 'copay' => 40, 'coinsurance_pct' => null]]]);
        $deductible = $this->plan(['name' => 'Deductible']);
        $comparison = $this->comparison();
        $comparison->setRelation('plans', collect([$copay, $deductible]));
        $comparison->setRelation('members', collect([$a, $b]));
        $result = $this->calculator->compare($comparison);

        $everyone = $this->sampler->curve($comparison, $result, HealthCurveQuery::care());
        foreach ([$a, $b] as $member) {
            $one = $this->sampler->curve($comparison, $result, HealthCurveQuery::care($member->id));
            foreach ([$copay, $deductible] as $plan) {
                $this->assertSame($everyone->markers[$plan->id]['medium'], $one->markers[$plan->id]['medium'], "{$member->name} on {$plan->name}");
            }
        }
    }

    public function test_each_view_says_what_runs_along_the_bottom_and_reads_its_marks_underneath(): void
    {
        $a = $this->member(0, 'Alex');
        $b = $this->member(1, 'Sam');
        $this->withNeeds($a, [$this->need($a, 300, [0, 1, 2])]);
        $therapy = $this->need($b, 500, [1, 2, 4], ['name' => 'Therapy']);
        $this->withNeeds($b, [$therapy]);
        $plan = $this->plan();
        $comparison = $this->comparison();
        $comparison->setRelation('plans', collect([$plan]));
        $comparison->setRelation('members', collect([$a, $b]));
        $result = $this->calculator->compare($comparison);

        $views = [
            'care' => HealthCurveQuery::care(),
            'person' => HealthCurveQuery::care($b->id),
            'bill' => HealthCurveQuery::bill(memberId: $b->id, base: HealthUsageLevel::Medium),
            'need' => HealthCurveQuery::need($therapy->id),
        ];
        foreach ($views as $view => $query) {
            $curve = $this->sampler->curve($comparison, $result, $query);
            // Above the chart: only what is held fixed. The axes carry their
            // own titles, so the intro never describes either.
            $this->assertStringNotContainsString('Along the bottom', $curve->intro, $view);
            $this->assertStringNotContainsString('Up the side', $curve->intro, $view);
            // Under it: only what the marks are.
            $this->assertStringStartsWith('Each line is one plan.', $curve->caption, $view);
            $this->assertSame($curve->intro, $curve->toArray()['intro']);
            // One plan, so one region and no dashed rule to explain.
            $this->assertStringNotContainsString('Dashed lines', $curve->caption, $view);
        }

        // The household's own care holds nothing fixed, so it says nothing.
        $this->assertSame('', $this->sampler->curve($comparison, $result, $views['care'])->intro);
        $person = $this->sampler->curve($comparison, $result, $views['person']);
        $this->assertSame('Everyone else is held at their Medium estimate.', $person->intro);
        $bill = $this->sampler->curve($comparison, $result, $views['bill']);
        $this->assertSame('Charged on each plan\'s deductible and coinsurance, all on Sam.', $bill->intro);
        $this->assertStringContainsString("It stops at Sam's own out-of-pocket maximum.", $bill->caption);
        $need = $this->sampler->curve($comparison, $result, $views['need']);
        $this->assertSame('All other care is held at Medium.', $need->intro);
    }

    public function test_a_caption_names_the_dashed_lines_only_when_the_cheapest_plan_changes(): void
    {
        // The worked crossover case above: a premium against a deductible.
        $cheap = $this->plan(['name' => 'HDHP', 'premium_per_period' => 0]);
        $rich = $this->plan(['name' => 'PPO', 'premium_per_period' => 50, 'deductible_individual' => 0, 'deductible_family' => 0,
            'oop_max_individual' => 500, 'oop_max_family' => 1000]);
        $crossing = $this->sample([$cheap, $rich], [$this->withNeeds($this->member())]);

        $this->assertGreaterThan(1, count($crossing->regions));
        $this->assertStringEndsWith('Dashed lines mark where the cheapest plan changes.', $crossing->caption);
    }

    public function test_an_extra_bill_can_be_charged_as_a_service(): void
    {
        // A $350 ER copay: the bill as an ER visit costs the copay however
        // large; on headline terms it waits for the $1,000 deductible.
        $plan = $this->plan(['benefits' => [HealthService::EmergencyRoom->value => ['rule' => 'copay', 'copay' => 350, 'coinsurance_pct' => null]]]);
        $members = [$this->withNeeds($this->member())];

        $er = $this->sample([$plan], $members, [], HealthCurveQuery::bill(HealthService::EmergencyRoom));
        $this->assertSame(350.0, $this->at($er, $plan, 350.0));
        $this->assertSame(350.0, $this->last($er->series[$plan->id]));
        $this->assertStringContainsString('Charged as an emergency-room visit', $er->intro);

        $generic = $this->sample([$plan], $members);
        $this->assertSame(3000.0, $this->last($generic->series[$plan->id]));
    }

    public function test_an_extra_bill_on_top_of_a_year_finds_the_deductible_already_met(): void
    {
        $member = $this->member();
        $this->withNeeds($member, [$this->need($member, 1000, [0, 1, 1])]);
        $plan = $this->plan(); // $1,000 deductible, then 20%

        $onTop = $this->sample([$plan], [$member], [], HealthCurveQuery::bill(base: HealthUsageLevel::Medium));
        $alone = $this->sample([$plan], [$member]);

        // The Medium year has spent the deductible, so the next $1,000 costs 20%.
        $this->assertSame(1000.0, $onTop->series[$plan->id][0]);
        $this->assertSame(1200.0, $this->at($onTop, $plan, 1000.0));
        $this->assertSame(1000.0, $this->at($alone, $plan, 1000.0));
        $this->assertSame('Your Medium year', $onTop->origin);
        $this->assertSame('of extra care', $onTop->noun);
    }

    public function test_one_needs_count_names_the_visit_the_answer_changes_on(): void
    {
        // PPO: $1,200 of premiums and a $20 copay a session. HDHP: no premium,
        // the full $150 until its $3,000 deductible, which is also its maximum.
        $member = $this->member();
        $therapy = $this->need($member, 150, [0, 10, 20], ['name' => 'Therapy', 'service' => HealthService::MentalOutpatient]);
        $this->withNeeds($member, [$therapy]);
        $ppo = $this->plan(['name' => 'PPO', 'premium_per_period' => 100,
            'benefits' => [HealthService::MentalOutpatient->value => ['rule' => 'copay', 'copay' => 20, 'coinsurance_pct' => null]]]);
        $hdhp = $this->plan(['name' => 'HDHP', 'deductible_individual' => 3000, 'oop_max_individual' => 3000, 'coinsurance_pct' => 0]);

        $curve = $this->sample([$ppo, $hdhp], [$member], [], HealthCurveQuery::need($therapy->id));

        // 150n < 1,200 + 20n until n = 10.
        $this->assertSame(range(0, 40), array_map('intval', $curve->xs));
        $this->assertSame([
            ['plans' => [$hdhp->id], 'from' => 0.0, 'to' => 10.0],
            ['plans' => [$ppo->id], 'from' => 10.0, 'to' => null],
        ], $curve->regions);
        $this->assertSame('HDHP costs least up to 9 sessions, then PPO from 10 sessions on.', $curve->summary());
        $this->assertSame(1400.0, $curve->series[$ppo->id][10]);
        $this->assertSame(['x' => 10.0, 'y' => 1400.0], $curve->markers[$ppo->id]['medium']);
        $this->assertSame(['Low', 'Medium', 'High'], array_column($curve->marks, 'label'));
        // A count axis has every whole count on it already, so no reach.
        $this->assertSame([], $curve->reaches());

        $therapy->low_count = 10;
        $shared = $this->sample([$ppo, $hdhp], [$member], [], HealthCurveQuery::need($therapy->id));
        $this->assertSame([['x' => 10.0, 'label' => 'Low/Medium'], ['x' => 20.0, 'label' => 'High']], $shared->marks);
    }

    public function test_the_overview_opens_on_your_care_when_there_is_some(): void
    {
        $member = $this->member();
        $comparison = $this->comparison();
        $comparison->setRelation('members', collect([$this->withNeeds($member)]));
        $this->assertSame(HealthCurveQuery::BILL, HealthCurveQuery::defaultFor($comparison)->driver);

        $this->withNeeds($member, [$this->need($member, 100, [0, 0, 1])]);
        $this->assertSame(HealthCurveQuery::CARE, HealthCurveQuery::defaultFor($comparison)->driver);
    }

    public function test_the_summary_names_a_tie_and_a_single_winner(): void
    {
        $names = [1 => 'Gold', 2 => 'Silver', 3 => 'Bronze'];

        $this->assertSame('Gold costs least however much care is billed.',
            HealthCostCurve::make('spread', [0.0], [], [['plans' => [1], 'from' => 0.0, 'to' => null]], [], $names)->summary());
        $this->assertSame('Gold and Silver (tied) cost least up to $2,500 of billed care, then Bronze beyond that.',
            HealthCostCurve::make('spread', [0.0], [], [
                ['plans' => [1, 2], 'from' => 0.0, 'to' => 2500.0],
                ['plans' => [3], 'from' => 2500.0, 'to' => null],
            ], [], $names)->summary());
    }

    public function test_a_curve_about_the_reader_says_your_and_yours(): void
    {
        $you = $this->member(0, 'You');
        $sam = $this->member(1, 'Sam');
        $this->withNeeds($you, [$this->need($you, 300, [0, 1, 2])]);
        $this->withNeeds($sam, [$this->need($sam, 500, [1, 2, 4])]);
        $comparison = $this->comparison();
        $comparison->setRelation('plans', collect([$this->plan()]));
        $comparison->setRelation('members', collect([$you, $sam]));

        $curve = $this->sampler->curve($comparison, $this->calculator->compare($comparison), HealthCurveQuery::care($you->id));

        $this->assertSame('Everyone else at Medium, none of your care', $curve->origin);
        $this->assertStringNotContainsString("You's", json_encode($curve, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR));
    }

    public function test_one_persons_care_stops_below_the_worst_case_and_the_caption_says_why(): void
    {
        $you = $this->withNeeds($a = $this->member(0, 'You'), [$this->need($a, 1000, [1, 2, 4])]);
        $partner = $this->withNeeds($this->member(1, 'Partner'));
        $plan = $this->plan();

        $curve = $this->sample([$plan], [$you, $partner], [], HealthCurveQuery::care());

        // $3,000 is one person's maximum; the table's worst case is the family's $6,000.
        $this->assertLessThanOrEqual(3000.0, $this->last($curve->series[$plan->id]));
        $this->assertSame([$plan->id => 6000.0], $curve->worst);
        $this->assertStringContainsString("one person's care stops at that person's maximum", $curve->caption);
        $this->assertSame([$plan->id => 6000.0], $curve->toArray()['worst']);
    }

    public function test_a_line_that_reaches_its_worst_case_needs_no_explaining(): void
    {
        $member = $this->member();
        $this->withNeeds($member, [$this->need($member, 1000, [1, 2, 4])]);
        $plan = $this->plan();

        $curve = $this->sample([$plan], [$member], [], HealthCurveQuery::care());

        $this->assertSame([$plan->id => 3000.0], $curve->worst);
        $this->assertStringContainsString('worst case from the table', $curve->caption);
        $this->assertStringNotContainsString('level off below', $curve->caption);
        // Only a care curve carries them: a bill is not the household's year.
        $this->assertSame([], $this->sample([$plan], [$member])->worst);
    }
}
