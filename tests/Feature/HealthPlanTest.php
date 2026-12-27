<?php

namespace Tests\Feature;

use App\Enums\CostShareRule;
use App\Enums\FsaKind;
use App\Enums\HealthMemberRole;
use App\Enums\HealthPremiumPeriod;
use App\Enums\HealthService;
use App\Models\HealthCareNeed;
use App\Models\HealthComparison;
use App\Models\HealthMember;
use App\Models\HealthNeedPrice;
use App\Models\HealthPlan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HealthPlanTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private HealthComparison $comparison;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->signIn();
        $this->comparison = HealthComparison::factory()->for($this->user)->create();
    }

    private function payload(array $overrides = []): array
    {
        return $overrides + [
            'name' => 'Blue PPO', 'plan_type' => 'ppo', 'premium_per_period' => '$405.00', 'premium_pre_tax' => '1',
            'hsa_eligible' => '0', 'deductible_individual' => '500', 'deductible_family' => '1,000',
            'deductible_embedded' => '1', 'oop_max_individual' => '3500', 'oop_max_family' => '7000',
            'coinsurance_pct' => '20', 'fsa_kind' => 'none',
            'benefits' => [
                'specialist' => ['rule' => 'copay', 'copay' => '$40'],
                'imaging' => ['rule' => 'deductible_then_coinsurance', 'coinsurance_pct' => ''],
            ],
        ];
    }

    private function store(array $payload)
    {
        return $this->from("/health-insurance/{$this->comparison->id}/plans")
            ->post("/health-comparisons/{$this->comparison->id}/plans", $payload);
    }

    public function test_a_plan_is_stored_with_a_complete_normalized_benefits_table(): void
    {
        $this->store($this->payload())->assertRedirect("/health-insurance/{$this->comparison->id}/plans");

        $plan = HealthPlan::sole();
        $this->assertSame('405.00', $plan->premium_per_period);
        $this->assertTrue($plan->deductible_embedded);
        $this->assertSame(CostShareRule::Copay, $plan->costShares()->for(HealthService::Specialist)->rule);
        $this->assertSame(40.0, $plan->costShares()->for(HealthService::Specialist)->copay);
        $this->assertCount(count(HealthService::medical()), $plan->benefits);
    }

    public function test_the_premium_unit_is_stored_and_defaults_to_per_paycheck(): void
    {
        $this->store($this->payload());
        $this->assertSame(HealthPremiumPeriod::Paycheck, HealthPlan::sole()->premium_period);

        $this->store($this->payload(['name' => 'Monthly PPO', 'premium_period' => 'month']));
        $this->assertSame(HealthPremiumPeriod::Month, HealthPlan::query()->firstWhere('name', 'Monthly PPO')->premium_period);

        $this->store($this->payload(['name' => 'Yearly PPO', 'premium_period' => 'year']))->assertSessionHasErrors('premium_period');
    }

    public function test_the_figures_must_hang_together(): void
    {
        $this->store($this->payload(['deductible_family' => '100', 'oop_max_individual' => '200']))
            ->assertSessionHasErrors(['deductible_family', 'oop_max_individual']);
    }

    public function test_an_embedded_per_person_deductible_is_stored_between_the_other_two(): void
    {
        $this->store($this->payload(['deductible_embedded_individual' => '$750']));
        $this->assertSame('750.00', HealthPlan::sole()->deductible_embedded_individual);
        $this->assertSame(750.0, HealthPlan::sole()->embeddedDeductible());

        $this->store($this->payload(['name' => 'Low', 'deductible_embedded_individual' => '400']))
            ->assertSessionHasErrors('deductible_embedded_individual');
        $this->store($this->payload(['name' => 'High', 'deductible_embedded_individual' => '1200']))
            ->assertSessionHasErrors('deductible_embedded_individual');

        // An aggregate deductible keeps no per-person figure inside family coverage.
        $this->store($this->payload(['name' => 'Aggregate', 'deductible_embedded' => '0', 'deductible_embedded_individual' => '750']));
        $aggregate = HealthPlan::query()->firstWhere('name', 'Aggregate');
        $this->assertNull($aggregate->deductible_embedded_individual);
        $this->assertSame(500.0, $aggregate->embeddedDeductible());
    }

    public function test_a_copay_rule_needs_its_copay(): void
    {
        $this->store($this->payload(['benefits' => ['specialist' => ['rule' => 'copay', 'copay' => '']]]))
            ->assertSessionHasErrors('benefits.specialist.copay');
    }

    public function test_an_unknown_service_is_refused(): void
    {
        $this->store($this->payload(['benefits' => ['dental' => ['rule' => 'no_charge']]]))
            ->assertSessionHasErrors('benefits');
    }

    public function test_hsa_money_needs_an_hsa_eligible_plan(): void
    {
        $this->store($this->payload(['hsa_employee' => '1000']))->assertSessionHasErrors('hsa_employee');
        $this->store($this->payload(['hsa_employee' => '1000', 'hsa_eligible' => '1']))->assertSessionHasNoErrors();
    }

    public function test_a_healthcare_fsa_cannot_sit_beside_an_hsa_but_a_limited_one_can(): void
    {
        $hsa = ['hsa_eligible' => '1', 'hsa_employer' => '500', 'fsa_election' => '300'];

        $this->store($this->payload($hsa + ['fsa_kind' => 'general']))->assertSessionHasErrors('fsa_kind');
        $this->store($this->payload($hsa + ['fsa_kind' => 'limited']))->assertSessionHasNoErrors();
        $this->assertSame(FsaKind::Limited, HealthPlan::sole()->fsa_kind);
    }

    public function test_choosing_no_fsa_clears_its_amounts(): void
    {
        $this->store($this->payload(['fsa_kind' => 'none', 'fsa_election' => '500']));

        $this->assertSame('0.00', HealthPlan::sole()->fsa_election);
    }

    public function test_duplicating_a_plan_copies_its_negotiated_prices(): void
    {
        $plan = HealthPlan::factory()->create(['comparison_id' => $this->comparison->id, 'name' => 'PPO']);
        $member = HealthMember::factory()->create(['comparison_id' => $this->comparison->id]);
        $need = HealthCareNeed::factory()->create(['member_id' => $member->id]);
        HealthNeedPrice::factory()->create(['need_id' => $need->id, 'plan_id' => $plan->id, 'unit_cost' => 80]);

        $this->post("/health-plans/{$plan->id}/duplicate")->assertSessionHasNoErrors();
        $this->post("/health-plans/{$plan->id}/duplicate");

        $this->assertSame(['PPO', 'PPO (copy)', 'PPO (copy 2)'], $this->comparison->plans()->pluck('name')->all());
        $copy = HealthPlan::where('name', 'PPO (copy)')->sole();
        $this->assertSame('80.00', HealthNeedPrice::where('plan_id', $copy->id)->sole()->unit_cost);
    }

    public function test_another_users_plan_cannot_be_touched(): void
    {
        $theirs = HealthPlan::factory()->create();

        $this->put("/health-plans/{$theirs->id}", $this->payload())->assertNotFound();
        $this->post("/health-plans/{$theirs->id}/duplicate")->assertNotFound();
        $this->delete("/health-plans/{$theirs->id}")->assertNotFound();
        $this->post("/health-comparisons/{$theirs->comparison_id}/plans", $this->payload())->assertNotFound();
    }

    public function test_tier_premiums_and_a_sponsor_are_stored_and_a_blank_tier_stays_blank(): void
    {
        $alex = HealthMember::factory()->create(['comparison_id' => $this->comparison->id]);

        $this->store($this->payload([
            'sponsor_member_id' => (string) $alex->id, 'premium_family' => '$900', 'premium_employee_spouse' => '',
            'spousal_surcharge_per_period' => '50',
        ]))->assertSessionHasNoErrors();

        $plan = HealthPlan::sole();
        $this->assertSame($alex->id, $plan->sponsor_member_id);
        $this->assertSame('900.00', $plan->premium_family);
        $this->assertNull($plan->premium_employee_spouse);
        $this->assertSame('50.00', $plan->spousal_surcharge_per_period);
    }

    public function test_a_sponsor_from_another_comparison_is_refused(): void
    {
        $elsewhere = HealthMember::factory()->create([
            'comparison_id' => HealthComparison::factory()->for($this->user)->create()->id,
        ]);

        $this->store($this->payload(['sponsor_member_id' => (string) $elsewhere->id]))->assertSessionHasErrors('sponsor_member_id');
        $this->assertSame(0, HealthPlan::count());
    }

    public function test_a_typed_sponsor_name_adds_an_adult_and_offers_the_plan_through_them(): void
    {
        $this->store($this->payload(['new_sponsor_name' => '  Jordan ']))->assertSessionHasNoErrors();

        $member = HealthMember::sole();
        $this->assertSame('Jordan', $member->name);
        $this->assertSame(HealthMemberRole::Adult, $member->role);
        $this->assertSame($this->comparison->id, $member->comparison_id);
        $this->assertSame($member->id, HealthPlan::sole()->sponsor_member_id);
    }

    public function test_a_typed_sponsor_name_already_in_use_is_refused_and_adds_nobody(): void
    {
        HealthMember::factory()->create(['comparison_id' => $this->comparison->id, 'name' => 'Jordan']);

        $this->store($this->payload(['new_sponsor_name' => 'Jordan']))->assertSessionHasErrors('new_sponsor_name');
        $this->assertSame(1, HealthMember::count());
        $this->assertSame(0, HealthPlan::count());
    }

    public function test_the_readers_own_row_reads_as_your_employer(): void
    {
        $you = HealthMember::factory()->for($this->user)->create(['comparison_id' => $this->comparison->id, 'name' => 'You']);
        HealthPlan::factory()->for($this->user)->create(['comparison_id' => $this->comparison->id, 'sponsor_member_id' => $you->id]);

        $this->get("/health-insurance/{$this->comparison->id}/plans")->assertOk()
            ->assertSee('Your employer')->assertDontSee("You's");
        $this->get("/health-insurance/{$this->comparison->id}/care")->assertOk()
            ->assertSee('a <strong>Low</strong>, a <strong>Medium</strong> and a <strong>High</strong> year', false);
    }
}
