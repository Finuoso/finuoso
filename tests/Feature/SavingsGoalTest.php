<?php

namespace Tests\Feature;

use App\Enums\AccountType;
use App\Enums\CashFlow;
use App\Enums\Employment;
use App\Enums\GoalTargetSource;
use App\Enums\SavingsGoalStatus;
use App\Models\Account;
use App\Models\Budget;
use App\Models\Category;
use App\Models\DebtAccount;
use App\Models\InsuranceScenario;
use App\Models\SavingsGoal;
use App\Models\Situation;
use App\Models\TrackingEntry;
use App\Models\Transaction;
use App\Models\User;
use App\Services\GuidanceEvaluator;
use App\Support\GoalPace;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class SavingsGoalTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->signIn();
    }

    public function test_crud_flow(): void
    {
        $this->post('/savings-goals', [
            'name' => 'Emergency Fund', 'target_amount' => 10000,
            'target_date' => now()->addYear()->toDateString(), 'current_amount' => 2500,
        ])->assertRedirect('/savings-goals');

        $goal = SavingsGoal::firstOrFail();
        $this->assertSame($this->user->id, $goal->user_id);
        $this->assertSame(now()->toDateString(), $goal->started_on->toDateString());

        $this->put("/savings-goals/{$goal->id}", [
            'name' => 'Emergency Fund', 'target_amount' => 12000,
            'target_date' => $goal->target_date->toDateString(), 'current_amount' => 3000,
        ])->assertRedirect('/savings-goals');
        $this->assertSame('12000.00', $goal->refresh()->target_amount);

        $this->delete("/savings-goals/{$goal->id}")->assertRedirect('/savings-goals');
        $this->assertSame(0, SavingsGoal::count());
    }

    /**
     * The linked-account picker on the goals page lists goals by name alone,
     * so a duplicate would be indistinguishable there. Refused on save rather
     * than left for the user to lose track of which one is which.
     */
    public function test_a_dated_goal_card_names_what_it_costs_a_month(): void
    {
        SavingsGoal::factory()->for($this->user)->create([
            'name' => 'Boat', 'target_amount' => 1200, 'current_amount' => 200,
            'started_on' => now()->subMonths(2)->toDateString(),
            'target_date' => now()->addMonths(10)->toDateString(),
        ]);

        $this->get('/savings-goals')->assertOk()
            ->assertSeeInOrder(['Save', '100.00', 'a month for the', 'next 10 months to get there on time']);
    }

    public function test_goal_pace_has_no_answer_for_an_ongoing_funded_or_overdue_goal(): void
    {
        $dated = fn (array $attributes) => SavingsGoal::factory()->for($this->user)->create($attributes + [
            'target_amount' => 1000, 'current_amount' => 0,
            'started_on' => now()->subYear()->toDateString(),
            'target_date' => now()->addYear()->toDateString(),
        ]);

        $this->assertNull(GoalPace::for(SavingsGoal::factory()->for($this->user)->ongoing()->create()));
        $this->assertNull(GoalPace::for($dated(['current_amount' => 1000])));
        $this->assertNull(GoalPace::for($dated(['target_date' => now()->subDay()->toDateString()])));
        $this->assertNull(GoalPace::for($dated(['target_date' => now()->toDateString()])));

        // Three weeks out is one month, not zero: the remainder is due in full.
        $soon = GoalPace::for($dated(['current_amount' => 400, 'target_date' => now()->addWeeks(3)->toDateString()]));
        $this->assertSame(1, $soon->monthsLeft);
        $this->assertSame(600.0, $soon->monthly);
    }

    /** Paying the pace every month must reach the target, so it rounds up. */
    public function test_goal_pace_rounds_up_to_the_next_cent(): void
    {
        $today = Carbon::create(2026, 1, 15);
        $pace = fn (float $target, int $months) => GoalPace::for(SavingsGoal::factory()->for($this->user)->create([
            'target_amount' => $target, 'current_amount' => 0, 'started_on' => '2026-01-01',
            'target_date' => $today->copy()->addMonths($months)->toDateString(),
        ]), $today);

        foreach ([[4985.76, 7, 712.26], [10000, 13, 769.24]] as [$target, $months, $monthly]) {
            $answer = $pace($target, $months);
            $this->assertSame($months, $answer->monthsLeft);
            $this->assertSame($monthly, $answer->monthly);
            $this->assertGreaterThanOrEqual($target, round($answer->monthly * $months, 2));
        }

        // Exact divisions stay put, including ones float division would nudge.
        $this->assertSame(100.0, $pace(1200, 12)->monthly);
        $this->assertSame(712.25, $pace(4985.75, 7)->monthly);
        $this->assertSame(0.07, $pace(0.21, 3)->monthly);
    }

    public function test_a_goal_name_must_be_unique_per_user(): void
    {
        SavingsGoal::factory()->for($this->user)->create(['name' => 'Emergency Fund']);

        $this->from('/savings-goals')
            ->post('/savings-goals', [
                'name' => 'Emergency Fund', 'target_amount' => 5000,
                'target_date' => now()->addYear()->toDateString(),
            ])
            ->assertSessionHasErrors('name');
        $this->assertSame(1, SavingsGoal::count());

        // A different user's goal of the same name is no collision at all.
        SavingsGoal::factory()->create(['name' => 'Emergency Fund']);

        // And editing a goal to keep its own name is not a collision with itself.
        $goal = SavingsGoal::where('user_id', $this->user->id)->firstOrFail();
        $this->put("/savings-goals/{$goal->id}", [
            'name' => 'Emergency Fund', 'target_amount' => 12000,
            'target_date' => $goal->target_date->toDateString(),
        ])->assertRedirect('/savings-goals');
    }

    public function test_status_reads_funded_share_against_elapsed_window(): void
    {
        $goal = SavingsGoal::factory()->for($this->user)->create([
            'target_amount' => 1000,
            'current_amount' => 500,
            'started_on' => '2026-01-01',
            'target_date' => '2026-12-31',
        ]);

        $midYear = Carbon::create(2026, 7, 2); // ~half the window elapsed

        $this->assertSame(0.5, $goal->actualProgress());
        $this->assertEqualsWithDelta(0.5, $goal->expectedProgress($midYear), 0.01);
        $this->assertSame(SavingsGoalStatus::OnTrack, $goal->status($midYear));

        $goal->current_amount = 100; // 10% funded at 50% elapsed
        $this->assertSame(SavingsGoalStatus::Behind, $goal->status($midYear));
    }

    public function test_index_shows_goals_and_status_summary(): void
    {
        SavingsGoal::factory()->for($this->user)->create([
            'name' => 'Vacation', 'target_amount' => 1000, 'current_amount' => 1000,
            'started_on' => now()->subMonth()->toDateString(),
            'target_date' => now()->addMonth()->toDateString(),
        ]);

        $this->get('/savings-goals')
            ->assertOk()
            ->assertSee('Vacation')
            ->assertSee('1 fully funded');
    }

    public function test_a_goal_saved_to_its_target_is_fully_funded_not_on_track(): void
    {
        SavingsGoal::factory()->for($this->user)->create([
            'name' => 'Vacation', 'target_amount' => 1000, 'current_amount' => 1000,
            'started_on' => now()->subMonth()->toDateString(),
            'target_date' => now()->addMonth()->toDateString(),
        ]);

        // Mid-window and fully funded: the old isOnTrack() said "On track" here
        // forever, which is the bug the third state exists to fix.
        $this->get('/savings-goals')->assertOk()
            ->assertSee('Fully funded')
            ->assertDontSee('On track');
    }

    public function test_fully_funded_is_decided_on_rounded_cents(): void
    {
        $goal = SavingsGoal::factory()->for($this->user)->create([
            'target_amount' => 1000, 'current_amount' => 0,
        ]);
        // Thirds: the float sum lands a hair under 1000.00, so a raw >= would
        // print "Behind" over a bar reading 100%.
        $goal->accounts()->sync(
            collect([333.33, 333.33, 333.34])
                ->map(fn ($balance) => Account::factory()->for($this->user)
                    ->create(['starting_balance' => $balance])->id)
                ->all(),
        );

        $this->assertTrue($goal->refresh()->isFullyFunded());
        $this->assertSame(SavingsGoalStatus::FullyFunded, $goal->status());
    }

    public function test_an_ongoing_goal_has_no_expected_progress_and_is_never_on_track_or_behind(): void
    {
        $goal = SavingsGoal::factory()->for($this->user)->ongoing()->create([
            'target_amount' => 1000, 'current_amount' => 650,
        ]);

        $this->assertTrue($goal->isOngoing());
        $this->assertNull($goal->expectedProgress());
        $this->assertSame(SavingsGoalStatus::NotFullyFunded, $goal->status());

        $goal->current_amount = 1000;
        $this->assertSame(SavingsGoalStatus::FullyFunded, $goal->status());
    }

    public function test_an_ongoing_goal_card_says_what_is_still_needed_not_behind(): void
    {
        $goal = SavingsGoal::factory()->for($this->user)->ongoing()->create([
            'target_amount' => 15000, 'current_amount' => 9800.50,
        ]);

        $this->get('/savings-goals')->assertOk()
            ->assertSee('<span class="badge text-bg-warning">Not fully funded</span>', false)
            ->assertSee('1 not fully funded')
            ->assertSee('<strong>$5,199.50</strong> still needed', false)
            ->assertDontSee('Behind');

        $goal->update(['current_amount' => 15000]);

        $this->get('/savings-goals')->assertOk()
            ->assertSee('<span class="badge text-bg-success">Fully funded</span>', false)
            ->assertDontSee('still needed');
    }

    public function test_a_goal_can_be_created_and_edited_as_ongoing(): void
    {
        $this->post('/savings-goals', [
            'name' => 'Emergency Fund', 'target_amount' => 15000, 'current_amount' => 9800,
        ])->assertRedirect('/savings-goals')->assertSessionHasNoErrors();

        $goal = SavingsGoal::firstOrFail();
        $this->assertNull($goal->target_date);
        $this->assertSame(now()->toDateString(), $goal->started_on->toDateString());

        // Give it a deadline, and a start date a year back.
        $this->put("/savings-goals/{$goal->id}", [
            'name' => 'Emergency Fund', 'target_amount' => 15000, 'current_amount' => 9800,
            'started_on' => now()->subYear()->toDateString(),
            'target_date' => now()->addYear()->toDateString(),
        ])->assertRedirect('/savings-goals')->assertSessionHasNoErrors();

        $goal->refresh();
        $this->assertSame(now()->addYear()->toDateString(), $goal->target_date->toDateString());
        $this->assertSame(now()->subYear()->toDateString(), $goal->started_on->toDateString());

        // Back to ongoing: the modal posts neither date, and the start date it
        // was given must survive so flipping back restores the same anchor.
        $this->put("/savings-goals/{$goal->id}", [
            'name' => 'Emergency Fund', 'target_amount' => 15000, 'current_amount' => 9800,
        ])->assertRedirect('/savings-goals')->assertSessionHasNoErrors();

        $goal->refresh();
        $this->assertNull($goal->target_date);
        $this->assertSame(now()->subYear()->toDateString(), $goal->started_on->toDateString());
    }

    public function test_started_on_defaults_to_today_and_is_accepted_when_given(): void
    {
        $this->post('/savings-goals', [
            'name' => 'Given', 'target_amount' => 1000, 'current_amount' => 0,
            'started_on' => '2025-02-01', 'target_date' => '2027-02-01',
        ])->assertSessionHasNoErrors();

        $this->assertSame('2025-02-01', SavingsGoal::firstOrFail()->started_on->toDateString());

        $this->post('/savings-goals', [
            'name' => 'Blank', 'target_amount' => 1000, 'current_amount' => 0,
            'target_date' => now()->addYear()->toDateString(),
        ])->assertSessionHasNoErrors();

        $this->assertSame(
            now()->toDateString(),
            SavingsGoal::where('name', 'Blank')->firstOrFail()->started_on->toDateString(),
        );
    }

    public function test_a_target_date_before_the_start_date_is_refused(): void
    {
        $this->post('/savings-goals', [
            'name' => 'Backwards', 'target_amount' => 1000, 'current_amount' => 0,
            'started_on' => '2026-06-01', 'target_date' => '2026-01-01',
        ])->assertSessionHasErrors('target_date');
    }

    public function test_a_missing_target_date_does_not_trip_the_start_date_comparison(): void
    {
        // The trap: `before:target_date` on started_on reads a null other-field
        // as timestamp 0 and so rejects every start date on exactly the goals
        // that have no target date. This is the test that catches it.
        $this->post('/savings-goals', [
            'name' => 'Ongoing', 'target_amount' => 1000, 'current_amount' => 0,
        ])->assertSessionHasNoErrors()->assertRedirect('/savings-goals');
    }

    public function test_a_future_start_date_reads_as_on_track(): void
    {
        // expectedProgress() clamps a negative elapsed share to 0, so a goal
        // whose window has not opened is on track at $0. Deliberate — pinned so
        // nobody "fixes" it into a Behind.
        $goal = SavingsGoal::factory()->for($this->user)->create([
            'target_amount' => 1000, 'current_amount' => 0,
            'started_on' => now()->addMonth()->toDateString(),
            'target_date' => now()->addYear()->toDateString(),
        ]);

        $this->assertSame(0.0, $goal->expectedProgress());
        $this->assertSame(SavingsGoalStatus::OnTrack, $goal->status());
    }

    public function test_the_overage_bar_splits_at_the_target(): void
    {
        SavingsGoal::factory()->for($this->user)->ongoing()->create([
            'name' => 'Maintenance', 'target_amount' => 5000, 'current_amount' => 6350,
        ]);

        $goal = SavingsGoal::firstOrFail();
        $segments = $goal->progressSegments();

        $this->assertSame(127, $segments['percent']);
        $this->assertSame(78.7, $segments['funded']);
        $this->assertSame(21.3, $segments['overage']);
        // The pair must fill the track exactly, or a bar whose whole point is
        // that it is full ends with a sliver of empty behind it.
        $this->assertSame(100.0, round($segments['funded'] + $segments['overage'], 1));

        $this->get('/savings-goals')->assertOk()
            ->assertSee('width: 78.7%', false)
            ->assertSee('width: 21.3%', false)
            ->assertSee('goal-progress-overage', false)
            ->assertSee('127%');
    }

    public function test_a_goal_at_exactly_its_target_draws_one_full_segment(): void
    {
        SavingsGoal::factory()->for($this->user)->ongoing()->create([
            'name' => 'Exact', 'target_amount' => 5000, 'current_amount' => 5000,
        ]);

        $this->assertSame(0.0, SavingsGoal::firstOrFail()->progressSegments()['overage']);

        $this->get('/savings-goals')->assertOk()->assertDontSee('goal-progress-overage', false);
    }

    public function test_dated_goals_sort_ahead_of_ongoing_ones(): void
    {
        // orderBy('target_date') alone sorts NULLs first in both SQLite and
        // MySQL, which would float every deadline-less goal to the top.
        SavingsGoal::factory()->for($this->user)->ongoing()->create(['name' => 'Ongoing Goal']);
        SavingsGoal::factory()->for($this->user)->create([
            'name' => 'Dated Goal', 'target_date' => now()->addYear()->toDateString(),
        ]);

        $this->assertSame(
            ['Dated Goal', 'Ongoing Goal'],
            SavingsGoal::forUser()->ordered()->pluck('name')->all(),
        );

        $html = $this->get('/savings-goals')->assertOk()->getContent();
        $this->assertLessThan(strpos($html, 'Ongoing Goal'), strpos($html, 'Dated Goal'));
    }

    public function test_saving_a_goal_unchanged_still_marks_it_reviewed(): void
    {
        // Pressing Save is a review, and RevisitSavingsGoalRule reads updated_at
        // as when the target was last looked at. Eloquent skips the write for a
        // clean model, so the controller has to ask.
        $goal = SavingsGoal::factory()->for($this->user)->ongoing()->create([
            'name' => 'Emergency Fund', 'target_amount' => 15000, 'current_amount' => 9800,
        ]);
        $goal->forceFill(['updated_at' => now()->subMonths(14)])->save();

        $this->put("/savings-goals/{$goal->id}", [
            'name' => 'Emergency Fund', 'target_amount' => 15000, 'current_amount' => 9800,
        ])->assertSessionHasNoErrors();

        $this->assertTrue($goal->refresh()->updated_at->isToday());
    }

    public function test_linked_goal_sums_account_balances_as_current_amount(): void
    {
        $emergency = Account::factory()->for($this->user)->create(['starting_balance' => 400]);
        Transaction::factory()->for($this->user)->for($emergency)->create(['amount' => 100]);
        $brokerage = Account::factory()->for($this->user)->create(['starting_balance' => 250]);

        $goal = SavingsGoal::factory()->for($this->user)->create([
            'target_amount' => 1000,
            'current_amount' => 0,
            'started_on' => '2026-01-01',
            'target_date' => '2026-12-31',
        ]);
        $goal->accounts()->sync([$emergency->id, $brokerage->id]);

        $this->assertSame(750.0, $goal->currentAmount());
        $this->assertSame(0.75, $goal->actualProgress());

        $this->get('/savings-goals')->assertOk()
            ->assertSee($emergency->name)->assertSee($brokerage->name);
    }

    public function test_goal_can_be_created_linked_to_accounts_without_current_amount(): void
    {
        $accounts = Account::factory()->count(2)->for($this->user)->create();

        $this->post('/savings-goals', [
            'name' => 'New Car', 'target_amount' => 20000,
            'target_date' => now()->addYear()->toDateString(),
            'account_ids' => $accounts->pluck('id')->all(),
        ])->assertRedirect('/savings-goals')->assertSessionHasNoErrors();

        $this->assertEqualsCanonicalizing(
            $accounts->pluck('id')->all(),
            SavingsGoal::firstOrFail()->accounts->pluck('id')->all(),
        );
    }

    public function test_current_amount_required_when_no_account_linked(): void
    {
        $this->post('/savings-goals', [
            'name' => 'Manual', 'target_amount' => 100,
            'target_date' => now()->addYear()->toDateString(),
        ])->assertSessionHasErrors('current_amount');
    }

    public function test_cannot_link_foreign_account(): void
    {
        $foreignAccount = Account::factory()->create();

        $this->post('/savings-goals', [
            'name' => 'Sneaky', 'target_amount' => 100,
            'target_date' => now()->addYear()->toDateString(), 'account_ids' => [$foreignAccount->id],
        ])->assertSessionHasErrors('account_ids.0');
    }

    public function test_deleting_only_linked_account_snapshots_balance_into_goal(): void
    {
        $account = Account::factory()->for($this->user)->create(['starting_balance' => 800]);
        Transaction::factory()->for($this->user)->for($account)->create(['amount' => 150]);
        $goal = SavingsGoal::factory()->for($this->user)->create([
            'target_amount' => 1000, 'current_amount' => 250,
        ]);
        $goal->accounts()->sync([$account->id]);

        $this->delete("/accounts/{$account->id}")->assertRedirect('/accounts');

        $goal->refresh();
        $this->assertTrue($goal->accounts->isEmpty());
        $this->assertSame(950.0, $goal->currentAmount());
    }

    public function test_deleting_one_of_several_linked_accounts_keeps_goal_live(): void
    {
        $kept = Account::factory()->for($this->user)->create(['starting_balance' => 300]);
        $deleted = Account::factory()->for($this->user)->create(['starting_balance' => 800]);
        $goal = SavingsGoal::factory()->for($this->user)->create([
            'target_amount' => 1000, 'current_amount' => 250,
        ]);
        $goal->accounts()->sync([$kept->id, $deleted->id]);

        $deleted->delete();

        $goal->refresh();
        $this->assertSame([$kept->id], $goal->accounts->pluck('id')->all());
        $this->assertSame(300.0, $goal->currentAmount());
        $this->assertSame('250.00', $goal->current_amount); // manual fallback untouched
    }

    public function test_deleting_overdrawn_linked_account_clamps_snapshot_at_zero(): void
    {
        $account = Account::factory()->for($this->user)->create(['starting_balance' => -100]);
        $goal = SavingsGoal::factory()->for($this->user)->create([
            'target_amount' => 1000, 'current_amount' => 250,
        ]);
        $goal->accounts()->sync([$account->id]);

        $account->delete();

        $goal->refresh();
        $this->assertTrue($goal->accounts->isEmpty());
        $this->assertSame(0.0, $goal->currentAmount());
    }

    public function test_foreign_goal_not_accessible(): void
    {
        $foreign = SavingsGoal::factory()->create();

        $this->put("/savings-goals/{$foreign->id}", [
            'name' => 'x', 'target_amount' => 1, 'target_date' => now()->toDateString(), 'current_amount' => 0,
        ])->assertNotFound();
        $this->delete("/savings-goals/{$foreign->id}")->assertNotFound();
    }

    // ------------------------------------------------------------ derived targets

    private function trackedCategory(string $name, string $group, float $perMonth): Category
    {
        $category = Category::factory()->for($this->user)->create([
            'name' => $name, 'group_name' => $group, 'cash_flow' => CashFlow::Expense,
        ]);

        for ($month = 1; $month <= 12; $month++) {
            TrackingEntry::factory()->for($this->user)->for($category)->create([
                'year' => now()->year, 'month' => $month, 'amount' => $perMonth,
            ]);
        }

        return $category;
    }

    public function test_a_goal_can_be_created_with_a_derived_target(): void
    {
        $this->trackedCategory('Rent', 'Housing', 1500);

        $this->post('/savings-goals', [
            'name' => 'Emergency Fund',
            'target_amount' => 9000,
            'target_source' => GoalTargetSource::MonthsOfExpenses->value,
            'target_params' => ['months' => 6],
            'current_amount' => 0,
        ])->assertRedirect('/savings-goals');

        $goal = SavingsGoal::firstOrFail();

        $this->assertSame(GoalTargetSource::MonthsOfExpenses, $goal->target_source);
        $this->assertTrue($goal->isDerived());
        $this->assertSame(1500.0, $goal->targetDerivation()->basis);
        $this->assertSame(6, $goal->targetDerivation()->months());
        $this->assertSame(9000.0, $goal->targetDerivation()->amount());
    }

    /**
     * The recipe recommends; target_amount is still what every reader of a goal
     * trusts, and a user may round the suggestion. The two are allowed to differ
     * and the difference is not drift.
     */
    public function test_a_typed_over_target_is_kept_and_the_recipe_survives(): void
    {
        $this->trackedCategory('Rent', 'Housing', 1500);

        $this->post('/savings-goals', [
            'name' => 'Emergency Fund',
            'target_amount' => 9500,
            'target_source' => GoalTargetSource::MonthsOfExpenses->value,
            'target_params' => ['months' => 6],
            'current_amount' => 0,
        ])->assertRedirect('/savings-goals');

        $goal = SavingsGoal::firstOrFail();

        $this->assertSame('9500.00', $goal->target_amount);
        $this->assertSame(9000.0, $goal->targetDerivation()->amount());
        $this->get('/savings-goals')->assertOk()->assertDontSee('now works out to');
    }

    public function test_dropping_the_source_clears_the_recipe(): void
    {
        $this->trackedCategory('Rent', 'Housing', 1500);
        $this->post('/savings-goals', [
            'name' => 'Emergency Fund', 'target_amount' => 9000,
            'target_source' => GoalTargetSource::MonthsOfExpenses->value,
            'target_params' => ['months' => 6], 'current_amount' => 0,
        ]);

        $goal = SavingsGoal::firstOrFail();

        // Not posting the key at all is how the modal says "I'll type it myself".
        $this->put("/savings-goals/{$goal->id}", [
            'name' => 'Emergency Fund', 'target_amount' => 9000, 'current_amount' => 0,
        ])->assertRedirect('/savings-goals');

        $goal->refresh();
        $this->assertNull($goal->target_source);
        $this->assertNull($goal->target_derivation);
        $this->assertFalse($goal->isDerived());
    }

    public function test_a_source_the_app_cannot_answer_for_is_refused(): void
    {
        // No tracked or budgeted spending anywhere: storing the recipe would
        // leave a goal that looks derived and behaves typed.
        $this->post('/savings-goals', [
            'name' => 'Emergency Fund', 'target_amount' => 9000,
            'target_source' => GoalTargetSource::MonthsOfExpenses->value,
            'target_params' => ['months' => 6], 'current_amount' => 0,
        ])->assertSessionHasErrors('target_source');

        $this->assertSame(0, SavingsGoal::count());
    }

    public function test_a_sinking_fund_must_name_a_budget_line(): void
    {
        $this->post('/savings-goals', [
            'name' => 'Car insurance', 'target_amount' => 1440,
            'target_source' => GoalTargetSource::AnnualBudget->value,
            'target_params' => [], 'current_amount' => 0,
        ])->assertSessionHasErrors('target_params.category_id');
    }

    public function test_another_users_budget_line_is_refused(): void
    {
        $other = User::factory()->create();
        $theirs = Category::factory()->for($other)->create(['cash_flow' => CashFlow::Expense]);

        $this->post('/savings-goals', [
            'name' => 'Car insurance', 'target_amount' => 1440,
            'target_source' => GoalTargetSource::AnnualBudget->value,
            'target_params' => ['category_id' => $theirs->id], 'current_amount' => 0,
        ])->assertSessionHasErrors('target_params.category_id');
    }

    public function test_an_unknown_source_is_refused(): void
    {
        $this->post('/savings-goals', [
            'name' => 'Emergency Fund', 'target_amount' => 9000,
            'target_source' => 'months_of_moonbeams', 'current_amount' => 0,
        ])->assertSessionHasErrors('target_source');
    }

    public function test_the_estimate_endpoint_answers_with_the_figure_and_its_working(): void
    {
        $this->trackedCategory('Rent', 'Housing', 1500);

        $this->getJson('/savings-goals/target-estimate?target_source=months_of_expenses&target_params[months]=6')
            ->assertOk()
            ->assertJson([
                'available' => true,
                'amount' => 9000,
                'basis' => 1500,
                'basis_noun' => 'a month of expenses',
            ]);
    }

    public function test_the_estimate_endpoint_names_its_reason_rather_than_answering_zero(): void
    {
        $this->getJson('/savings-goals/target-estimate?target_source=months_of_expenses&target_params[months]=6')
            ->assertOk()
            ->assertJson(['available' => false, 'amount' => null]);
    }

    public function test_the_estimate_endpoint_rejects_an_unknown_source(): void
    {
        $this->getJson('/savings-goals/target-estimate?target_source=months_of_moonbeams')
            ->assertNotFound();
    }

    // ------------------------------------------------- the debt source's verdict
    //
    // GoalTargetSource::DebtBalances invites the reader to hold cash beside a
    // debt, which is the thing HighAprVersusSavingsRule warns about, so it is
    // gated on the debt's own rate. The arithmetic itself is pinned by
    // SavingsVersusDebtTest; these pin that it reaches both surfaces.

    public function test_the_estimate_endpoint_warns_about_an_expensive_debt(): void
    {
        DebtAccount::factory()->for($this->user)->create([
            'name' => 'Visa', 'balance' => 10000, 'apr_pct' => 22,
        ]);

        $this->getJson('/savings-goals/target-estimate?target_source=debt_balances')
            ->assertOk()
            ->assertJson(['available' => true, 'caution' => ['level' => 'adverse', 'suggested_date' => null]])
            ->assertJsonPath('caution.text', fn (string $text) => str_contains($text, 'Visa'));
    }

    /**
     * The favorable case carries the date the goal has to beat — the whole reason
     * this source is allowed to exist.
     */
    public function test_the_estimate_endpoint_offers_the_promo_end_date(): void
    {
        $ends = now()->addMonthsNoOverflow(3)->toDateString();
        DebtAccount::factory()->for($this->user)->create([
            'name' => 'Promo Card', 'balance' => 4000, 'apr_pct' => 26,
            'promo_apr_pct' => 0, 'promo_ends_on' => $ends,
        ]);

        $this->getJson('/savings-goals/target-estimate?target_source=debt_balances')
            ->assertOk()
            ->assertJson(['caution' => ['level' => 'favorable', 'suggested_date' => $ends]]);
    }

    public function test_no_other_source_carries_a_caution(): void
    {
        $this->trackedCategory('Rent', 'Housing', 1500);

        $this->getJson('/savings-goals/target-estimate?target_source=months_of_expenses&target_params[months]=6')
            ->assertOk()
            ->assertJson(['caution' => null]);
    }

    /**
     * Drawn on the card as well as in the modal: a goal saving beside an
     * expensive balance is one the app should still be clear about a year later,
     * not one it warned about once at creation.
     */
    public function test_the_goal_card_repeats_the_warning(): void
    {
        $debt = DebtAccount::factory()->for($this->user)->create([
            'name' => 'Visa', 'balance' => 10000, 'apr_pct' => 22,
        ]);
        SavingsGoal::factory()->for($this->user)->create([
            'name' => 'Clear the Visa',
            'target_amount' => 10000,
            'target_source' => GoalTargetSource::DebtBalances->value,
            'target_derivation' => [
                'source' => GoalTargetSource::DebtBalances->value,
                'params' => ['debt_ids' => [$debt->id]],
                'basis' => 10000,
                'computed_at' => '2026-09-07',
            ],
        ]);

        $this->get('/savings-goals')
            ->assertOk()
            ->assertSee('Visa charges 22%', false);
    }

    /**
     * Nothing recomputes on its own — re-basing is an act the user takes, which
     * is the whole of the recompute-don't-drive decision.
     */
    public function test_retargeting_adopts_what_the_recipe_now_says(): void
    {
        $rent = $this->trackedCategory('Rent', 'Housing', 1500);
        $this->post('/savings-goals', [
            'name' => 'Emergency Fund', 'target_amount' => 9000,
            'target_source' => GoalTargetSource::MonthsOfExpenses->value,
            'target_params' => ['months' => 6], 'current_amount' => 0,
        ]);

        $goal = SavingsGoal::firstOrFail();
        TrackingEntry::where('category_id', $rent->id)->update(['amount' => 2000]);

        // The card offers the button only once the move is worth acting on.
        $this->get('/savings-goals')->assertOk()->assertSee('now works out to');

        $this->put("/savings-goals/{$goal->id}/target")->assertRedirect('/savings-goals');

        $goal->refresh();
        $this->assertSame('12000.00', $goal->target_amount);
        $this->assertSame(2000.0, $goal->targetDerivation()->basis);
        $this->get('/savings-goals')->assertOk()->assertDontSee('now works out to');
    }

    public function test_a_typed_goal_cannot_be_retargeted(): void
    {
        $goal = SavingsGoal::factory()->for($this->user)->create(['target_amount' => 5000]);

        $this->put("/savings-goals/{$goal->id}/target")->assertNotFound();
    }

    public function test_another_users_goal_cannot_be_retargeted(): void
    {
        $goal = SavingsGoal::factory()->for(User::factory()->create())->create();

        $this->put("/savings-goals/{$goal->id}/target")->assertNotFound();
    }

    /**
     * A move too small to act on gets no alert, by the same test the guidance
     * rule uses — a nudge must never land on a card with nothing to press.
     */
    public function test_a_trivial_drift_is_not_reported(): void
    {
        $rent = $this->trackedCategory('Rent', 'Housing', 1500);
        $this->post('/savings-goals', [
            'name' => 'Emergency Fund', 'target_amount' => 9000,
            'target_source' => GoalTargetSource::MonthsOfExpenses->value,
            'target_params' => ['months' => 6], 'current_amount' => 0,
        ]);

        // $10/mo is $60 over six months — under both the floor and the share.
        TrackingEntry::where('category_id', $rent->id)->update(['amount' => 1510]);

        $this->get('/savings-goals')->assertOk()->assertDontSee('now works out to');
    }

    public function test_a_sinking_fund_reads_a_whole_year_of_its_budget_line(): void
    {
        $category = Category::factory()->for($this->user)->create([
            'name' => 'Car insurance', 'group_name' => 'Insurance', 'cash_flow' => CashFlow::Expense,
        ]);
        Budget::factory()->for($this->user)->for($category)->create([
            'year' => now()->year, 'amount' => 1440,
        ]);

        $this->post('/savings-goals', [
            'name' => 'Car insurance', 'target_amount' => 1440,
            'target_source' => GoalTargetSource::AnnualBudget->value,
            'target_params' => ['category_id' => $category->id],
            'current_amount' => 0,
        ])->assertRedirect('/savings-goals');

        $goal = SavingsGoal::firstOrFail();
        $this->assertSame(GoalTargetSource::AnnualBudget, $goal->target_source);
        $this->assertSame(1440.0, $goal->targetDerivation()->amount());
    }

    public function test_a_debt_freedom_goal_stores_the_debts_it_counts(): void
    {
        $visa = DebtAccount::factory()->for($this->user)->create(['name' => 'Visa', 'balance' => 3200]);

        $this->post('/savings-goals', [
            'name' => 'Debt freedom', 'target_amount' => 3200,
            'target_source' => GoalTargetSource::DebtBalances->value,
            'target_params' => ['debt_ids' => [$visa->id]],
            'current_amount' => 0,
        ])->assertRedirect('/savings-goals');

        $goal = SavingsGoal::firstOrFail();
        $this->assertSame([$visa->id], $goal->targetDerivation()->params['debt_ids']);
        $this->assertSame(3200.0, $goal->targetDerivation()->amount());
    }

    public function test_another_users_debt_is_refused(): void
    {
        $theirs = DebtAccount::factory()->for(User::factory()->create())->create(['balance' => 5000]);

        $this->post('/savings-goals', [
            'name' => 'Debt freedom', 'target_amount' => 5000,
            'target_source' => GoalTargetSource::DebtBalances->value,
            'target_params' => ['debt_ids' => [$theirs->id]],
            'current_amount' => 0,
        ])->assertSessionHasErrors('target_params.debt_ids.0');
    }

    public function test_another_users_insurance_scenario_is_refused(): void
    {
        $theirs = InsuranceScenario::factory()->for(User::factory()->create())->create();

        $this->post('/savings-goals', [
            'name' => 'Self insurance', 'target_amount' => 100000,
            'target_source' => GoalTargetSource::InsuranceGap->value,
            'target_params' => ['scenario_id' => $theirs->id],
            'current_amount' => 0,
        ])->assertSessionHasErrors('target_params.scenario_id');
    }

    public function test_an_insurance_goal_must_name_a_scenario(): void
    {
        $this->post('/savings-goals', [
            'name' => 'Self insurance', 'target_amount' => 100000,
            'target_source' => GoalTargetSource::InsuranceGap->value,
            'target_params' => [], 'current_amount' => 0,
        ])->assertSessionHasErrors('target_params.scenario_id');
    }

    public function test_the_modal_offers_every_source(): void
    {
        $response = $this->get('/savings-goals')->assertOk();

        foreach (GoalTargetSource::cases() as $source) {
            $response->assertSee('value="'.$source->value.'"', false);
            $response->assertSee($source->label());
        }
    }

    // ---- The expensive-debt nudge, carried onto this page ------------------

    private function expensiveDebtBesideSavings(): void
    {
        DebtAccount::factory()->for($this->user)->create([
            'name' => 'Store Card', 'balance' => 3000, 'apr_pct' => 22, 'minimum_payment' => 90,
        ]);
        // Past its target, so there is something spare for the nudge to name:
        // it fires on surplus since the emergency-fund ladder.
        SavingsGoal::factory()->for($this->user)->create([
            'target_amount' => 6000, 'current_amount' => 7000,
        ]);
    }

    public function test_the_high_apr_nudge_is_drawn_on_the_savings_page(): void
    {
        $this->expensiveDebtBesideSavings();

        $this->get('/savings-goals')
            ->assertOk()
            ->assertSee('data-guidance-nudge="high-apr-vs-savings"', false)
            ->assertSee('could come off Store Card');
    }

    public function test_a_dismissed_high_apr_nudge_stays_off_the_savings_page(): void
    {
        $this->expensiveDebtBesideSavings();

        $this->putJson('/guidance/high-apr-vs-savings', ['action' => 'dismiss'])->assertOk();

        $this->get('/savings-goals')
            ->assertOk()
            ->assertDontSee('data-guidance-nudge="high-apr-vs-savings"', false);
    }

    public function test_the_high_apr_nudge_honours_the_guidance_off_switch(): void
    {
        $this->expensiveDebtBesideSavings();
        $this->user->settings()->create(['view_preferences' => ['guidance.enabled' => false]]);

        $this->get('/savings-goals')
            ->assertOk()
            ->assertDontSee('data-guidance-nudge="high-apr-vs-savings"', false);
    }

    public function test_a_credit_card_is_neither_offered_nor_accepted_as_a_goals_account(): void
    {
        $savings = Account::factory()->for($this->user)->create(['type' => AccountType::Savings]);
        $card = Account::factory()->for($this->user)->create(['type' => AccountType::CreditCard]);
        $payload = ['target_amount' => 100, 'target_date' => now()->addYear()->toDateString()];

        $this->assertSame([$savings->id], $this->get('/savings-goals')->viewData('accounts')->pluck('id')->all());
        $this->post('/savings-goals', $payload + ['name' => 'Card', 'account_ids' => [$card->id]])
            ->assertSessionHasErrors('account_ids.0');

        // One linked before the rule is kept, or an edit would quietly unlink it.
        $goal = SavingsGoal::factory()->for($this->user)->create(['name' => 'Old']);
        $goal->accounts()->sync([$card->id]);
        $this->assertTrue($this->get('/savings-goals')->viewData('accounts')->contains($card));
        $this->put("/savings-goals/{$goal->id}", $payload + ['name' => 'Old', 'account_ids' => [$card->id]])
            ->assertSessionHasNoErrors();
        $this->assertSame([$card->id], $goal->accounts()->pluck('accounts.id')->all());
    }

    public function test_creating_a_goal_clears_the_cached_suggestion_to_create_one(): void
    {
        Account::factory()->for($this->user)->create(['type' => AccountType::Savings, 'starting_balance' => 5000]);
        $says = function (): bool {
            // A new request each time, or the evaluator's memo answers and not the cache.
            $this->app->forgetInstance(GuidanceEvaluator::class);

            return app(GuidanceEvaluator::class)->for($this->user)->contains(fn ($nudge) => $nudge->key === 'savings-without-goal');
        };

        $this->assertTrue($says());
        $this->post('/savings-goals', [
            'name' => 'Trip', 'target_amount' => 1000, 'current_amount' => 0,
            'target_date' => now()->addYear()->toDateString(),
        ])->assertSessionHasNoErrors();
        $this->assertFalse($says());
    }

    public function test_the_estimate_names_the_income_tax_it_could_leave_out(): void
    {
        foreach (['Rent' => 1800, 'Taxes' => 1000] as $name => $amount) {
            $category = Category::factory()->for($this->user)->create(['name' => $name, 'group_name' => $name, 'cash_flow' => CashFlow::Expense]);
            TrackingEntry::factory()->for($this->user)->for($category)->create(['year' => now()->year, 'month' => 1, 'amount' => $amount]);
        }

        $url = '/savings-goals/target-estimate?target_source=months_of_expenses&target_params[months]=2';
        $this->getJson($url)->assertOk()->assertJsonPath('basis', 2800)
            ->assertJsonPath('income_tax', ['monthly' => 1000, 'names' => ['Taxes']]);
        $this->getJson($url.'&target_params[skip_income_tax]=1')->assertOk()->assertJsonPath('basis', 1800)
            ->assertJsonPath('income_tax.monthly', 1000);
        $this->getJson($url.'&target_params[groups][0]=Rent')->assertOk()->assertJsonPath('income_tax', null);

        $this->post('/savings-goals', [
            'name' => 'Emergency Fund', 'target_amount' => 3600, 'current_amount' => 0,
            'target_source' => 'months_of_expenses', 'target_params' => ['months' => 2, 'skip_income_tax' => '1'],
        ])->assertSessionHasNoErrors();
        $this->assertTrue(SavingsGoal::firstOrFail()->targetDerivation()->skipsIncomeTax());
        $this->get('/savings-goals')->assertOk()->assertSee('without income tax')->assertSee('data-skip-tax="1"', false);
    }

    public function test_leaving_out_income_tax_opens_ticked_only_for_the_self_employed(): void
    {
        $this->get('/savings-goals')->assertOk()->assertSee('id="goalSkipTaxRow" data-default=""', false);

        Situation::factory()->for($this->user)->create(['employment' => Employment::SelfEmployed]);
        $this->get('/savings-goals')->assertOk()->assertSee('id="goalSkipTaxRow" data-default="1"', false);
    }
}
