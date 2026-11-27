<?php

namespace Tests\Feature;

use App\Enums\HealthMemberRole;
use App\Models\HealthCareNeed;
use App\Models\HealthComparison;
use App\Models\HealthMember;
use App\Models\HealthNeedPrice;
use App\Models\HealthPlan;
use App\Models\User;
use App\Services\HealthPlanCostCalculator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HealthCareTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private HealthComparison $comparison;

    private HealthMember $member;

    private HealthPlan $plan;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->signIn();
        $this->comparison = HealthComparison::factory()->for($this->user)->create();
        $this->member = HealthMember::factory()->create(['comparison_id' => $this->comparison->id, 'name' => 'Sam']);
        $this->plan = HealthPlan::factory()->create(['comparison_id' => $this->comparison->id]);
    }

    private function needPayload(array $overrides = []): array
    {
        return $overrides + [
            'member_id' => $this->member->id, 'name' => 'Allergist', 'service' => 'specialist',
            'unit_cost' => '$215', 'low_count' => 0, 'medium_count' => 2, 'high_count' => 4,
        ];
    }

    public function test_people_are_added_renamed_and_removed_with_their_care(): void
    {
        $this->post("/health-comparisons/{$this->comparison->id}/members", ['name' => 'Robin'])->assertSessionHasNoErrors();
        $this->post("/health-comparisons/{$this->comparison->id}/members", ['name' => 'Robin'])->assertSessionHasErrors('name');

        $robin = HealthMember::where('name', 'Robin')->sole();
        $this->put("/health-members/{$robin->id}", ['name' => 'Rob'])->assertSessionHasNoErrors();
        HealthCareNeed::factory()->create(['member_id' => $robin->id]);

        $this->delete("/health-members/{$robin->id}");
        $this->assertSame(0, HealthCareNeed::where('member_id', $robin->id)->count());
    }

    public function test_a_person_is_an_adult_unless_said_to_be_a_child(): void
    {
        $this->post("/health-comparisons/{$this->comparison->id}/members", ['name' => 'Robin'])->assertSessionHasNoErrors();
        $this->post("/health-comparisons/{$this->comparison->id}/members", ['name' => 'Kit', 'role' => 'child'])->assertSessionHasNoErrors();
        $this->post("/health-comparisons/{$this->comparison->id}/members", ['name' => 'Lee', 'role' => 'pet'])->assertSessionHasErrors('role');

        $this->assertSame(HealthMemberRole::Adult, HealthMember::where('name', 'Robin')->sole()->role);
        $this->assertSame(HealthMemberRole::Child, HealthMember::where('name', 'Kit')->sole()->role);
    }

    public function test_a_need_is_stored_with_its_plan_prices(): void
    {
        $other = HealthPlan::factory()->create(['comparison_id' => $this->comparison->id]);

        $this->post("/health-comparisons/{$this->comparison->id}/needs", $this->needPayload([
            'prices' => [$this->plan->id => '180', $other->id => ''],
        ]))->assertSessionHasNoErrors();

        $need = HealthCareNeed::sole();
        $this->assertSame('215.00', $need->unit_cost);
        $this->assertSame([$this->plan->id], $need->prices()->pluck('plan_id')->all());

        // Blanking a price removes the override.
        $this->put("/health-care-needs/{$need->id}", $this->needPayload(['prices' => [$this->plan->id => '']]))
            ->assertSessionHasNoErrors();
        $this->assertSame(0, HealthNeedPrice::count());
    }

    public function test_a_need_cannot_name_someone_or_a_plan_from_another_comparison(): void
    {
        $elsewhere = HealthComparison::factory()->for($this->user)->create();
        $stranger = HealthMember::factory()->create(['comparison_id' => $elsewhere->id]);
        $foreignPlan = HealthPlan::factory()->create(['comparison_id' => $elsewhere->id]);

        $this->post("/health-comparisons/{$this->comparison->id}/needs", $this->needPayload(['member_id' => $stranger->id]))
            ->assertSessionHasErrors('member_id');
        $this->post("/health-comparisons/{$this->comparison->id}/needs", $this->needPayload(['prices' => [$foreignPlan->id => '10']]))
            ->assertSessionHasErrors('prices');
        $this->assertSame(0, HealthCareNeed::count());
    }

    public function test_a_count_saves_and_answers_with_the_recomputed_comparison(): void
    {
        $need = HealthCareNeed::factory()->create(['member_id' => $this->member->id, 'unit_cost' => 300, 'medium_count' => 1]);

        $response = $this->putJson("/health-care-needs/{$need->id}/counts", ['medium_count' => 3])->assertOk();

        $this->assertSame(3, $need->fresh()->medium_count);
        $this->comparison->load(['plans', 'members.needs.prices']);
        $expected = app(HealthPlanCostCalculator::class)->compare($this->comparison)->toArray();
        // Through JSON, as the browser gets it: the per-person maps are objects.
        $this->assertEquals(json_decode(json_encode($expected), true), $response->json('results'));
        $this->assertSame(3, $response->json('need.medium_count'));
    }

    public function test_a_count_must_be_a_whole_number(): void
    {
        $need = HealthCareNeed::factory()->create(['member_id' => $this->member->id]);

        $this->putJson("/health-care-needs/{$need->id}/counts", ['high_count' => 2.5])->assertStatus(422);
        $this->putJson("/health-care-needs/{$need->id}/counts", ['high_count' => -1])->assertStatus(422);
    }

    public function test_another_users_need_cannot_be_touched(): void
    {
        $theirs = HealthCareNeed::factory()->create();

        $this->putJson("/health-care-needs/{$theirs->id}/counts", ['low_count' => 1])->assertNotFound();
        $this->delete("/health-care-needs/{$theirs->id}")->assertNotFound();
        $this->delete("/health-members/{$theirs->member_id}")->assertNotFound();
    }
}
