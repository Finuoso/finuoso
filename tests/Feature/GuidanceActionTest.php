<?php

namespace Tests\Feature;

use App\Dashboard\WidgetRegistry;
use App\Enums\AccountType;
use App\Guidance\GuidanceRegistry;
use App\Guidance\GuidanceSnapshot;
use App\Guidance\NudgeAction;
use App\Guidance\Rules\WidgetSuggestionRule;
use App\Models\Account;
use App\Models\DashboardWidget;
use App\Models\DebtAccount;
use App\Models\EnactmentItem;
use App\Models\RetirementAccount;
use App\Models\SavingsGoal;
use App\Models\Transaction;
use App\Models\User;
use App\Models\UserNudge;
use App\Services\GuidanceEvaluator;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** The act-in-place and widget-suggestion rules (docs/guidance-framework.md). */
class GuidanceActionTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::create(2026, 7, 15));
        $this->user = $this->signIn();
    }

    private function action(string $key): ?NudgeAction
    {
        $rule = app(GuidanceRegistry::class)->get($key);
        $user = $this->user->fresh();
        auth()->setUser($user);

        return $rule->dormantReason($user) === null ? $rule->evaluate($user)?->action : null;
    }

    private function act(string $key, string $token): TestResponse
    {
        return $this->postJson(route('guidance.act', ['key' => $key]), ['token' => $token]);
    }

    private function chargedCard(array $attributes = [], float $perMonth = 400): DebtAccount
    {
        $account = Account::factory()->for($this->user)->create(['type' => AccountType::CreditCard, 'starting_balance' => -6000]);
        foreach (range(1, 6) as $month) {
            Transaction::factory()->for($this->user)->for($account)->create(['date' => "2026-0{$month}-10", 'amount' => -$perMonth]);
        }

        return DebtAccount::factory()->for($this->user)->create($attributes + [
            'name' => 'Visa', 'account_id' => $account->id, 'balance' => 6000, 'apr_pct' => 19.99, 'minimum_payment' => 300,
        ]);
    }

    /** An opened dashboard holding the default widgets. */
    private function openDashboard(): void
    {
        $this->get(route('dashboard'))->assertOk();
    }

    // --- the charge rules ---

    public function test_a_charge_forecast_is_saved_as_the_modal_would_save_it(): void
    {
        $debt = $this->chargedCard();
        $action = $this->action('debt-charges-unmodelled');

        $this->assertSame('Use $400.00/mo', $action->label);
        $this->assertNotNull($action->confirmText);

        $this->act('debt-charges-unmodelled', $action->token)
            ->assertOk()->assertJson(['message' => 'Your plan now expects $400.00 a month of new charges on Visa.'])
            ->assertSessionHas('status');

        $debt->refresh();
        $this->assertSame(400.0, $debt->monthlyCharge());
        $this->assertSame(100, $debt->chargeDerivation()->pct);
        $this->assertCount(6, $debt->chargeDerivation()->months);
        $this->assertSame($debt->account_id, $debt->chargeDerivation()->accountId);

        // Answered by the write itself, so the nudge is gone with no state kept.
        $this->assertNull($this->action('debt-charges-unmodelled'));
    }

    public function test_a_drifted_forecast_is_replaced_and_says_which_way_the_date_moves(): void
    {
        $debt = $this->chargedCard(['monthly_charge' => 100, 'charge_derivation' => ['basis' => 200, 'pct' => 50, 'stat' => 'median']]);
        $action = $this->action('debt-charges-drifted');

        $this->assertStringContainsString('$100.00 a month', $action->confirmText);
        $this->assertStringContainsString('later', $action->confirmText);

        $this->act('debt-charges-drifted', $action->token)->assertOk();
        $this->assertSame(400.0, $debt->fresh()->monthlyCharge());
    }

    public function test_a_figure_that_moved_after_the_page_was_drawn_is_refused_and_nothing_is_written(): void
    {
        $debt = $this->chargedCard();
        $token = $this->action('debt-charges-unmodelled')->token;

        // A sync lands while the page is open.
        Transaction::query()->update(['amount' => -650]);

        $this->act('debt-charges-unmodelled', $token)->assertStatus(409);
        $this->assertNull($debt->fresh()->monthly_charge);
    }

    // --- debt-paid-off ---

    public function test_a_cleared_debt_closes_in_place(): void
    {
        $debt = DebtAccount::factory()->for($this->user)->create(['name' => 'Visa', 'balance' => 0, 'minimum_payment' => 50]);

        // One button, not the same offer twice: the dialog would have nothing to ask.
        $this->get(route('guidance.index'))->assertSee('Close it out')->assertDontSee('Close out Visa</a>', false);

        $this->act('debt-paid-off', $this->action('debt-paid-off')->token)->assertOk()->assertJson(['message' => 'Visa is paid off.']);

        $this->assertTrue($debt->fresh()->isClosed());
        // Nothing is left to pay, so there is no errand to record.
        $this->assertSame(0, EnactmentItem::query()->count());
    }

    public function test_a_close_out_with_a_question_in_it_keeps_the_dialog(): void
    {
        // Kept at a target: only the reader knows whether the rest has been paid.
        $debt = DebtAccount::factory()->for($this->user)->create(['name' => 'Visa', 'balance' => 200, 'balance_target' => 200, 'minimum_payment' => 50]);
        $this->assertNull($this->action('debt-paid-off'));

        // Cleared, but a goal holding money may be what cleared it.
        $debt->update(['balance' => 0, 'balance_target' => null]);
        $goal = SavingsGoal::factory()->for($this->user)->create(['current_amount' => 900]);
        $this->assertNull($this->action('debt-paid-off'));

        $goal->update(['current_amount' => 0]);
        $this->assertNotNull($this->action('debt-paid-off'));
    }

    // --- the endpoint ---

    public function test_the_endpoint_refuses_what_offers_no_action(): void
    {
        $this->act('set-up-categories', 'anything')->assertStatus(409);
        $this->act('no-such-rule', 'anything')->assertNotFound();
        $this->postJson(route('guidance.act', ['key' => 'debt-paid-off']))->assertStatus(422);
    }

    public function test_an_action_reaches_only_the_readers_own_records(): void
    {
        $other = User::factory()->create();
        $theirs = DebtAccount::factory()->for($other)->create(['name' => 'Theirs', 'balance' => 0, 'minimum_payment' => 50]);

        $this->act('debt-paid-off', 'debt:'.$theirs->id)->assertStatus(409);
        $this->assertFalse($theirs->fresh()->isClosed());
    }

    public function test_an_account_only_action_is_gone_with_accounts_off(): void
    {
        $this->chargedCard();
        $token = $this->action('debt-charges-unmodelled')->token;
        $this->user->settings()->updateOrCreate([], ['accounts_enabled' => false]);
        auth()->user()->unsetRelation('settings');

        $this->act('debt-charges-unmodelled', $token)->assertNotFound();
    }

    public function test_it_is_not_among_the_writes_a_read_only_account_keeps(): void
    {
        foreach (config('finuoso.access.always_open') as $pattern) {
            $this->assertFalse(Str::is($pattern, 'guidance.act'), "{$pattern} would let a read-only account write its records.");
        }
    }

    public function test_an_action_survives_the_cache(): void
    {
        $this->chargedCard();
        $registry = app(GuidanceRegistry::class);
        $snapshot = app(GuidanceEvaluator::class)->snapshot($this->user->fresh());
        $before = $snapshot->outcome('debt-charges-unmodelled')->nudge->action;

        $after = GuidanceSnapshot::fromArray(json_decode(json_encode($snapshot->toArray()), true), $registry->keys());

        $this->assertEquals($before, $after->outcome('debt-charges-unmodelled')->nudge->action);
        $this->assertNull(NudgeAction::fromArray(['label' => 'No token']));
    }

    /** Anything that changes a figure must say so first; only a widget may act on the press. */
    public function test_every_surface_draws_the_action_and_a_figure_always_confirms(): void
    {
        $this->chargedCard();
        $this->openDashboard();

        $this->get(route('guidance.index'))->assertOk()
            ->assertSee('Use $400.00/mo')->assertSee('data-confirm-text', false)->assertSee('id="guidanceActModal"', false)
            // The link stays beside it for a reader who wants the whole dialog.
            ->assertSee('Account for it');
    }

    // --- widget suggestions ---

    public function test_a_debt_with_no_widget_suggests_one_and_add_places_it_last(): void
    {
        DebtAccount::factory()->for($this->user)->create(['balance' => 5000]);
        $this->assertNull($this->action('widget-debt-payoff'), 'Nothing is suggested before the dashboard has been laid out.');

        $this->openDashboard();
        $this->act('widget-debt-payoff', $this->action('widget-debt-payoff')->token)->assertOk();

        $this->assertSame('debt-payoff', DashboardWidget::query()->orderByDesc('sort_order')->first()->type);
        $this->assertNull($this->action('widget-debt-payoff'));

        // A second press, from another tab, adds no second copy.
        $this->act('widget-debt-payoff', 'debt-payoff')->assertStatus(409);
        $this->assertSame(1, DashboardWidget::query()->where('type', 'debt-payoff')->count());
    }

    public function test_a_removed_widget_is_never_suggested_again_even_after_restore_defaults(): void
    {
        DebtAccount::factory()->for($this->user)->create(['balance' => 5000]);
        $this->openDashboard();
        $this->act('widget-debt-payoff', 'debt-payoff')->assertOk();

        $this->deleteJson(route('dashboard.widgets.destroy', DashboardWidget::query()->where('type', 'debt-payoff')->first()))->assertOk();
        $this->assertNull($this->action('widget-debt-payoff'));

        $this->post(route('dashboard.widgets.restore'));
        $this->assertNull($this->action('widget-debt-payoff'));
        $this->assertSame(['debt-payoff'], $this->user->fresh()->settings->removed_widgets);
    }

    public function test_suggestions_take_turns_and_an_answer_to_one_leaves_the_next(): void
    {
        DebtAccount::factory()->for($this->user)->create(['balance' => 5000]);
        RetirementAccount::factory()->for($this->user)->create(['balance' => 9000]);
        $this->openDashboard();

        $this->assertNotNull($this->action('widget-debt-payoff'));
        $this->assertNull($this->action('widget-net-worth'));

        $this->putJson(route('guidance.update', ['key' => 'widget-debt-payoff']), ['action' => 'snooze'])->assertOk();
        $this->assertNotNull($this->action('widget-net-worth'));
        $this->assertSame(1, UserNudge::query()->where('key', 'widget-debt-payoff')->count());
    }

    public function test_a_widget_everyone_was_given_has_no_rule(): void
    {
        $suggested = array_filter(app(GuidanceRegistry::class)->keys(), fn ($key) => str_starts_with($key, 'widget-'));

        foreach (WidgetRegistry::DEFAULTS as $type) {
            $this->assertNotContains('widget-'.$type, $suggested, "{$type} is a default: missing means removed.");
        }
        $this->assertCount(count(WidgetSuggestionRule::ORDER), $suggested);
    }

    public function test_adding_the_widget_by_hand_clears_the_cached_suggestion(): void
    {
        DebtAccount::factory()->for($this->user)->create(['balance' => 5000]);
        $this->openDashboard();
        $this->get(route('guidance.index'))->assertSee('Keep your debt-free date on your dashboard', false);

        $this->postJson(route('dashboard.widgets.store'), ['type' => 'debt-payoff'])->assertCreated();
        app()->forgetInstance(GuidanceEvaluator::class);

        $this->get(route('guidance.index'))->assertDontSee('The Debt Payoff widget shows');
    }
}
