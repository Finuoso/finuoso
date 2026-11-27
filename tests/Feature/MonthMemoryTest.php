<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\TrackingEntry;
use App\Models\User;
use App\Support\MonthParam;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * YearMemoryTest's rules, applied to the worksheet's single-month mode. The
 * navbar links to /tracking with no month, so MonthParam::resolve() remembers the
 * last month explicitly asked for rather than snapping back to today.
 *
 * Unlike the year this is deliberately *not* shared with other pages — only the
 * worksheet has months.
 */
class MonthMemoryTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Category $category;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->signIn();
        $this->category = Category::factory()->for($this->user)->create(['name' => 'Groceries']);
        $this->putJson('/settings/view-preference', ['key' => 'tracking.month_mode', 'value' => true])
            ->assertOk();
    }

    public function test_an_explicit_month_is_remembered_for_a_bare_visit(): void
    {
        $this->get('/tracking/2026?month=3')->assertOk()->assertSee('March');

        $this->get('/tracking/2026')->assertOk()->assertSee('March');
    }

    public function test_a_fresh_session_opens_on_the_current_month(): void
    {
        $this->get('/tracking/2026')->assertOk()->assertSee(MonthParam::label((int) now()->month));
    }

    public function test_an_out_of_range_month_remembers_the_clamped_value(): void
    {
        $this->get('/tracking/2026?month=99')->assertOk();

        $this->get('/tracking/2026')->assertOk()->assertSee(MonthParam::label((int) now()->month));
    }

    /**
     * The half that stops a bare visit pinning the session: had the null path
     * persisted its own fallback, the first visit of a month would freeze the
     * worksheet there and a user who never touched the picker would stop
     * following the calendar.
     */
    public function test_a_bare_visit_does_not_write_the_memory(): void
    {
        $this->get('/tracking/2026')->assertOk();

        $this->assertNull(session(MonthParam::SESSION_KEY));
    }

    /** Saving a cell must never move the month the page opens on. */
    public function test_a_cell_save_does_not_move_the_remembered_month(): void
    {
        $this->get('/tracking/2026?month=3')->assertOk();

        $this->putJson("/tracking/2026/{$this->category->id}/11", ['amount' => 42])->assertOk();

        $this->get('/tracking/2026')->assertOk()->assertSee('March');
        $this->assertSame(3, session(MonthParam::SESSION_KEY));
    }

    /** The month is the worksheet's alone — it must not disturb the shared year. */
    public function test_switching_month_keeps_the_remembered_year(): void
    {
        $this->get('/tracking/2024')->assertOk();

        $this->get('/tracking/2024?month=7')->assertOk()->assertSee('July');

        $this->get('/budget')->assertOk()->assertSeeInOrder(['Budget year', '2024']);
    }

    /** Turning the mode off leaves the memory alone, so coming back lands where you were. */
    public function test_the_month_survives_a_trip_through_full_year_mode(): void
    {
        $this->get('/tracking/2026?month=5')->assertOk()->assertSee('May');

        $this->putJson('/settings/view-preference', ['key' => 'tracking.month_mode', 'value' => false])->assertOk();
        $this->get('/tracking/2026')->assertOk()->assertDontSee('id="monthProgressBar"', false);

        $this->putJson('/settings/view-preference', ['key' => 'tracking.month_mode', 'value' => true])->assertOk();
        $this->get('/tracking/2026')->assertOk()->assertSee('May');
    }

    /** The progress figure follows the remembered month, not the calendar. */
    public function test_progress_is_counted_for_the_remembered_month(): void
    {
        TrackingEntry::factory()->for($this->user)->create([
            'category_id' => $this->category->id, 'year' => 2026, 'month' => 3, 'amount' => 120,
        ]);

        $this->get('/tracking/2026?month=3')->assertOk()->assertSee('1 of 1 entered');
        $this->get('/tracking/2026?month=4')->assertOk()->assertSee('0 of 1 entered');
    }
}
