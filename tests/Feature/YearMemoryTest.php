<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The planner, the worksheet and the report are three views of one year, and the
 * navbar links to all three with bare, year-less URLs. YearParam::resolve()
 * remembers the last year the user explicitly asked for, so moving between the
 * pages keeps it instead of snapping back to today.
 */
class YearMemoryTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->signIn();
    }

    public function test_an_explicit_year_carries_to_the_other_pages(): void
    {
        $this->get('/budget/2024')->assertOk()->assertSeeInOrder(['Budget year', '2024']);

        $this->get('/tracking')->assertOk()->assertSeeInOrder(['Budget year', '2024']);
        $this->get('/reports/budget')->assertOk()->assertSeeInOrder(['Budget report', '2024']);
    }

    public function test_the_memory_is_written_from_any_of_the_three_pages(): void
    {
        $this->get('/tracking/2023')->assertOk();

        $this->get('/budget')->assertOk()->assertSeeInOrder(['Budget year', '2023']);
    }

    public function test_a_fresh_session_still_opens_on_the_current_year(): void
    {
        $this->get('/budget')->assertOk()->assertSeeInOrder(['Budget year', (string) now()->year]);
    }

    /**
     * An out-of-range year renders the current year, so that — not the raw param —
     * is what the next bare URL must resolve to.
     */
    public function test_an_out_of_range_year_remembers_the_clamped_value(): void
    {
        $this->get('/budget/'.(now()->year + 5))->assertOk();

        $this->get('/tracking')->assertOk()->assertSeeInOrder(['Budget year', (string) now()->year]);
    }

    /**
     * Write endpoints keep calling clamp() rather than resolve(), so saving a cell
     * for some other year cannot move the year the pages open on.
     */
    public function test_a_cell_save_does_not_move_the_remembered_year(): void
    {
        $category = Category::factory()->for($this->user)->create();

        $this->get('/budget/2024')->assertOk();
        $this->putJson('/tracking/'.now()->year."/{$category->id}/4", ['amount' => 100])->assertOk();

        $this->get('/budget')->assertOk()->assertSeeInOrder(['Budget year', '2024']);
    }
}
