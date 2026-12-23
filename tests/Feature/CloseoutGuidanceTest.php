<?php

namespace Tests\Feature;

use App\Enums\CashFlow;
use App\Enums\GoalTargetSource;
use App\Guidance\Arrival;
use App\Guidance\GuidanceRegistry;
use App\Guidance\Rules\DebtPaidOffRule;
use App\Guidance\Rules\GoalReachedRule;
use App\Guidance\Rules\GoalTargetDriftedRule;
use App\Models\Category;
use App\Models\DebtAccount;
use App\Models\SavingsGoal;
use App\Models\TrackingEntry;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The two rules the close-out feature makes possible, and the disjointness that
 * keeps the savings family from growing to three overlapping nudges.
 */
class CloseoutGuidanceTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->signIn();
    }

    public function test_goal_reached_is_dormant_without_a_dated_goal(): void
    {
        SavingsGoal::factory()->for($this->user)->ongoing()->create([
            'target_amount' => 1000, 'current_amount' => 5000,
        ]);

        $rule = new GoalReachedRule;

        $this->assertSame(
            'once you have a savings goal with a target date',
            $rule->dormantReason($this->user),
        );
    }

    public function test_goal_reached_speaks_for_a_funded_dated_goal(): void
    {
        $goal = SavingsGoal::factory()->for($this->user)->create([
            'name' => 'New Roof',
            'target_amount' => 9000,
            'current_amount' => 9000,
            'target_date' => now()->addMonths(3),
        ]);

        $nudge = (new GoalReachedRule)->evaluate($this->user);

        $this->assertNotNull($nudge);
        $this->assertSame('New Roof is fully funded', $nudge->title);
        $this->assertStringContainsString('ahead of its date', $nudge->body);
        // Lands on that goal's Finish modal — the arrival rule.
        $this->assertSame(
            Arrival::url(route('savings-goals.index'), 'goal-reached', $goal->id, 'finish'),
            $nudge->ctaUrl,
        );
    }

    /**
     * The whole point of the feature, from the registry's side: finishing the
     * goal makes the condition false, so the rule goes quiet on its own. That is
     * why `done` stays unreached — see GoalReachedRule's docblock, and the note
     * in docs/enactment-rules.md it settles.
     */
    public function test_finishing_the_goal_is_what_retires_goal_reached(): void
    {
        $goal = SavingsGoal::factory()->for($this->user)->create([
            'target_amount' => 9000, 'current_amount' => 9000, 'target_date' => now()->addMonth(),
        ]);

        $this->assertNotNull((new GoalReachedRule)->evaluate($this->user));

        $goal->forceFill(['closed_at' => now(), 'closed_spent' => 9000])->save();

        $this->assertNull((new GoalReachedRule)->evaluate($this->user));
    }

    public function test_goal_reached_leaves_ongoing_goals_to_revisit_savings_goal(): void
    {
        SavingsGoal::factory()->for($this->user)->ongoing()->create([
            'target_amount' => 1000, 'current_amount' => 5000,
        ]);

        $this->assertNull((new GoalReachedRule)->evaluate($this->user));
    }

    /**
     * Disjointness in the other direction, and the qualifier that matters: a
     * fully funded *dated* derived goal belongs to goal-reached, but a fully
     * funded *ongoing* one must keep drifting — goal-reached is dated-only and
     * revisit-savings-goal skips derived goals, so nothing else would watch it.
     */
    public function test_goal_target_drifted_steps_aside_only_for_a_dated_funded_goal(): void
    {
        // The recipe needs something to recompute from, or there is no drift to
        // step aside from and the test would pass for the wrong reason.
        $this->givenTrackedSpend(2000);

        $rule = app(GoalTargetDriftedRule::class);

        $dated = $this->derivedGoal(['target_date' => now()->addMonth()]);
        $this->assertNull($rule->evaluate($this->user));

        $dated->delete();
        $this->derivedGoal(['target_date' => null]);

        // The ongoing one is still this rule's to speak about.
        $this->assertNotNull($rule->evaluate($this->user));
    }

    public function test_debt_paid_off_speaks_for_a_cleared_debt_and_names_what_it_frees(): void
    {
        $debt = DebtAccount::factory()->for($this->user)->create([
            'name' => 'Store Card', 'balance' => 0, 'minimum_payment' => 340,
        ]);

        $nudge = (app(DebtPaidOffRule::class))->evaluate($this->user);

        $this->assertNotNull($nudge);
        $this->assertSame('Store Card is paid off', $nudge->title);
        $this->assertStringContainsString('$340.00 a month', $nudge->body);
        $this->assertSame(
            Arrival::url(route('debt-advisor.debts'), 'debt-paid-off', $debt->id, 'closeout'),
            $nudge->ctaUrl,
        );
    }

    public function test_debt_paid_off_honours_a_balance_target(): void
    {
        DebtAccount::factory()->for($this->user)->create([
            'balance' => 500, 'balance_target' => 500, 'minimum_payment' => 50,
        ]);

        $this->assertNotNull((app(DebtPaidOffRule::class))->evaluate($this->user));
    }

    public function test_debt_paid_off_says_nothing_about_a_debt_still_owed(): void
    {
        DebtAccount::factory()->for($this->user)->create(['balance' => 5000, 'minimum_payment' => 50]);

        $this->assertNull((app(DebtPaidOffRule::class))->evaluate($this->user));
    }

    public function test_closing_the_debt_out_is_what_retires_debt_paid_off(): void
    {
        $debt = DebtAccount::factory()->for($this->user)->create(['balance' => 0, 'minimum_payment' => 50]);

        $this->assertNotNull((app(DebtPaidOffRule::class))->evaluate($this->user));

        $debt->forceFill(['closed_at' => now(), 'closed_balance' => 0])->save();

        $this->assertNull((app(DebtPaidOffRule::class))->evaluate($this->user));
    }

    /**
     * Both rules are registered, which the registry test would not catch on its
     * own — a class with no line in TYPES is simply never evaluated.
     */
    public function test_both_rules_are_in_the_registry(): void
    {
        $keys = app(GuidanceRegistry::class)->keys();

        $this->assertContains('goal-reached', $keys);
        $this->assertContains('debt-paid-off', $keys);
    }

    /** Twelve months of one expense category, the basis MonthsOfExpenses reads. */
    private function givenTrackedSpend(float $perMonth): void
    {
        $category = Category::factory()->for($this->user)->create([
            'name' => 'Rent', 'group_name' => 'Housing', 'cash_flow' => CashFlow::Expense,
        ]);

        for ($month = 1; $month <= 12; $month++) {
            TrackingEntry::factory()->for($this->user)->for($category)->create([
                'year' => now()->year, 'month' => $month, 'amount' => $perMonth,
            ]);
        }
    }

    /** @param  array<string, mixed>  $overrides */
    private function derivedGoal(array $overrides): SavingsGoal
    {
        return SavingsGoal::factory()->for($this->user)->create([
            'name' => 'Emergency Fund',
            'target_amount' => 9000,
            'current_amount' => 9000,
            'target_source' => GoalTargetSource::MonthsOfExpenses,
            'target_derivation' => [
                'source' => GoalTargetSource::MonthsOfExpenses->value,
                'params' => ['months' => 6],
                'basis' => 1500,
            ],
        ] + $overrides);
    }
}
