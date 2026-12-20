<?php

namespace Tests\Feature;

use App\Enums\CashFlow;
use App\Enums\GoalTargetSource;
use App\Guidance\Cadence;
use App\Guidance\GuidanceRegistry;
use App\Guidance\GuidanceRule;
use App\Guidance\Nudge;
use App\Guidance\Rules\BackfillHistoryRule;
use App\Guidance\Rules\CreateBudgetRule;
use App\Guidance\Rules\GoalTargetDriftedRule;
use App\Guidance\Rules\OverBudgetRule;
use App\Guidance\Rules\PlanNextYearRule;
use App\Guidance\Rules\RevisitSavingsGoalRule;
use App\Guidance\Rules\SetUpCategoriesRule;
use App\Guidance\Rules\TrackLastMonthRule;
use App\Guidance\Severity;
use App\Models\Budget;
use App\Models\Category;
use App\Models\DashboardWidget;
use App\Models\SavingsGoal;
use App\Models\TrackingEntry;
use App\Models\User;
use App\Models\UserNudge;
use App\Services\GoalTargetEstimator;
use App\Services\GuidanceEvaluator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * The guidance framework end to end: the five real rules, the two surfaces, and
 * the off switch. GuidanceEvaluatorTest covers the evaluator's own mechanics
 * against invented rules.
 */
class GuidanceTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->signIn();
    }

    // ---------------------------------------------------------------- surfaces

    public function test_the_widget_greets_a_brand_new_account_and_the_banner_defers_to_it(): void
    {
        $html = $this->get('/dashboard')->assertOk()->getContent();

        // DEFAULTS seeds the Next Steps widget, which already carries this nudge,
        // so the banner (role="status", unique to guidance-banner.blade.php) stays
        // off rather than repeating it.
        $this->assertSame(1, substr_count($html, 'data-guidance-nudge="set-up-categories"'));
        $this->assertStringContainsString('Set up your categories', $html);
        $this->assertStringNotContainsString('role="status"', $html);
    }

    public function test_the_banner_returns_once_the_next_steps_widget_is_removed(): void
    {
        // Seeds DEFAULTS, including the Next Steps widget.
        $this->get('/dashboard')->assertOk();

        DashboardWidget::forUser()->where('type', 'next-steps')->delete();

        $html = $this->get('/dashboard')->assertOk()->getContent();

        // With the widget gone, the banner is the only surface left, and it
        // carries the nudge on its own.
        $this->assertSame(1, substr_count($html, 'data-guidance-nudge="set-up-categories"'));
        $this->assertStringContainsString('role="status"', $html);
    }

    public function test_the_dashboard_carries_no_what_is_this_link_on_either_surface(): void
    {
        // Widget surface.
        $this->get('/dashboard')->assertOk()
            ->assertSee('data-guidance-nudge="set-up-categories"', false)
            ->assertDontSee('data-help=', false);

        // Banner surface, once the widget is gone and the banner lands there.
        DashboardWidget::forUser()->where('type', 'next-steps')->delete();
        $this->get('/dashboard')->assertOk()
            ->assertSee('role="status"', false)
            ->assertDontSee('data-help=', false);

        // The same nudge's banner elsewhere keeps its link.
        $this->user->settings()->updateOrCreate([], ['landing_page' => 'budget']);
        $this->user->unsetRelation('settings');
        $this->get('/budget')->assertOk()->assertSee('data-help="getting-started"', false);
    }

    public function test_the_banner_renders_only_on_the_users_landing_page(): void
    {
        // Dashboard is the default landing page, so /budget is a page the banner
        // must stay off even though the same nudge applies there.
        $this->get('/budget')->assertOk()->assertDontSee('data-guidance-nudge', false);

        $this->get('/dashboard')->assertOk()->assertSee('data-guidance-nudge', false);
    }

    public function test_the_banner_follows_the_landing_page_preference(): void
    {
        $this->user->settings()->create(['landing_page' => 'budget']);

        $this->get('/budget')->assertOk()->assertSee('data-guidance-nudge', false);
        $this->get('/dashboard')->assertOk()
            // Still on the dashboard through the widget, never through the banner.
            ->assertDontSee('alert-info', false);
    }

    public function test_the_widget_lists_every_open_nudge_not_just_the_banners(): void
    {
        $this->givenCategories();
        $this->travelTo(now()->startOfYear()->addMonths(2));

        $nudges = app(GuidanceEvaluator::class)->for($this->user);
        $this->assertGreaterThan(1, $nudges->count(), 'Expected more than one rule to apply.');

        $html = $this->get('/dashboard')->assertOk()->getContent();

        foreach ($nudges as $nudge) {
            $this->assertStringContainsString('data-guidance-nudge="'.$nudge->key.'"', $html);
        }

        // The widget alone carries every one of them exactly once — the banner
        // defers to it here since this is the dashboard and the widget is on it.
        $this->assertSame(1, substr_count($html, 'data-guidance-nudge="'.$nudges->first()->key.'"'));
    }

    public function test_the_widget_says_so_when_there_is_nothing_to_report(): void
    {
        $this->givenAFullySetUpUser();

        $this->get('/dashboard')->assertOk()->assertSee('Nothing needs your attention right now.');
    }

    // ------------------------------------------------------------- the answers

    public function test_dismissing_a_nudge_persists(): void
    {
        $this->givenCategories();

        $this->putJson('/guidance/create-budget', ['action' => 'dismiss'])
            ->assertOk()
            ->assertJson(['key' => 'create-budget', 'state' => 'dismissed']);

        $this->assertDatabaseHas('user_nudges', [
            'user_id' => $this->user->id,
            'key' => 'create-budget',
            'state' => 'dismissed',
        ]);

        $this->get('/dashboard')->assertOk()->assertDontSee('data-guidance-nudge="create-budget"', false);
    }

    public function test_snoozing_sets_a_date_and_leaves_the_nudge_open(): void
    {
        $this->givenCategories();

        $this->putJson('/guidance/create-budget', ['action' => 'snooze'])
            ->assertOk()
            ->assertJson([
                'state' => 'open',
                'snoozed_until' => today()->addDays((new CreateBudgetRule)->snoozeDays())->toDateString(),
            ]);

        $this->get('/dashboard')->assertOk()->assertDontSee('data-guidance-nudge="create-budget"', false);
    }

    public function test_a_nudge_has_one_dismiss_that_opens_the_chooser_with_both_choices(): void
    {
        $this->givenCategories();

        $choices = app(GuidanceEvaluator::class)->suppressionChoices('create-budget');

        $html = $this->get('/dashboard')->assertOk()->getContent();

        // One labeled Dismiss in place of the old Later and Dismiss pair: no
        // answer is sent straight from the widget any more.
        $this->assertStringNotContainsString('data-guidance-action="snooze"', $html);
        $this->assertStringNotContainsString('data-guidance-action="dismiss"', $html);
        // One Dismiss per nudge the widget lists, and nothing else opens it.
        $this->assertSame(
            substr_count($html, 'data-guidance-nudge="'),
            substr_count($html, 'data-bs-target="#guidanceDismissModal"'),
        );
        // The button carries the chooser's copy, since one chooser serves every
        // nudge on the page.
        $this->assertStringContainsString('data-later-title="'.e($choices['later']['title']).'"', $html);
        $this->assertStringContainsString('data-dismiss-title="'.e($choices['dismiss']['title']).'"', $html);
        // And the chooser itself is on the page, once.
        $this->assertSame(1, substr_count($html, 'id="guidanceDismissModal"'));
        $this->assertStringContainsString('data-guidance-choice="snooze"', $html);
        $this->assertStringContainsString('data-guidance-choice="dismiss"', $html);
    }

    public function test_marking_a_nudge_done_suppresses_it(): void
    {
        $this->givenCategories();

        $this->putJson('/guidance/create-budget', ['action' => 'done'])->assertOk();

        $this->assertDatabaseHas('user_nudges', ['key' => 'create-budget', 'state' => 'done']);
    }

    public function test_only_the_rules_that_re_arm_say_a_dismissal_may_come_back_sooner(): void
    {
        $evaluator = app(GuidanceEvaluator::class);

        // The three that re-arm today (the re-arm rule) ...
        foreach (['high-apr-vs-savings', 'emergency-cushion', 'debt-goal-deadline'] as $key) {
            $this->assertStringContainsString('comes back sooner', $evaluator->suppressionChoices($key)['dismiss']['text'], $key);
        }

        // ... and, over the whole registry, exactly the ones whose rearms() is overridden.
        foreach (app(GuidanceRegistry::class)->all() as $rule) {
            $promises = str_contains($evaluator->suppressionChoices($rule->key())['dismiss']['text'], 'comes back sooner');

            $this->assertSame($rule->rearmsEarly() && $rule->cadence() !== Cadence::Once, $promises, $rule->key());

            // A rule that re-arms names what brings it back, rather than the
            // generic line, and the Got it row carries that sentence.
            if ($rule->rearmsEarly()) {
                $this->assertNotNull($rule->rearmsWhen(), $rule->key().' re-arms but does not say when.');
                $this->assertStringEndsWith($rule->rearmsWhen(), $evaluator->suppressionChoices($rule->key())['dismiss']['text'], $rule->key());
            }
        }
    }

    public function test_each_re_arming_rule_names_its_own_trigger(): void
    {
        $registry = app(GuidanceRegistry::class);

        $this->assertSame(
            'It comes back sooner if a different debt is the costly one, your emergency fund moves to another stage, or the money you could put toward the debt grows by at least $250 and 25%.',
            $registry->get('high-apr-vs-savings')->rearmsWhen(),
        );
        $this->assertSame(
            'It comes back sooner if your emergency fund moves to another stage, or a different debt is the costly one.',
            $registry->get('emergency-cushion')->rearmsWhen(),
        );
        $this->assertSame(
            'It comes back sooner as the promotion ends (30, 14 and 7 days out), when the goal comes to cover the debt, or if the goal or the date changes.',
            $registry->get('debt-goal-deadline')->rearmsWhen(),
        );
    }

    public function test_a_non_dismissible_nudge_cannot_be_dismissed(): void
    {
        $this->assertFalse((new SetUpCategoriesRule)->dismissible());

        // Not merely hidden in the markup — refused by the endpoint.
        $this->putJson('/guidance/set-up-categories', ['action' => 'dismiss'])->assertForbidden();
        $this->assertDatabaseMissing('user_nudges', ['key' => 'set-up-categories', 'state' => 'dismissed']);

        // Drawn, but with no Dismiss to open the chooser from.
        $this->get('/dashboard')->assertOk()
            ->assertSee('data-guidance-nudge="set-up-categories"', false)
            ->assertDontSee('data-bs-target="#guidanceDismissModal"', false);
    }

    public function test_an_unknown_key_is_a_404_and_a_bad_action_is_a_422(): void
    {
        $this->putJson('/guidance/no-such-rule', ['action' => 'dismiss'])->assertNotFound();
        $this->putJson('/guidance/create-budget', ['action' => 'explode'])->assertStatus(422);
    }

    public function test_one_users_answer_does_not_reach_another(): void
    {
        $other = User::factory()->create();
        UserNudge::factory()->for($other)->dismissed()->create(['key' => 'set-up-categories']);

        $this->get('/dashboard')->assertOk()->assertSee('Set up your categories');
    }

    /** The unguarded-lookup bug the accounts-off rule warns about, from the controller's side. */
    public function test_a_stored_row_for_a_key_hidden_by_accounts_off_still_resolves(): void
    {
        $this->user->settings()->create(['accounts_enabled' => false]);

        // over-budget is registered and does *not* require accounts, so it stays
        // reachable; what is asserted is that resolution goes through the
        // complete map rather than the filtered one.
        $this->putJson('/guidance/over-budget', ['action' => 'dismiss'])->assertOk();
    }

    // ----------------------------------------------------------- the off switch

    public function test_turning_guidance_off_removes_both_surfaces(): void
    {
        $this->putJson('/settings/view-preference', ['key' => 'guidance.enabled', 'value' => false])
            ->assertOk()
            ->assertJson(['key' => 'guidance.enabled', 'value' => false]);

        $this->get('/dashboard')->assertOk()
            ->assertDontSee('data-guidance-nudge', false)
            ->assertDontSee('Set up your categories')
            ->assertSee('Suggestions are turned off.');
    }

    public function test_the_switch_is_on_the_general_settings_tab(): void
    {
        $this->get('/settings/general')->assertOk()
            ->assertSee('Show suggestions')
            ->assertSee('data-view-pref="guidance.enabled"', false);
    }

    // ----------------------------------------------------------- the seed rules

    public function test_set_up_categories_fires_only_with_no_categories(): void
    {
        $this->assertNotNull((new SetUpCategoriesRule)->evaluate($this->user));

        Category::factory()->for($this->user)->create();

        $this->assertNull((new SetUpCategoriesRule)->evaluate($this->user));
    }

    public function test_set_up_categories_goes_straight_to_the_first_run_setup(): void
    {
        // Not the planner, whose empty state would only offer the setup again.
        $this->assertSame(route('budget.setup.start'), (new SetUpCategoriesRule)->evaluate($this->user)->ctaUrl);
    }

    public function test_create_budget_fires_once_categories_exist_and_points_at_this_year(): void
    {
        $rule = new CreateBudgetRule;

        // Nothing to budget with yet — SetUpCategoriesRule owns that state, and
        // this rule is dormant rather than satisfied.
        $this->assertSame('once you have categories', $rule->dormantReason($this->user));
        $this->assertNull($this->nudgeFrom($rule));

        $category = Category::factory()->for($this->user)->create();
        $nudge = $this->nudgeFrom($rule);

        $this->assertNotNull($nudge);
        // The year is explicit rather than following the remembered one.
        $this->assertStringEndsWith('/budget/'.now()->year, $nudge->ctaUrl);

        // Now it is genuinely answered: awake, and with nothing to say.
        Budget::factory()->for($this->user)->for($category)->create(['year' => now()->year]);
        $this->assertNull($rule->dormantReason($this->user));
        $this->assertNull($rule->evaluate($this->user));
    }

    public function test_track_last_month_fires_below_half_entered_and_carries_the_year(): void
    {
        $this->travelTo(now()->startOfYear());
        $last = now()->subMonthNoOverflow();

        $categories = Category::factory()->count(4)->for($this->user)->create();

        $nudge = (new TrackLastMonthRule)->evaluate($this->user);
        $this->assertNotNull($nudge);
        // January's "last month" is December of the previous year, which is the
        // whole reason the CTA carries both halves.
        $this->assertStringContainsString('/tracking/'.$last->year, $nudge->ctaUrl);
        $this->assertStringContainsString('month='.$last->month, $nudge->ctaUrl);

        // Half of them entered is enough; an explicit 0 counts as entered.
        foreach ($categories->take(2) as $category) {
            TrackingEntry::factory()->for($this->user)->for($category)->create([
                'year' => $last->year, 'month' => $last->month, 'amount' => 0,
            ]);
        }

        $this->assertNull((new TrackLastMonthRule)->evaluate($this->user));
    }

    public function test_track_last_month_snoozes_for_a_week_not_a_month(): void
    {
        $this->assertSame(7, (new TrackLastMonthRule)->snoozeDays());

        $this->travelTo(now()->startOfYear());
        Category::factory()->count(4)->for($this->user)->create();

        $this->putJson('/guidance/track-last-month', ['action' => 'snooze'])
            ->assertOk()
            ->assertJson([
                'state' => 'open',
                'snoozed_until' => today()->addDays(7)->toDateString(),
            ]);
    }

    public function test_plan_next_year_fires_only_in_november_and_december(): void
    {
        Category::factory()->for($this->user)->create();

        $this->travelTo(now()->setMonth(10)->setDay(15));
        // Waiting on the calendar, not all clear: for ten months of the year this
        // rule cannot fire, and saying nothing about it said the wrong thing.
        $this->assertSame('once November arrives', (new PlanNextYearRule)->dormantReason($this->user));
        $this->assertNull($this->nudgeFrom(new PlanNextYearRule));

        $this->travelTo(now()->setMonth(11)->setDay(15));
        $nudge = $this->nudgeFrom(new PlanNextYearRule);
        $this->assertNotNull($nudge);
        $this->assertStringEndsWith('/budget/manage/plan/'.(now()->year + 1), $nudge->ctaUrl);
    }

    public function test_plan_next_year_stops_once_next_year_has_a_budget(): void
    {
        $this->travelTo(now()->setMonth(12)->setDay(1));
        $category = Category::factory()->for($this->user)->create();
        Budget::factory()->for($this->user)->for($category)->create(['year' => now()->year + 1]);

        $this->assertNull((new PlanNextYearRule)->evaluate($this->user));
    }

    // ------------------------------------------------------- backfill history

    public function test_backfill_history_stays_quiet_until_the_app_is_a_habit(): void
    {
        $rule = new BackfillHistoryRule;
        $year = (int) now()->year;

        // A brand-new account: the rules that own the first-run moment speak
        // instead, and this one must not stack under them. Every rung here is
        // dormancy — the state that used to read as "All clear" on an account
        // that had never been asked, which this rule was the worst case of.
        $this->assertSame('once you have categories', $rule->dormantReason($this->user));
        $this->assertNull($this->nudgeFrom($rule), 'Nothing to compare without categories.');

        $category = Category::factory()->for($this->user)->create();
        $this->assertSame("once {$year} has a budget", $rule->dormantReason($this->user));
        $this->assertNull($this->nudgeFrom($rule), 'CreateBudgetRule owns this moment.');

        Budget::factory()->for($this->user)->for($category)->create(['year' => $year, 'amount' => 1200]);
        $this->assertSame('once three months of this year are tracked', $rule->dormantReason($this->user));
        $this->assertNull($this->nudgeFrom($rule), 'One month is not a habit yet.');

        foreach ([1, 2] as $month) {
            TrackingEntry::factory()->for($this->user)->for($category)
                ->create(['year' => $year, 'month' => $month, 'amount' => 100]);
        }
        $this->assertNull($this->nudgeFrom($rule), 'Two months is still short of the bar.');

        TrackingEntry::factory()->for($this->user)->for($category)
            ->create(['year' => $year, 'month' => 3, 'amount' => 100]);

        $this->assertNull($rule->dormantReason($this->user), 'Three months wakes it up.');
        $nudge = $rule->evaluate($this->user);
        $this->assertNotNull($nudge);
        $this->assertStringEndsWith('/backfill', $nudge->ctaUrl);
        $this->assertSame(0, $nudge->context['prior_years']);
    }

    public function test_backfill_history_stops_once_two_prior_years_are_tracked(): void
    {
        $rule = new BackfillHistoryRule;
        $year = (int) now()->year;
        $category = Category::factory()->for($this->user)->create();
        Budget::factory()->for($this->user)->for($category)->create(['year' => $year, 'amount' => 1200]);

        foreach ([1, 2, 3] as $month) {
            TrackingEntry::factory()->for($this->user)->for($category)
                ->create(['year' => $year, 'month' => $month, 'amount' => 100]);
        }

        TrackingEntry::factory()->for($this->user)->for($category)
            ->create(['year' => $year - 1, 'month' => 1, 'amount' => 100]);

        // One prior year still leaves the report with two points rather than a
        // trend, and Biggest Movers with nothing to rank.
        $nudge = $rule->evaluate($this->user);
        $this->assertNotNull($nudge);
        $this->assertSame(1, $nudge->context['prior_years']);

        TrackingEntry::factory()->for($this->user)->for($category)
            ->create(['year' => $year - 2, 'month' => 1, 'amount' => 100]);

        // Two is where BudgetReportService::topMovers() stops returning nothing,
        // so the rule has nothing left to ask for.
        $this->assertNull($rule->evaluate($this->user));
    }

    public function test_over_budget_fires_on_a_variance_alert_and_names_the_category(): void
    {
        $rule = app(OverBudgetRule::class);
        $year = (int) now()->year;

        $category = Category::factory()->for($this->user)->create(['name' => 'Groceries']);

        // $1,200/yr is $100/mo; the alert threshold is +25%.
        Budget::factory()->for($this->user)->for($category)->create(['year' => $year, 'amount' => 1200]);

        TrackingEntry::factory()->for($this->user)->for($category)->create([
            'year' => $year, 'month' => 1, 'amount' => 105,
        ]);
        $this->assertNull($rule->evaluate($this->user), 'Five percent over is not worth a nudge.');

        TrackingEntry::factory()->for($this->user)->for($category)->create([
            'year' => $year, 'month' => 2, 'amount' => 400,
        ]);

        $nudge = $rule->evaluate($this->user);
        $this->assertNotNull($nudge);
        $this->assertStringContainsString('Groceries', $nudge->title);
        $this->assertSame('warning', $nudge->severity->variant());
        // One line opens that line's own page, not the list of every line.
        $this->assertSame(
            route('reports.budget.category', ['year' => $year, 'category' => $category->id]),
            $nudge->ctaUrl,
        );
        $this->assertSame('See Groceries month by month', $nudge->ctaLabel);
    }

    public function test_over_budget_on_several_lines_opens_where_to_focus(): void
    {
        $rule = app(OverBudgetRule::class);
        $year = (int) now()->year;

        foreach (['Groceries', 'Dining Out'] as $name) {
            $category = Category::factory()->for($this->user)->create(['name' => $name]);
            Budget::factory()->for($this->user)->for($category)->create(['year' => $year, 'amount' => 1200]);
            TrackingEntry::factory()->for($this->user)->for($category)->create([
                'year' => $year, 'month' => 1, 'amount' => 400,
            ]);
        }

        $nudge = $rule->evaluate($this->user);
        $this->assertSame(route('reports.budget.focus', ['year' => $year]), $nudge->ctaUrl);
        $this->assertSame('See where to focus', $nudge->ctaLabel);
    }

    public function test_over_budget_waits_with_nothing_budgeted(): void
    {
        $category = Category::factory()->for($this->user)->create();
        TrackingEntry::factory()->for($this->user)->for($category)->create([
            'year' => now()->year, 'month' => 1, 'amount' => 9999,
        ]);

        // Nothing budgeted is nothing to be over — which is not the same claim as
        // "you are within budget", and the pre-gate is what keeps the variance
        // pass from running to reach the same answer.
        $rule = app(OverBudgetRule::class);
        $this->assertSame('once '.now()->year.' has a budget', $rule->dormantReason($this->user));
        $this->assertNull($this->nudgeFrom($rule));
    }

    public function test_a_short_paycheck_is_under_budget_not_over(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 9, 15));

        // The persona case: $3,900 a month budgeted, $2,200 of it arrived in August.
        $paycheck = Category::factory()->income()->for($this->user)->create(['name' => 'Paycheck']);
        Budget::factory()->for($this->user)->for($paycheck)->create(['year' => 2026, 'amount' => 46800]);
        TrackingEntry::factory()->for($this->user)->for($paycheck)->create([
            'year' => 2026, 'month' => 8, 'amount' => 2200,
        ]);
        // Spending on budget, so Where to Focus has a year to judge.
        $rent = Category::factory()->for($this->user)->create(['name' => 'Rent']);
        Budget::factory()->for($this->user)->for($rent)->create(['year' => 2026, 'amount' => 18000]);
        TrackingEntry::factory()->for($this->user)->for($rent)->create([
            'year' => 2026, 'month' => 8, 'amount' => 1500,
        ]);

        $nudge = app(OverBudgetRule::class)->evaluate($this->user);

        // Still worth a nudge: income short costs the reader. But not "over budget".
        $this->assertNotNull($nudge);
        $this->assertSame('Paycheck is coming in under budget', $nudge->title);
        $this->assertStringNotContainsString('over budget', $nudge->title.' '.$nudge->body);
        $this->assertSame(
            route('reports.budget.category', ['year' => 2026, 'category' => $paycheck->id]),
            $nudge->ctaUrl,
        );
        $this->assertSame([], $nudge->context['category_ids']);
        $this->assertSame([$paycheck->id], $nudge->context['short_category_ids']);

        // And Where to Focus, which this nudge no longer opens, agrees nothing is over.
        $this->get(route('reports.budget.focus', ['year' => 2026]))
            ->assertOk()
            ->assertSee('Nothing is over budget for 2026');
    }

    public function test_several_short_income_lines_open_the_worksheet(): void
    {
        $year = (int) now()->year;

        foreach (['Paycheck', 'Side Work'] as $name) {
            $category = Category::factory()->income()->for($this->user)->create(['name' => $name]);
            Budget::factory()->for($this->user)->for($category)->create(['year' => $year, 'amount' => 12000]);
            TrackingEntry::factory()->for($this->user)->for($category)->create([
                'year' => $year, 'month' => 1, 'amount' => 100,
            ]);
        }

        $nudge = app(OverBudgetRule::class)->evaluate($this->user);
        $this->assertSame('2 categories are coming in under budget', $nudge->title);
        $this->assertStringContainsString('Paycheck and Side Work', $nudge->body);
        $this->assertSame(route('tracking.index', ['year' => $year]), $nudge->ctaUrl);
        $this->assertSame("Open the {$year} worksheet", $nudge->ctaLabel);
    }

    public function test_spending_over_leads_and_a_short_paycheck_is_named_beside_it(): void
    {
        $year = (int) now()->year;

        $paycheck = Category::factory()->income()->for($this->user)->create(['name' => 'Paycheck']);
        Budget::factory()->for($this->user)->for($paycheck)->create(['year' => $year, 'amount' => 12000]);
        TrackingEntry::factory()->for($this->user)->for($paycheck)->create([
            'year' => $year, 'month' => 1, 'amount' => 100,
        ]);

        $groceries = Category::factory()->for($this->user)->create(['name' => 'Groceries']);
        Budget::factory()->for($this->user)->for($groceries)->create(['year' => $year, 'amount' => 1200]);
        TrackingEntry::factory()->for($this->user)->for($groceries)->create([
            'year' => $year, 'month' => 1, 'amount' => 400,
        ]);

        // Counted the way Where to Focus counts: one spending line, not two.
        $nudge = app(OverBudgetRule::class)->evaluate($this->user);
        $this->assertSame('Groceries is running over budget', $nudge->title);
        $this->assertStringEndsWith('Paycheck also came in well under budget.', $nudge->body);
        $this->assertSame(
            route('reports.budget.category', ['year' => $year, 'category' => $groceries->id]),
            $nudge->ctaUrl,
        );
        $this->assertSame([$groceries->id], $nudge->context['category_ids']);
        $this->assertSame([$paycheck->id], $nudge->context['short_category_ids']);
    }

    // ------------------------------------------------- revisit-savings-goal

    public function test_revisit_savings_goal_fires_only_for_a_stale_ongoing_goal(): void
    {
        $rule = new RevisitSavingsGoalRule;

        // No ongoing goals is dormancy, not a clean bill of health — the split
        // that one query used to hide behind a single null.
        $this->assertSame(
            'once you have a savings goal with no target date',
            $rule->dormantReason($this->user),
        );
        $this->assertNull($this->nudgeFrom($rule), 'No goals at all.');

        // A *dated* goal, however old: its date will announce it, so it is not
        // this rule's business — and it leaves the rule dormant, since dormancy
        // asks about *ongoing* goals.
        $this->givenAGoalLastTouched(now()->subMonths(13), ['target_date' => now()->addYear()]);
        $this->assertNull($this->nudgeFrom($rule));

        // An ongoing goal reviewed recently.
        SavingsGoal::query()->delete();
        $this->givenAGoalLastTouched(now()->subMonth());
        $this->assertNull($rule->evaluate($this->user));

        // An ongoing goal untouched for over a year.
        SavingsGoal::query()->delete();
        $this->givenAGoalLastTouched(now()->subMonths(13));

        $nudge = $rule->evaluate($this->user);
        $this->assertNotNull($nudge);
        $this->assertStringContainsString('Emergency Fund', $nudge->title);
        $this->assertSame(route('savings-goals.index'), $nudge->ctaUrl);
    }

    public function test_revisit_savings_goal_still_fires_for_a_funded_ongoing_goal(): void
    {
        // The stronger case, not an exemption: passing a target you set two
        // years ago is the clearest evidence the target is out of date.
        $this->givenAGoalLastTouched(now()->subMonths(13), ['current_amount' => 6350]);

        $nudge = (new RevisitSavingsGoalRule)->evaluate($this->user);

        $this->assertNotNull($nudge);
        $this->assertStringContainsString("You've passed the target", $nudge->body);
    }

    /**
     * The hand-off: a derived goal is GoalTargetDriftedRule's business, and that
     * rule answers the same question with a figure instead of a prompt to go and
     * look. Two nudges about one goal, one strictly weaker, is the volume
     * problem the catalog warns about.
     */
    public function test_revisit_savings_goal_leaves_a_derived_goal_alone(): void
    {
        $this->givenAGoalLastTouched(now()->subMonths(13), [
            'target_source' => GoalTargetSource::MonthsOfExpenses,
            'target_derivation' => ['source' => 'months_of_expenses', 'params' => ['months' => 6], 'basis' => 1500],
        ]);

        $rule = new RevisitSavingsGoalRule;

        // Dormant, not silent-because-clean: the user has no goal this rule owns.
        $this->assertSame(
            'once you have a savings goal with no target date',
            $rule->dormantReason($this->user),
        );
        $this->assertNull($rule->evaluate($this->user));
    }

    // ------------------------------------------------------- goal target drifted

    /** Tracked expense of $perMonth a month, every month of this year. */
    private function givenTrackedSpend(float $perMonth): Category
    {
        $category = Category::factory()->for($this->user)->create([
            'name' => 'Rent', 'group_name' => 'Housing', 'cash_flow' => CashFlow::Expense,
        ]);

        for ($month = 1; $month <= 12; $month++) {
            TrackingEntry::factory()->for($this->user)->for($category)->create([
                'year' => now()->year, 'month' => $month, 'amount' => $perMonth,
            ]);
        }

        return $category;
    }

    private function givenADerivedGoal(float $basis, int $months = 6): SavingsGoal
    {
        return SavingsGoal::factory()->for($this->user)->ongoing()->create([
            'name' => 'Emergency Fund',
            'target_amount' => $basis * $months,
            'target_source' => GoalTargetSource::MonthsOfExpenses,
            'target_derivation' => [
                'source' => GoalTargetSource::MonthsOfExpenses->value,
                'params' => ['months' => $months],
                'basis' => $basis,
            ],
        ]);
    }

    public function test_goal_target_drifted_is_dormant_without_a_derived_goal(): void
    {
        SavingsGoal::factory()->for($this->user)->create(['target_amount' => 5000]);

        $rule = app(GoalTargetDriftedRule::class);

        $this->assertSame(
            'once a goal has the app work out its target',
            $rule->dormantReason($this->user),
        );
        $this->assertNull($this->nudgeFrom($rule));
    }

    public function test_goal_target_drifted_stays_quiet_while_the_recipe_still_agrees(): void
    {
        $this->givenTrackedSpend(1500);
        $this->givenADerivedGoal(1500);

        $rule = app(GoalTargetDriftedRule::class);

        $this->assertNull($rule->dormantReason($this->user));
        $this->assertNull($rule->evaluate($this->user));
    }

    public function test_goal_target_drifted_warns_when_the_target_is_aiming_low(): void
    {
        $this->givenTrackedSpend(2000);
        $this->givenADerivedGoal(1500);

        $nudge = app(GoalTargetDriftedRule::class)->evaluate($this->user);

        $this->assertNotNull($nudge);
        $this->assertStringContainsString('Emergency Fund', $nudge->title);
        $this->assertStringContainsString('aiming lower', $nudge->title);
        $this->assertSame(Severity::Warning, $nudge->severity);
        $this->assertSame(route('savings-goals.index'), $nudge->ctaUrl);
        $this->assertSame(9000.0, $nudge->context['was']);
        $this->assertSame(12000.0, $nudge->context['now']);
    }

    /**
     * The other direction is news the reader earned, not a warning. Saying only
     * the first half would make this a device for noticing failure.
     */
    public function test_goal_target_drifted_reports_a_target_that_could_come_down(): void
    {
        $this->givenTrackedSpend(1000);
        $this->givenADerivedGoal(1500);

        $nudge = app(GoalTargetDriftedRule::class)->evaluate($this->user);

        $this->assertNotNull($nudge);
        $this->assertStringContainsString('could come down', $nudge->title);
        $this->assertSame(Severity::Info, $nudge->severity);
    }

    /**
     * The same threshold the goal card applies, so a nudge can never send the
     * reader to a page with nothing to press.
     */
    public function test_goal_target_drifted_ignores_a_move_too_small_to_act_on(): void
    {
        $this->givenTrackedSpend(1510);
        $this->givenADerivedGoal(1500);

        $this->assertTrue(
            GoalTargetEstimator::MIN_MEANINGFUL_DRIFT > 60,
            'This case is chosen to sit under the floor.',
        );
        $this->assertNull(app(GoalTargetDriftedRule::class)->evaluate($this->user));
    }

    public function test_goal_target_drifted_is_silent_when_the_recipe_cannot_run(): void
    {
        // The goal is derived but nothing is tracked or budgeted, so there is no
        // fresh figure to compare against — silence, not a nudge about a number
        // nobody has.
        $this->givenADerivedGoal(1500);

        $this->assertNull(app(GoalTargetDriftedRule::class)->evaluate($this->user));
    }

    public function test_editing_a_goal_silences_the_revisit_nudge(): void
    {
        $goal = $this->givenAGoalLastTouched(now()->subMonths(13));

        $this->put("/savings-goals/{$goal->id}", [
            'name' => 'Emergency Fund', 'target_amount' => 20000, 'current_amount' => 9800,
        ])->assertSessionHasNoErrors();

        $this->assertNull((new RevisitSavingsGoalRule)->evaluate($this->user));
    }

    // ------------------------------------------------------------------ helpers

    /**
     * A rule's answer the way GuidanceEvaluator takes it: dormancy first, and
     * evaluate() only if the rule is free to speak.
     *
     * Tests that walk a rule up through its gates go through this rather than
     * calling evaluate() directly, because half those gates are dormantReason()'s
     * now — and calling evaluate() on its own would skip the very check under
     * test and read a nudge the app would never have shown.
     */
    private function nudgeFrom(GuidanceRule $rule): ?Nudge
    {
        return $rule->dormantReason($this->user) === null
            ? $rule->evaluate($this->user)
            : null;
    }

    /** An ongoing savings goal whose row was last written at $touchedAt. */
    private function givenAGoalLastTouched(Carbon $touchedAt, array $attributes = []): SavingsGoal
    {
        $goal = SavingsGoal::factory()->for($this->user)->ongoing()->create($attributes + [
            'name' => 'Emergency Fund', 'target_amount' => 5000, 'current_amount' => 1200,
        ]);

        // forceFill, or Eloquent stamps updated_at back to now on save.
        $goal->forceFill(['updated_at' => $touchedAt])->save();

        return $goal;
    }

    private function givenCategories(): void
    {
        Category::factory()->count(3)->for($this->user)->create();
    }

    /** A user every seed rule has already been satisfied by. */
    private function givenAFullySetUpUser(): void
    {
        // Mid-year, so PlanNextYearRule's window is shut.
        $this->travelTo(now()->setMonth(6)->setDay(15));

        // Income as well as spending, and no more out than in, so neither of
        // the plan's own rules has anything to say.
        foreach ([Category::factory()->for($this->user)->income()->create(), Category::factory()->for($this->user)->create()] as $category) {
            Budget::factory()->for($this->user)->for($category)->create([
                'year' => now()->year,
                'amount' => 1200,
            ]);

            // Last month fully entered, and bang on its monthly share so no variance
            // alert fires either.
            TrackingEntry::factory()->for($this->user)->for($category)->create([
                'year' => now()->subMonthNoOverflow()->year,
                'month' => now()->subMonthNoOverflow()->month,
                'amount' => 100,
            ]);
        }
    }
}
