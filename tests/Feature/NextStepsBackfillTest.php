<?php

namespace Tests\Feature;

use App\Dashboard\WidgetRegistry;
use App\Models\DashboardWidget;
use App\Models\User;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The one-time backfill that puts Next Steps at the head of dashboards that were
 * already laid out before the widget existed.
 *
 * RefreshDatabase has already run every migration by the time a test body starts,
 * and it ran this one against an empty table — so each test here builds the "before"
 * state and re-runs the migration by hand. That is the only seam a data migration
 * offers, and it is worth taking: the ordering arithmetic below is the kind that is
 * silently wrong and only visible on a screenshot.
 */
class NextStepsBackfillTest extends TestCase
{
    use RefreshDatabase;

    private function migration(): Migration
    {
        return require database_path(
            'migrations/2026_08_12_000002_add_next_steps_widget_to_existing_dashboards.php'
        );
    }

    /** A dashboard as it stood before the widget existed. */
    private function existingDashboard(User $user, array $types): void
    {
        foreach ($types as $i => $type) {
            DashboardWidget::factory()->for($user)->create(['type' => $type, 'sort_order' => $i]);
        }
    }

    private function layout(User $user): array
    {
        return DashboardWidget::query()
            ->where('user_id', $user->id)
            ->orderBy('sort_order')->orderBy('id')
            ->pluck('type')->all();
    }

    public function test_it_puts_next_steps_first_on_an_existing_dashboard(): void
    {
        $user = User::factory()->create();
        $this->existingDashboard($user, ['budget-tracking', 'savings-goals', 'retirement-health']);

        $this->migration()->up();

        $this->assertSame(
            ['next-steps', 'budget-tracking', 'savings-goals', 'retirement-health'],
            $this->layout($user),
        );
    }

    /**
     * The shift is the whole trick. Inserting at sort_order 0 beside an existing 0
     * sorts the new row last, because the dashboard breaks ties on id and this row
     * has the newest one.
     */
    public function test_the_existing_widgets_are_shifted_rather_than_tied(): void
    {
        $user = User::factory()->create();
        $this->existingDashboard($user, ['budget-tracking', 'savings-goals']);

        $this->migration()->up();

        $orders = DashboardWidget::query()->where('user_id', $user->id)
            ->orderBy('sort_order')->pluck('sort_order', 'type')->all();

        $this->assertSame(['next-steps' => 0, 'budget-tracking' => 1, 'savings-goals' => 2], $orders);
    }

    public function test_a_user_who_has_never_opened_the_dashboard_is_left_alone(): void
    {
        $user = User::factory()->create();

        $this->migration()->up();

        // Nothing inserted — otherwise DashboardController's "no rows yet" gate
        // would close and the rest of DEFAULTS would never seed for them.
        $this->assertSame(0, DashboardWidget::query()->where('user_id', $user->id)->count());

        // Which is exactly what their first visit still relies on.
        $this->actingAs($user)->get('/dashboard')->assertOk();
        $this->assertSame(WidgetRegistry::DEFAULTS, $this->layout($user));
        $this->assertSame('next-steps', $this->layout($user)[0]);
    }

    public function test_it_does_not_duplicate_for_someone_who_already_has_the_widget(): void
    {
        $user = User::factory()->create();
        $this->existingDashboard($user, ['next-steps', 'budget-tracking']);

        $this->migration()->up();

        $this->assertSame(['next-steps', 'budget-tracking'], $this->layout($user));
        $this->assertSame(1, DashboardWidget::query()
            ->where('user_id', $user->id)->where('type', 'next-steps')->count());
    }

    public function test_running_it_twice_changes_nothing_the_second_time(): void
    {
        $user = User::factory()->create();
        $this->existingDashboard($user, ['budget-tracking', 'savings-goals']);

        $this->migration()->up();
        $after = $this->layout($user);
        $this->migration()->up();

        $this->assertSame($after, $this->layout($user));
    }

    public function test_each_dashboard_is_backfilled_independently(): void
    {
        $one = User::factory()->create();
        $two = User::factory()->create();
        $untouched = User::factory()->create();

        $this->existingDashboard($one, ['budget-tracking']);
        $this->existingDashboard($two, ['savings-goals', 'next-steps']);

        $this->migration()->up();

        $this->assertSame(['next-steps', 'budget-tracking'], $this->layout($one));
        $this->assertSame(['savings-goals', 'next-steps'], $this->layout($two), 'Already had it; left as they arranged it.');
        $this->assertSame([], $this->layout($untouched));
    }

    // --------------------------------------------- and then it is an ordinary widget

    /**
     * The point of doing this in a migration rather than in DashboardController:
     * once it has landed, removing it has to stick.
     */
    public function test_removing_it_afterwards_does_not_bring_it_back(): void
    {
        $user = User::factory()->create();
        $this->existingDashboard($user, ['budget-tracking', 'savings-goals']);
        $this->migration()->up();

        $widget = DashboardWidget::query()->where('user_id', $user->id)->where('type', 'next-steps')->sole();

        $this->actingAs($user)->deleteJson("/dashboard/widgets/{$widget->id}")->assertOk();

        $this->actingAs($user)->get('/dashboard')->assertOk();
        $this->assertSame(['budget-tracking', 'savings-goals'], $this->layout($user));
    }

    /** Moving it is just a reorder — nothing pins it to the front. */
    public function test_it_can_be_dragged_out_of_first_place(): void
    {
        $user = User::factory()->create();
        $this->existingDashboard($user, ['budget-tracking', 'savings-goals']);
        $this->migration()->up();

        $ids = DashboardWidget::query()->where('user_id', $user->id)
            ->orderBy('sort_order')->pluck('id', 'type');

        $this->actingAs($user)->putJson('/dashboard/widgets/order', [
            'ids' => [$ids['budget-tracking'], $ids['next-steps'], $ids['savings-goals']],
        ])->assertOk();

        $this->actingAs($user)->get('/dashboard')->assertOk();
        $this->assertSame(['budget-tracking', 'next-steps', 'savings-goals'], $this->layout($user));
    }
}
