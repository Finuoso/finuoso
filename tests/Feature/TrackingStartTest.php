<?php

namespace Tests\Feature;

use App\Enums\CashFlow;
use App\Models\Budget;
use App\Models\Category;
use App\Models\TrackingEntry;
use App\Models\User;
use App\Services\GuidanceEvaluator;
use App\Support\TrackingStart;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * The tracking-start rule: a month from before the account existed is never
 * called untracked, by the guidance or by the dashboard's gap line.
 */
class TrackingStartTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Category $groceries;

    /** Joined 10 December 2026, finished the setup's budget, tracked nothing. */
    private function joinOn(Carbon $day): void
    {
        $this->travelTo($day);
        $this->user = $this->signIn(User::factory()->create());
        $this->groceries = Category::factory()->for($this->user)->create([
            'name' => 'Groceries', 'cash_flow' => CashFlow::Expense,
        ]);
        Budget::factory()->for($this->user)->create([
            'category_id' => $this->groceries->id, 'year' => $day->year, 'amount' => 12000,
        ]);
    }

    private function nudged(): bool
    {
        $this->app->forgetInstance(GuidanceEvaluator::class);

        return app(GuidanceEvaluator::class)->for($this->user)
            ->contains(fn ($nudge) => $nudge->key === 'track-last-month');
    }

    public function test_a_december_newcomer_is_not_asked_for_november(): void
    {
        $this->joinOn(Carbon::create(2026, 12, 10));
        $this->assertFalse($this->nudged());

        // January asks for December, the month they joined in, across the year.
        $this->travelTo(Carbon::create(2027, 1, 4));
        $this->assertTrue($this->nudged());
    }

    public function test_the_gap_line_names_only_months_since_joining(): void
    {
        $this->joinOn(Carbon::create(2026, 9, 10));
        // The setup's "last month" step: August, before they joined, still counts.
        TrackingEntry::factory()->for($this->user)->create([
            'category_id' => $this->groceries->id, 'year' => 2026, 'month' => 8, 'amount' => 900,
        ]);

        $this->travelTo(Carbon::create(2026, 12, 14));

        $this->get('/dashboard')->assertOk()
            ->assertSee('budgeted for 1&nbsp;tracked month', false)
            // September to November, never January to July.
            ->assertSee('3 earlier months of 2026 are not tracked yet')
            ->assertSee(route('tracking.index', ['year' => 2026, 'month' => 9]), false);
    }

    public function test_a_clock_before_the_account_existed_sets_no_start(): void
    {
        $this->travelTo(Carbon::create(2026, 12, 10));
        $user = User::factory()->create();

        $this->assertSame('2026-12-01', TrackingStart::for($user)->toDateString());
        $this->assertFalse(TrackingStart::expects($user, 2026, 11));
        $this->assertTrue(TrackingStart::expects($user, 2026, 12));

        $this->travelTo(Carbon::create(2026, 6, 1));
        $this->assertNull(TrackingStart::for($user));
        $this->assertTrue(TrackingStart::expects($user, 2026, 1));
    }
}
