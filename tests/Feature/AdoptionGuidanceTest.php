<?php

namespace Tests\Feature;

use App\Enums\AccountType;
use App\Guidance\Arrival;
use App\Guidance\GuidanceRule;
use App\Guidance\Nudge;
use App\Guidance\Rules\DebtWithoutAssetRule;
use App\Guidance\Rules\RetirementUnplannedRule;
use App\Guidance\Rules\SavingsWithoutGoalRule;
use App\Models\Account;
use App\Models\Asset;
use App\Models\Budget;
use App\Models\Category;
use App\Models\DebtAccount;
use App\Models\RetirementAccount;
use App\Models\RetirementPlan;
use App\Models\SavingsGoal;
use App\Models\TrackingEntry;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The adoption rules after debt-unplanned: savings-without-goal,
 * retirement-unplanned and debt-without-asset (the adoption rule in
 * docs/guidance-framework.md).
 */
class AdoptionGuidanceTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->signIn();
    }

    // ---- savings-without-goal ---------------------------------------------

    public function test_a_savings_account_with_no_goal_is_named(): void
    {
        $this->account('Ally Savings', AccountType::Savings, 4200);

        $nudge = $this->nudgeFrom(app(SavingsWithoutGoalRule::class));

        $this->assertSame('You keep $4,200 in Ally Savings with no savings goal', $nudge->title);
        $this->assertSame(route('savings-goals.index'), $nudge->ctaUrl);
        $this->assertSame('info', $nudge->severity->variant());
    }

    public function test_a_small_savings_balance_or_a_checking_account_is_not_evidence(): void
    {
        $this->account('Float', AccountType::Savings, 120);
        $this->account('Checking', AccountType::Checking, 9000);

        $this->assertNull($this->nudgeFrom(app(SavingsWithoutGoalRule::class)));
    }

    public function test_a_savings_line_in_the_budget_is_the_second_tier(): void
    {
        $line = Category::factory()->for($this->user)->transfer()->create(['name' => 'To Savings']);
        Budget::factory()->for($this->user)->for($line)->create(['year' => now()->year, 'amount' => 2400]);

        $nudge = $this->nudgeFrom(app(SavingsWithoutGoalRule::class));

        $this->assertSame('Your budget sets aside $2,400 in “To Savings” with no savings goal', $nudge->title);
        $this->assertSame(['category:'.$line->id], $nudge->context['records']);
    }

    public function test_any_open_goal_quiets_it(): void
    {
        $this->account('Ally Savings', AccountType::Savings, 4200);
        SavingsGoal::factory()->for($this->user)->create();

        $this->assertNull($this->nudgeFrom(app(SavingsWithoutGoalRule::class)));
    }

    public function test_it_steps_aside_for_emergency_cushions_reader(): void
    {
        $this->account('Ally Savings', AccountType::Savings, 4200);
        DebtAccount::factory()->for($this->user)->create(['apr_pct' => 24, 'balance' => 3000]);

        $this->assertNull($this->nudgeFrom(app(SavingsWithoutGoalRule::class)));
    }

    public function test_the_account_tier_goes_with_accounts_off(): void
    {
        $this->account('Ally Savings', AccountType::Savings, 4200);
        $this->user->settings()->create(['accounts_enabled' => false]);
        $this->user->unsetRelation('settings');

        $this->assertNull(app(SavingsWithoutGoalRule::class)->evaluate($this->user));
    }

    public function test_savings_re_arms_on_a_new_record_only(): void
    {
        $rule = app(SavingsWithoutGoalRule::class);
        $first = $this->account('Ally Savings', AccountType::Savings, 4200);
        $answered = $this->nudgeFrom($rule)->context;

        $this->assertFalse($rule->rearms($this->nudgeFrom($rule), $answered));

        $this->account('CD', AccountType::Savings, 10000);
        $this->assertTrue($rule->rearms($this->nudgeFrom($rule), $answered));
        $this->assertFalse($rule->rearms($this->nudgeFrom($rule), []), 'An old context is no reason.');
        $this->assertNotNull($first);
    }

    // ---- retirement-unplanned ---------------------------------------------

    public function test_a_retirement_line_with_money_on_it_is_named(): void
    {
        $line = Category::factory()->for($this->user)->transfer()->create(['name' => '401(k)']);
        TrackingEntry::factory()->for($this->user)->for($line)->create([
            'year' => now()->year, 'month' => 1, 'amount' => 500,
        ]);

        $nudge = $this->nudgeFrom(app(RetirementUnplannedRule::class));

        $this->assertSame('Your budget pays into “401(k)”, but retirement is not set up', $nudge->title);
        $this->assertSame(route('retirement.accounts'), $nudge->ctaUrl);
    }

    public function test_an_investment_account_is_asked_about_not_assumed(): void
    {
        $this->account('Fidelity', AccountType::Investment, 30000);

        $nudge = $this->nudgeFrom(app(RetirementUnplannedRule::class));

        $this->assertSame('Is Fidelity for retirement?', $nudge->title);
    }

    public function test_the_retirement_line_outranks_the_account(): void
    {
        $this->account('Fidelity', AccountType::Investment, 30000);
        $line = Category::factory()->for($this->user)->transfer()->create(['name' => 'Roth IRA']);
        Budget::factory()->for($this->user)->for($line)->create(['year' => now()->year, 'amount' => 6000]);

        $this->assertSame(['category:'.$line->id], $this->nudgeFrom(app(RetirementUnplannedRule::class))->context['records']);
    }

    public function test_an_unused_line_is_not_evidence(): void
    {
        Category::factory()->for($this->user)->transfer()->create(['name' => 'Retirement']);

        $this->assertNull($this->nudgeFrom(app(RetirementUnplannedRule::class)));
    }

    public function test_a_retirement_account_or_plan_quiets_it(): void
    {
        $this->account('Fidelity', AccountType::Investment, 30000);
        $rule = app(RetirementUnplannedRule::class);

        RetirementPlan::factory()->for($this->user)->create();
        $this->assertNull($this->nudgeFrom($rule));

        RetirementPlan::query()->delete();
        RetirementAccount::factory()->for($this->user)->create();
        $this->assertNull($this->nudgeFrom($rule));
    }

    // ---- debt-without-asset -----------------------------------------------

    public function test_a_mortgage_with_no_home_lands_on_its_modal(): void
    {
        $debt = DebtAccount::factory()->for($this->user)->create(['name' => 'Chase Mortgage', 'balance' => 250000, 'apr_pct' => 6]);

        $nudge = $this->nudgeFrom(app(DebtWithoutAssetRule::class));

        $this->assertSame('Net worth counts Chase Mortgage but not what it paid for', $nudge->title);
        $this->assertSame(Arrival::url(route('debt-advisor.debts'), 'debt-without-asset', $debt->id, 'asset'), $nudge->ctaUrl);

        $this->get($nudge->ctaUrl)
            ->assertOk()
            ->assertSee('data-guidance-arrival="asset"', false)
            ->assertSee('id="guidanceArrivalNote"', false);
    }

    public function test_the_line_that_pays_it_counts_as_its_name(): void
    {
        $line = Category::factory()->for($this->user)->create(['name' => 'Car Payment']);
        DebtAccount::factory()->for($this->user)->create(['name' => 'Honda', 'category_id' => $line->id, 'apr_pct' => 5]);

        $this->assertNotNull($this->nudgeFrom(app(DebtWithoutAssetRule::class)));
    }

    public function test_an_unsecured_debt_or_one_with_its_asset_is_left_alone(): void
    {
        DebtAccount::factory()->for($this->user)->create(['name' => 'Visa', 'apr_pct' => 20]);
        $home = Asset::query()->forceCreate(['user_id' => $this->user->id, 'name' => 'Home', 'kind' => 'home', 'value' => 400000]);
        DebtAccount::factory()->for($this->user)->create(['name' => 'Mortgage', 'asset_id' => $home->id, 'apr_pct' => 6]);

        $this->assertNull($this->nudgeFrom(app(DebtWithoutAssetRule::class)));
    }

    public function test_several_loans_highlight_their_rows(): void
    {
        DebtAccount::factory()->for($this->user)->create(['name' => 'Mortgage', 'apr_pct' => 6]);
        DebtAccount::factory()->for($this->user)->create(['name' => 'Auto Loan', 'apr_pct' => 5]);

        $nudge = $this->nudgeFrom(app(DebtWithoutAssetRule::class));

        $this->assertSame('Net worth counts 2 home or car loans but not what they paid for', $nudge->title);
        $this->get($nudge->ctaUrl)
            ->assertOk()
            ->assertSee('data-guidance-arrival-strip', false)
            ->assertSee('class="table-warning"', false);
    }

    // -----------------------------------------------------------------------

    private function account(string $name, AccountType $type, float $balance): Account
    {
        return Account::factory()->for($this->user)->create([
            'name' => $name, 'type' => $type, 'starting_balance' => $balance,
        ]);
    }

    private function nudgeFrom(GuidanceRule $rule): ?Nudge
    {
        return $rule->dormantReason($this->user) === null
            ? $rule->evaluate($this->user)
            : null;
    }
}
