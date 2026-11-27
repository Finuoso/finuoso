<?php

namespace Tests\Feature;

use App\Models\HealthComparison;
use App\Models\HealthMember;
use App\Models\HealthPlan;
use App\Models\HealthScenario;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** What-if events: written whole from the Care tab's modal, one person's each. */
class HealthScenarioTest extends TestCase
{
    use RefreshDatabase;

    private HealthComparison $comparison;

    private HealthMember $member;

    protected function setUp(): void
    {
        parent::setUp();
        $user = $this->signIn();
        $this->comparison = HealthComparison::factory()->for($user)->create();
        $this->member = HealthMember::factory()->create(['comparison_id' => $this->comparison->id, 'name' => 'Sam']);
        HealthPlan::factory()->create(['comparison_id' => $this->comparison->id]);
    }

    /**
     * Strict on every value and type, but not on key order within an item: a
     * MySQL JSON column normalizes its object keys (by length, then name), so
     * `count` comes back before `service`. SQLite stores the text as written,
     * which is how a plain assertSame passed locally and failed only in CI's
     * MySQL leg. Every reader takes an item's fields by name (lines()).
     */
    private function assertSameItems(array $expected, ?array $actual): void
    {
        $byKey = fn (array $items) => array_map(function (array $item) {
            ksort($item);

            return $item;
        }, $items);

        $this->assertSame($byKey($expected), $byKey($actual ?? []));
    }

    private function payload(array $overrides = []): array
    {
        return $overrides + [
            'member_id' => $this->member->id,
            'name' => 'A broken arm',
            'chance_pct' => '12.5',
            'items' => [
                3 => ['name' => 'Emergency room', 'service' => 'emergency_room', 'unit_cost' => '$2,400', 'count' => '1'],
                7 => ['name' => 'Physical therapy', 'service' => 'rehab_therapy', 'unit_cost' => '140', 'count' => '6'],
            ],
        ];
    }

    public function test_an_event_is_saved_whole_and_listed_on_the_care_tab(): void
    {
        $this->post(route('health-insurance.scenarios.store', $this->comparison), $this->payload())
            ->assertSessionHasNoErrors();

        $event = HealthScenario::sole();
        $this->assertSame('12.50', $event->chance_pct);
        $this->assertSameItems([
            ['name' => 'Emergency room', 'service' => 'emergency_room', 'unit_cost' => 2400, 'count' => 1],
            ['name' => 'Physical therapy', 'service' => 'rehab_therapy', 'unit_cost' => 140, 'count' => 6],
        ], $event->items);
        $this->assertSame(3240.0, $event->billed());

        $this->get("/health-insurance/{$this->comparison->id}/care")->assertOk()
            ->assertSee('What if something happens?')
            ->assertSee('A broken arm')
            ->assertSee('1 × Emergency room, 6 × Physical therapy')
            ->assertSee('$3,240.00')
            ->assertSee('12.5%')
            ->assertSee('id="healthScenarioForm"', false);
    }

    public function test_an_edit_replaces_the_items_and_a_blank_chance_is_none(): void
    {
        $event = HealthScenario::factory()->create(['member_id' => $this->member->id, 'chance_pct' => 20]);

        $this->put(route('health-insurance.scenarios.update', $event), $this->payload([
            'name' => 'Arm', 'chance_pct' => '',
            'items' => [['name' => 'Cast', 'service' => 'specialist', 'unit_cost' => '300', 'count' => '2']],
        ]))->assertSessionHasNoErrors();

        $event->refresh();
        $this->assertSame('Arm', $event->name);
        $this->assertNull($event->chance_pct);
        $this->assertSameItems([['name' => 'Cast', 'service' => 'specialist', 'unit_cost' => 300, 'count' => 2]], $event->items);

        $this->delete(route('health-insurance.scenarios.destroy', $event))->assertSessionHasNoErrors();
        $this->assertSame(0, HealthScenario::count());
    }

    public function test_what_an_event_refuses(): void
    {
        $url = route('health-insurance.scenarios.store', $this->comparison);
        $other = HealthComparison::factory()->for(auth()->user())->create(['name' => 'Other']);
        $stranger = HealthMember::factory()->create(['comparison_id' => $other->id]);

        $this->post($url, $this->payload(['items' => []]))->assertSessionHasErrors('items');
        $this->post($url, $this->payload(['items' => [['name' => 'ER', 'service' => 'emergency_room', 'unit_cost' => '', 'count' => 1]]]))
            ->assertSessionHasErrors(['items.0.unit_cost' => 'Enter what this is billed at.']);
        $this->post($url, $this->payload(['items' => [['name' => 'ER', 'service' => 'teleportation', 'unit_cost' => 5, 'count' => 0]]]))
            ->assertSessionHasErrors(['items.0.service', 'items.0.count']);
        $this->post($url, $this->payload(['chance_pct' => '120']))->assertSessionHasErrors('chance_pct');
        $this->post($url, $this->payload(['member_id' => $stranger->id]))->assertSessionHasErrors('member_id');

        $this->post($url, $this->payload())->assertSessionHasNoErrors();
        $this->post($url, $this->payload())->assertSessionHasErrors(['name' => 'This comparison already has a what-if by that name.']);
        $this->assertSame(1, HealthScenario::count());
    }

    public function test_another_users_event_is_not_found_and_a_person_takes_theirs_along(): void
    {
        $theirs = HealthScenario::factory()->for(User::factory())->create();
        $this->put(route('health-insurance.scenarios.update', $theirs), $this->payload())->assertNotFound();
        $this->delete(route('health-insurance.scenarios.destroy', $theirs))->assertNotFound();
        $theirComparison = HealthComparison::factory()->create();
        $this->post(route('health-insurance.scenarios.store', $theirComparison), $this->payload())->assertNotFound();

        HealthScenario::factory()->create(['member_id' => $this->member->id]);
        $this->member->delete();
        $this->assertSame(1, HealthScenario::count()); // only theirs is left
    }
}
