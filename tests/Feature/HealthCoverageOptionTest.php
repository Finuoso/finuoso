<?php

namespace Tests\Feature;

use App\Enums\FsaKind;
use App\Models\HealthComparison;
use App\Models\HealthCoverageAssignment;
use App\Models\HealthCoverageOption;
use App\Models\HealthMember;
use App\Models\HealthPlan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HealthCoverageOptionTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private HealthComparison $comparison;

    private HealthMember $alex;

    private HealthMember $sam;

    private HealthPlan $acme;

    private HealthPlan $beta;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->signIn();
        $this->comparison = HealthComparison::factory()->for($this->user)->create();
        $this->alex = HealthMember::factory()->create(['comparison_id' => $this->comparison->id, 'name' => 'Alex', 'sort_order' => 0]);
        $this->sam = HealthMember::factory()->create(['comparison_id' => $this->comparison->id, 'name' => 'Sam', 'sort_order' => 1]);
        $this->acme = HealthPlan::factory()->create(['comparison_id' => $this->comparison->id, 'name' => 'Acme PPO', 'sponsor_member_id' => $this->alex->id]);
        $this->beta = HealthPlan::factory()->create(['comparison_id' => $this->comparison->id, 'name' => 'Beta PPO', 'sponsor_member_id' => $this->sam->id, 'sort_order' => 1]);
    }

    private function store(array $plans, string $name = 'Each on our own')
    {
        return $this->from("/health-insurance/{$this->comparison->id}/plans")
            ->post("/health-comparisons/{$this->comparison->id}/coverage-options", ['name' => $name, 'plans' => $plans]);
    }

    public function test_an_option_is_stored_with_a_plan_for_each_person(): void
    {
        $this->store([$this->alex->id => $this->acme->id, $this->sam->id => $this->beta->id])
            ->assertSessionHasNoErrors()
            ->assertRedirect("/health-insurance/{$this->comparison->id}/plans");

        $option = HealthCoverageOption::sole();
        $this->assertSame('Each on our own', $option->name);
        $this->assertEquals(
            [$this->alex->id => $this->acme->id, $this->sam->id => $this->beta->id],
            $option->assignments->mapWithKeys(fn ($a) => [$a->member_id => $a->plan_id])->all(),
        );
    }

    public function test_an_edit_replaces_every_assignment(): void
    {
        $this->store([$this->alex->id => $this->acme->id, $this->sam->id => $this->beta->id]);
        $option = HealthCoverageOption::sole();
        $kit = HealthMember::factory()->create(['comparison_id' => $this->comparison->id, 'name' => 'Kit', 'role' => 'child']);

        $this->put("/health-coverage-options/{$option->id}", ['name' => 'Kids with Sam', 'plans' => [
            $this->alex->id => $this->acme->id, $this->sam->id => $this->beta->id, $kit->id => $this->beta->id,
        ]])->assertSessionHasNoErrors();

        $this->assertSame('Kids with Sam', $option->fresh()->name);
        $this->assertSame(3, HealthCoverageAssignment::where('option_id', $option->id)->count());
    }

    public function test_someone_left_without_a_plan_is_refused_on_their_own_field(): void
    {
        $this->store([$this->alex->id => $this->acme->id])->assertSessionHasErrors("plans.{$this->sam->id}");
        $this->assertSame(0, HealthCoverageOption::count());
    }

    public function test_everyone_on_one_plan_is_refused_as_already_compared(): void
    {
        $this->store([$this->alex->id => $this->acme->id, $this->sam->id => $this->acme->id])->assertSessionHasErrors('plans');
        $this->assertSame(0, HealthCoverageOption::count());
    }

    public function test_an_employer_plan_without_its_employee_is_refused(): void
    {
        $this->store([$this->alex->id => $this->beta->id, $this->sam->id => $this->acme->id])
            ->assertSessionHasErrors(['plans' => "Acme PPO is offered through Alex's employer, so it can only cover others if Alex is on it too."]);
    }

    public function test_a_healthcare_fsa_beside_the_other_plans_hsa_is_refused(): void
    {
        $this->acme->update(['fsa_kind' => FsaKind::General, 'fsa_election' => 2000]);
        $this->beta->update(['hsa_eligible' => true, 'hsa_employee' => 3000]);

        $this->store([$this->alex->id => $this->acme->id, $this->sam->id => $this->beta->id])->assertSessionHasErrors('plans');
    }

    public function test_another_comparisons_plan_is_refused(): void
    {
        $elsewhere = HealthPlan::factory()->create(['comparison_id' => HealthComparison::factory()->for($this->user)->create()->id]);

        $this->store([$this->alex->id => $this->acme->id, $this->sam->id => $elsewhere->id])->assertSessionHasErrors("plans.{$this->sam->id}");
    }

    public function test_another_users_option_cannot_be_touched(): void
    {
        $theirs = HealthCoverageOption::factory()->create();

        $this->put("/health-coverage-options/{$theirs->id}", ['name' => 'Mine', 'plans' => []])->assertNotFound();
        $this->delete("/health-coverage-options/{$theirs->id}")->assertNotFound();
        $this->post("/health-comparisons/{$theirs->comparison_id}/coverage-options", ['name' => 'Mine', 'plans' => []])->assertNotFound();
    }

    public function test_the_overview_ranks_a_mix_beside_the_plans_and_the_plans_tab_lists_it(): void
    {
        $this->store([$this->alex->id => $this->acme->id, $this->sam->id => $this->beta->id]);

        $this->get("/health-insurance/{$this->comparison->id}")
            ->assertOk()
            ->assertSee('Each on our own')
            ->assertSee('Alex: Acme PPO (self only) · Sam: Beta PPO (self only)');

        $this->get("/health-insurance/{$this->comparison->id}/plans")
            ->assertOk()
            ->assertSee('Coverage options')
            ->assertSee('Alex: Acme PPO (self only)');
    }

    public function test_an_option_broken_by_a_later_change_is_listed_but_not_ranked(): void
    {
        $this->store([$this->alex->id => $this->acme->id, $this->sam->id => $this->beta->id]);
        HealthMember::factory()->create(['comparison_id' => $this->comparison->id, 'name' => 'Kit', 'role' => 'child']);

        $this->get("/health-insurance/{$this->comparison->id}")
            ->assertOk()
            ->assertSee('Not a valid mix')
            ->assertSee('Kit is not on any plan in this option.');
    }

    public function test_removing_an_option_removes_its_assignments(): void
    {
        $this->store([$this->alex->id => $this->acme->id, $this->sam->id => $this->beta->id]);
        $option = HealthCoverageOption::sole();

        $this->delete("/health-coverage-options/{$option->id}")->assertRedirect();
        $this->assertSame(0, HealthCoverageAssignment::count());
    }
}
