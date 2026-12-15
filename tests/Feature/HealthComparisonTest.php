<?php

namespace Tests\Feature;

use App\Enums\HealthMemberRole;
use App\Enums\HealthService;
use App\Enums\PayFrequency;
use App\Models\HealthCareNeed;
use App\Models\HealthComparison;
use App\Models\HealthCoverageAssignment;
use App\Models\HealthCoverageOption;
use App\Models\HealthMember;
use App\Models\HealthNeedPrice;
use App\Models\HealthPlan;
use App\Models\HealthScenario;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HealthComparisonTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->signIn();
    }

    public function test_a_blank_comparison_is_created_and_opened(): void
    {
        $response = $this->post('/health-comparisons', ['name' => '2027 Open Enrollment', 'plan_year' => now()->year + 1]);

        $comparison = HealthComparison::sole();
        $response->assertRedirect(route('health-insurance.index', $comparison));
        $this->assertSame($this->user->id, $comparison->user_id);
    }

    /** The rates are asked for on a blank comparison; blank is stored as unanswered, not 0%. */
    public function test_a_new_comparison_asks_for_the_tax_rates(): void
    {
        $this->post('/health-comparisons', ['name' => 'Unanswered', 'plan_year' => now()->year + 1]);
        $unanswered = HealthComparison::where('name', 'Unanswered')->sole();
        $this->assertNull($unanswered->federal_rate_pct);
        $this->assertNull($unanswered->state_rate_pct);
        $this->assertTrue($unanswered->taxRatesUnanswered());

        $this->post('/health-comparisons', [
            'name' => 'Answered', 'plan_year' => now()->year + 1, 'federal_rate_pct' => '22', 'state_rate_pct' => '0',
        ]);
        $answered = HealthComparison::where('name', 'Answered')->sole();
        $this->assertSame('22.00', $answered->federal_rate_pct);
        $this->assertSame('0.00', $answered->state_rate_pct);
        $this->assertFalse($answered->taxRatesUnanswered());

        $this->post('/health-comparisons', [
            'name' => 'Too high', 'plan_year' => now()->year + 1, 'federal_rate_pct' => 80,
        ])->assertSessionHasErrors('federal_rate_pct');

        $this->get('/health-insurance/comparisons')->assertOk()
            ->assertSee('id="healthComparisonFederal"', false)
            ->assertSee('id="healthComparisonState"', false);
    }

    public function test_names_are_unique_per_user_only(): void
    {
        HealthComparison::factory()->create(['name' => 'Taken']);
        HealthComparison::factory()->for($this->user)->create(['name' => 'Mine']);

        $this->post('/health-comparisons', ['name' => 'Taken', 'plan_year' => 2026])->assertSessionHasNoErrors();
        $this->post('/health-comparisons', ['name' => 'Mine', 'plan_year' => 2026])->assertSessionHasErrors('name');
    }

    public function test_a_copy_carries_everything_and_points_its_prices_at_its_own_plans(): void
    {
        $source = HealthComparison::factory()->for($this->user)->create([
            'name' => '2026', 'plan_year' => 2026, 'federal_rate_pct' => 24, 'state_rate_pct' => 4.63,
            'pay_periods' => PayFrequency::Biweekly, 'hsa_catch_up' => true,
            'hsa_allocation' => ['stocks' => 80, 'bonds' => 20, 'cash' => 0],
        ]);
        $plan = HealthPlan::factory()->create([
            'comparison_id' => $source->id, 'name' => 'PPO',
            'benefits' => ['specialist' => ['rule' => 'copay', 'copay' => 40, 'coinsurance_pct' => null]],
        ]);
        $member = HealthMember::factory()->create(['comparison_id' => $source->id, 'name' => 'Sam']);
        $need = HealthCareNeed::factory()->create(['member_id' => $member->id, 'name' => 'Allergist', 'medium_count' => 3]);
        HealthNeedPrice::factory()->create(['need_id' => $need->id, 'plan_id' => $plan->id, 'unit_cost' => 99]);
        HealthScenario::factory()->create(['member_id' => $member->id, 'name' => 'A broken arm', 'chance_pct' => 10]);

        $this->post('/health-comparisons', ['name' => '2027', 'plan_year' => 2027, 'copy_from' => $source->id])
            ->assertSessionHasNoErrors();

        $copy = HealthComparison::where('name', '2027')->sole();
        $copy->load(['plans', 'members.needs.prices']);

        $this->assertSame(2027, $copy->plan_year);
        $this->assertSame('4.63', $copy->state_rate_pct);
        $this->assertSame(PayFrequency::Biweekly, $copy->pay_periods);
        $this->assertTrue($copy->hsa_catch_up);
        $this->assertSame('80/20/0', $copy->hsaMix()->shorthand());
        $this->assertSame(40.0, $copy->plans->sole()->costShares()->for(HealthService::Specialist)->copay);
        $this->assertSame('Allergist', $copy->members->sole()->needs->sole()->name);
        $this->assertSame(3, $copy->members->sole()->needs->sole()->medium_count);

        $price = $copy->members->sole()->needs->sole()->prices->sole();
        $this->assertSame($copy->plans->sole()->id, $price->plan_id);
        $this->assertSame('99.00', $price->unit_cost);

        // The what-if comes along, on the copy's own Sam.
        $event = $copy->scenarios()->sole();
        $this->assertSame('A broken arm', $event->name);
        $this->assertSame($copy->members->sole()->id, $event->member_id);
        $this->assertSame('10.00', $event->chance_pct);
        $this->assertCount(2, $event->items);

        // The source is untouched.
        $this->assertSame(1, HealthNeedPrice::where('plan_id', $plan->id)->count());
    }

    public function test_a_copy_points_its_sponsors_and_coverage_options_at_its_own_people_and_plans(): void
    {
        $source = HealthComparison::factory()->for($this->user)->create();
        $alex = HealthMember::factory()->create(['comparison_id' => $source->id, 'name' => 'Alex']);
        $kit = HealthMember::factory()->create(['comparison_id' => $source->id, 'name' => 'Kit', 'role' => 'child']);
        $acme = HealthPlan::factory()->create(['comparison_id' => $source->id, 'name' => 'Acme', 'sponsor_member_id' => $alex->id]);
        $beta = HealthPlan::factory()->create(['comparison_id' => $source->id, 'name' => 'Beta']);
        $option = HealthCoverageOption::factory()->create(['comparison_id' => $source->id, 'name' => 'Split']);
        HealthCoverageAssignment::factory()->create(['option_id' => $option->id, 'member_id' => $alex->id, 'plan_id' => $acme->id]);
        HealthCoverageAssignment::factory()->create(['option_id' => $option->id, 'member_id' => $kit->id, 'plan_id' => $beta->id]);

        $this->post('/health-comparisons', ['name' => '2027', 'plan_year' => 2027, 'copy_from' => $source->id])
            ->assertSessionHasNoErrors();

        $copy = HealthComparison::where('name', '2027')->sole();
        $copy->load(['plans', 'members', 'coverageOptions.assignments']);
        $newAlex = $copy->members->firstWhere('name', 'Alex');
        $this->assertSame(HealthMemberRole::Child, $copy->members->firstWhere('name', 'Kit')->role);
        $this->assertSame($newAlex->id, $copy->plans->firstWhere('name', 'Acme')->sponsor_member_id);

        $assignments = $copy->coverageOptions->sole()->assignments->mapWithKeys(fn ($a) => [$a->member_id => $a->plan_id]);
        $this->assertEquals([
            $newAlex->id => $copy->plans->firstWhere('name', 'Acme')->id,
            $copy->members->firstWhere('name', 'Kit')->id => $copy->plans->firstWhere('name', 'Beta')->id,
        ], $assignments->all());
    }

    public function test_one_cannot_copy_another_users_comparison(): void
    {
        $theirs = HealthComparison::factory()->create();

        $this->post('/health-comparisons', ['name' => 'Mine', 'plan_year' => 2027, 'copy_from' => $theirs->id])
            ->assertSessionHasErrors('copy_from');
    }

    public function test_settings_save_rates_pay_frequency_and_flags(): void
    {
        $comparison = HealthComparison::factory()->for($this->user)->create(['fica_applies' => true]);

        $this->from("/health-insurance/{$comparison->id}")->put("/health-comparisons/{$comparison->id}/settings", [
            'plan_year' => 2026, 'federal_rate_pct' => '22%', 'state_rate_pct' => '5', 'pay_periods' => 26,
            'fica_applies' => '0', 'hsa_catch_up' => '1',
        ])->assertRedirect("/health-insurance/{$comparison->id}");

        $comparison->refresh();
        $this->assertSame('22.00', $comparison->federal_rate_pct);
        $this->assertSame(PayFrequency::Biweekly, $comparison->pay_periods);
        $this->assertFalse($comparison->fica_applies);
        $this->assertTrue($comparison->hsa_catch_up);
    }

    public function test_settings_store_how_the_hsa_is_invested(): void
    {
        $comparison = HealthComparison::factory()->for($this->user)->create();
        $settings = ['plan_year' => 2026, 'federal_rate_pct' => 22, 'state_rate_pct' => 0, 'pay_periods' => 24];

        $this->put("/health-comparisons/{$comparison->id}/settings", $settings + [
            'hsa_allocation' => ['stocks' => '70', 'bonds' => '30', 'cash' => ''],
        ])->assertSessionHasNoErrors();
        $this->assertSame('70/30/0', $comparison->refresh()->hsaMix()->shorthand());

        // A mix that does not add up is refused, and an untouched one is cash.
        $this->put("/health-comparisons/{$comparison->id}/settings", $settings + [
            'hsa_allocation' => ['stocks' => '70', 'bonds' => '20', 'cash' => ''],
        ])->assertSessionHasErrors('hsa_allocation');
        $this->put("/health-comparisons/{$comparison->id}/settings", $settings + [
            'hsa_allocation' => ['stocks' => '', 'bonds' => '', 'cash' => ''],
        ])->assertSessionHasNoErrors();
        $this->assertNull($comparison->refresh()->hsa_allocation);
    }

    public function test_settings_refuse_an_impossible_rate_or_frequency(): void
    {
        $comparison = HealthComparison::factory()->for($this->user)->create();

        $this->put("/health-comparisons/{$comparison->id}/settings", [
            'plan_year' => 2026, 'federal_rate_pct' => 90, 'state_rate_pct' => 0, 'pay_periods' => 13,
        ])->assertSessionHasErrors(['federal_rate_pct', 'pay_periods']);
    }

    public function test_removing_a_comparison_removes_everything_under_it(): void
    {
        $comparison = HealthComparison::factory()->for($this->user)->create();
        $plan = HealthPlan::factory()->create(['comparison_id' => $comparison->id]);
        $member = HealthMember::factory()->create(['comparison_id' => $comparison->id]);
        $need = HealthCareNeed::factory()->create(['member_id' => $member->id]);
        HealthNeedPrice::factory()->create(['need_id' => $need->id, 'plan_id' => $plan->id]);

        $this->delete("/health-comparisons/{$comparison->id}")->assertRedirect(route('health-insurance.comparisons.index'));

        foreach ([HealthComparison::class, HealthPlan::class, HealthMember::class, HealthCareNeed::class, HealthNeedPrice::class] as $model) {
            $this->assertSame(0, $model::count(), $model);
        }
    }

    public function test_another_users_comparison_cannot_be_changed(): void
    {
        $theirs = HealthComparison::factory()->create();

        $this->put("/health-comparisons/{$theirs->id}", ['name' => 'x', 'plan_year' => 2026])->assertNotFound();
        $this->delete("/health-comparisons/{$theirs->id}")->assertNotFound();
    }

    public function test_the_manage_screen_shows_each_comparisons_answer(): void
    {
        $comparison = HealthComparison::factory()->for($this->user)->create(['name' => 'Open Enrollment']);
        HealthPlan::factory()->create(['comparison_id' => $comparison->id, 'name' => 'Only plan']);

        $this->get('/health-insurance/comparisons')
            ->assertOk()
            ->assertSee('Open Enrollment')
            ->assertSee('Add another plan to compare.')
            ->assertSee('A copy of Open Enrollment');
    }
}
