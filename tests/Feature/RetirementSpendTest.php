<?php

namespace Tests\Feature;

use App\Enums\CashFlow;
use App\Enums\SpendingStyle;
use App\Models\Budget;
use App\Models\Category;
use App\Models\DebtAccount;
use App\Models\RetirementAccount;
use App\Models\RetirementPlan;
use App\Models\TrackingEntry;
use App\Models\User;
use App\Support\RetirementSpendDerivation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class RetirementSpendTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->signIn();
        RetirementPlan::factory()->for($this->user)->create([
            'birth_date' => '1986-01-15',
            'target_retirement_age' => 65,
            'life_expectancy' => 90,
        ]);
    }

    private function category(string $name, SpendingStyle $style = SpendingStyle::Fixed): Category
    {
        return Category::factory()->for($this->user)->create([
            'name' => $name,
            'group_name' => $name,
            'cash_flow' => CashFlow::Expense,
            'show_as' => $style,
        ]);
    }

    /**
     * The browser's half of a worksheet commit: the rows staged on the model
     * form, and the figure it pushed onto the spend handle posted alongside
     * them. The endpoint ignores that figure in favor of the rows' own sum —
     * see test_a_staged_worksheet_ignores_the_posted_total — so it is sent
     * here exactly as retirement-spend.js sends it rather than being trusted.
     *
     * @param  list<array{group: string, planned: float|int}>  $rows
     */
    private function stageWorksheet(
        array $rows,
        string $source = 'manual',
        ?int $sourceYear = null,
        float $growth = 2.5,
        array $extra = [],
    ): TestResponse {
        return $this->put('/retirement/model', $extra + [
            'retirement_spend_monthly' => array_sum(array_column($rows, 'planned')),
            'source' => $source,
            'source_year' => $sourceYear,
            'spend_growth_pct' => $growth,
            'rows' => $rows,
        ]);
    }

    /**
     * Tracked spending wins over a budget, because a budget is an intention
     * and retirement has to be planned against what really happens.
     */
    public function test_the_estimate_prefers_tracked_spending_over_the_budget(): void
    {
        $housing = $this->category('Housing');

        Budget::factory()->for($this->user)->create([
            'category_id' => $housing->id, 'year' => now()->year, 'amount' => 12000,
        ]);

        foreach ([1, 2, 3] as $month) {
            TrackingEntry::factory()->for($this->user)->create([
                'category_id' => $housing->id, 'year' => now()->year,
                'month' => $month, 'amount' => 2000,
            ]);
        }

        $seed = $this->getJson('/retirement/spend/estimate')->assertOk()->json();

        $this->assertSame(RetirementSpendDerivation::SOURCE_TRACKED, $seed['source']);
        $this->assertSame(now()->year, $seed['source_year']);
        // Three months at $2,000 is a $2,000 rate, not $500 — a partial year is
        // scaled by the months the year has tracked, never divided by twelve.
        $this->assertSame(2000.0, (float) $seed['rows'][0]['today']);
        // Nothing has been decided yet, so the plan opens on today's figure.
        $this->assertSame(2000.0, (float) $seed['rows'][0]['planned']);
    }

    /**
     * A group that spends in only some of the year's tracked months is spread
     * over all of them. Dividing it by its own months read three $3,000 trips
     * as a $3,000-a-month habit and planned retirement at four times the cost.
     */
    public function test_a_group_that_spends_in_a_few_months_is_spread_over_the_tracked_year(): void
    {
        $housing = $this->category('Housing');
        $travel = $this->category('Travel');
        $year = now()->year - 1;

        foreach (range(1, 12) as $month) {
            TrackingEntry::factory()->for($this->user)->create([
                'category_id' => $housing->id, 'year' => $year, 'month' => $month, 'amount' => 2000,
            ]);
        }

        foreach ([3, 7, 12] as $month) {
            TrackingEntry::factory()->for($this->user)->create([
                'category_id' => $travel->id, 'year' => $year, 'month' => $month, 'amount' => 3000,
            ]);
        }

        $rows = collect($this->getJson('/retirement/spend/estimate')->assertOk()->json('rows'))
            ->keyBy('group');

        $this->assertSame(2000.0, (float) $rows['Housing']['today']);
        $this->assertSame(750.0, (float) $rows['Travel']['today']);
    }

    /**
     * The month under way is still filling, so it counts as at least a usual
     * month: read as a whole one, $300 entered by the 10th pulled a $2,000
     * rate down until the month ended. A payment above the usual still counts.
     */
    public function test_the_month_under_way_counts_as_at_least_a_usual_month(): void
    {
        $this->travelTo('2026-05-10 12:00:00');
        $housing = $this->category('Housing');
        $insurance = $this->category('Insurance');
        $card = $this->category('Card');

        foreach ([1, 2, 3, 4] as $month) {
            TrackingEntry::factory()->for($this->user)->create([
                'category_id' => $card->id, 'year' => 2026, 'month' => $month, 'amount' => 100,
            ]);
            TrackingEntry::factory()->for($this->user)->create([
                'category_id' => $housing->id, 'year' => 2026, 'month' => $month, 'amount' => 2000,
            ]);
        }
        foreach ([[$housing, 300], [$insurance, 1500], [$card, 0]] as [$category, $amount]) {
            TrackingEntry::factory()->for($this->user)->create([
                'category_id' => $category->id, 'year' => 2026, 'month' => 5, 'amount' => $amount,
            ]);
        }

        $rows = collect($this->getJson('/retirement/spend/estimate')->assertOk()->json('rows'))
            ->keyBy('group');

        $this->assertSame(2000.0, (float) $rows['Housing']['today']);
        $this->assertSame(300.0, (float) $rows['Insurance']['today']);
        // An entry of $0 is an answer: nothing more is expected of it this month.
        $this->assertSame(80.0, (float) $rows['Card']['today']);
    }

    public function test_the_estimate_falls_back_to_the_budget_when_nothing_is_tracked(): void
    {
        $food = $this->category('Food');

        Budget::factory()->for($this->user)->create([
            'category_id' => $food->id, 'year' => now()->year, 'amount' => 9000,
        ]);

        $seed = $this->getJson('/retirement/spend/estimate')->assertOk()->json();

        $this->assertSame(RetirementSpendDerivation::SOURCE_BUDGET, $seed['source']);
        $this->assertSame(750.0, (float) $seed['rows'][0]['today']);
    }

    /**
     * No figures anywhere is not a failure state. The groups still carry the
     * shape of this person's spending, which is most of what the modal asks
     * about, so they are offered at zero rather than withheld.
     */
    public function test_the_estimate_offers_the_groups_with_no_figures_at_all(): void
    {
        $this->category('Travel');

        $seed = $this->getJson('/retirement/spend/estimate')->assertOk()->json();

        $this->assertSame(RetirementSpendDerivation::SOURCE_MANUAL, $seed['source']);
        $this->assertNull($seed['source_year']);
        $this->assertSame('Travel', $seed['rows'][0]['group']);
        $this->assertSame(0.0, (float) $seed['rows'][0]['today']);
        $this->assertSame(0.0, (float) $seed['rows'][0]['planned']);
    }

    /**
     * groupSpend() drops a group entirely when it carried no money in the
     * winning source, rather than showing it at zero. other_groups is the way
     * back to it, and it must name only what was actually left out.
     */
    public function test_a_group_with_no_money_in_the_winning_source_is_offered_separately(): void
    {
        $housing = $this->category('Housing');
        $this->category('Travel');

        foreach ([1, 2, 3] as $month) {
            TrackingEntry::factory()->for($this->user)->create([
                'category_id' => $housing->id, 'year' => now()->year,
                'month' => $month, 'amount' => 2000,
            ]);
        }

        $seed = $this->getJson('/retirement/spend/estimate')->assertOk()->json();

        $this->assertSame(['Housing'], array_column($seed['rows'], 'group'));
        $this->assertSame(['Travel'], $seed['other_groups']);
    }

    public function test_the_estimate_carries_the_inflation_rate_and_horizon(): void
    {
        $this->category('Housing');

        $plan = RetirementPlan::first();
        $plan->forceFill(['spend_growth_pct' => 3.25])->save();

        $seed = $this->getJson('/retirement/spend/estimate')->assertOk()->json();

        $this->assertSame(3.25, (float) $seed['spend_growth_pct']);
        $this->assertGreaterThan(0, $seed['months_to_retirement']);
    }

    public function test_a_discretionary_group_carries_a_reason_but_no_override(): void
    {
        $this->category('Fun', SpendingStyle::Discretionary);
        $this->category('Rent');

        $seed = $this->getJson('/retirement/spend/estimate')->assertOk()->json();
        $rows = collect($seed['rows'])->keyBy('group');

        // A reason to reconsider the figure, but the figure itself is
        // untouched — a suggestion only ever nudges, it never decides.
        $this->assertSame($rows['Fun']['today'], $rows['Fun']['planned']);
        $this->assertNotNull($rows['Fun']['reason']);
        $this->assertNull($rows['Rent']['reason']);
    }

    /**
     * The nicest use of an existing seam in this build: the budget-category
     * link on a debt already tells the app which spending stops, and when.
     */
    public function test_a_group_funding_a_debt_that_clears_first_defaults_to_zero(): void
    {
        $mortgage = $this->category('Mortgage');
        $card = $this->category('Cards');

        // Clears long before 2051: $12,000 at 0% paying $500 a month is 2 years.
        DebtAccount::factory()->for($this->user)->create([
            'name' => 'Mortgage', 'category_id' => $mortgage->id,
            'balance' => 12000, 'apr_pct' => 0, 'minimum_payment' => 500,
        ]);

        // Never clears: $20,000 at 24% accrues exactly the $400 the minimum
        // pays, so the balance stands still forever. The distinction matters
        // because the calculator's series simply *stops* at its month cap, and
        // a missing year must not read as a debt that went away.
        DebtAccount::factory()->for($this->user)->create([
            'name' => 'Store card', 'category_id' => $card->id,
            'balance' => 20000, 'apr_pct' => 24, 'minimum_payment' => 400,
        ]);

        $seed = $this->getJson('/retirement/spend/estimate')->assertOk()->json();
        $rows = collect($seed['rows'])->keyBy('group');

        $this->assertSame(0.0, (float) $rows['Mortgage']['planned']);
        $this->assertStringContainsString('Mortgage', $rows['Mortgage']['reason']);
        $this->assertSame($rows['Cards']['today'], $rows['Cards']['planned']);
        $this->assertNull($rows['Cards']['reason']);
    }

    public function test_committing_stores_the_figure_and_its_working(): void
    {
        $this->category('Housing');
        $this->category('Commute');

        $this->stageWorksheet([
            ['group' => 'Housing', 'planned' => 2000],
            ['group' => 'Commute', 'planned' => 0],
            ['group' => 'Health', 'planned' => 450],
        ], 'tracked', 2025, 3)->assertRedirect('/retirement');

        $plan = RetirementPlan::first();

        $this->assertSame('2450.00', $plan->retirement_spend_monthly);
        $this->assertSame('3.0000', $plan->spend_growth_pct);

        $derivation = $plan->spendDerivation();
        $this->assertTrue($derivation->isDerived());
        $this->assertSame(2025, $derivation->sourceYear);
        $this->assertSame(2450.0, $derivation->total());
        $this->assertCount(3, $derivation->rows);
    }

    /**
     * Reopening finds the user's own answers, not the seeds again — otherwise
     * a revision starts from scratch every time.
     */
    public function test_reopening_the_estimate_keeps_the_answers_already_given(): void
    {
        $this->category('Commute');

        $this->stageWorksheet([['group' => 'Commute', 'planned' => 0]])
            ->assertRedirect('/retirement');

        $seed = $this->getJson('/retirement/spend/estimate')->assertOk()->json();

        $this->assertSame(0.0, (float) $seed['rows'][0]['planned']);
    }

    /**
     * Today's figure always comes from the data, never from the stored blob:
     * the money moved on, and reopening on last year's costs beside this
     * year's decisions is how this would quietly go stale without saying so.
     * The user's own planned figure is a decision, not a fact about the data,
     * so it survives that refresh untouched.
     */
    public function test_reopening_refreshes_today_while_keeping_the_plan(): void
    {
        $food = $this->category('Food');

        $this->stageWorksheet([['group' => 'Food', 'planned' => 125]]);

        Budget::factory()->for($this->user)->create([
            'category_id' => $food->id, 'year' => now()->year, 'amount' => 12000,
        ]);

        $seed = $this->getJson('/retirement/spend/estimate')->assertOk()->json();

        $this->assertSame(1000.0, (float) $seed['rows'][0]['today']);
        $this->assertSame(125.0, (float) $seed['rows'][0]['planned']);
    }

    /**
     * The total is recomputed from the rows and never taken from the request,
     * so a page that miscounts cannot write a figure the rows disagree with.
     */
    public function test_a_posted_total_is_ignored(): void
    {
        $this->category('Housing');

        $this->stageWorksheet(
            [['group' => 'Housing', 'planned' => 1200]],
            extra: ['retirement_spend_monthly' => 999999],
        )->assertRedirect('/retirement');

        $this->assertSame('1200.00', RetirementPlan::first()->retirement_spend_monthly);
    }

    /**
     * The unified commit writes only the halves that moved, and this is the
     * reason it has to: committing a spend clears the worksheet's working, so a
     * save that touched only the contribution handle would destroy a derivation
     * the reader never asked to replace.
     */
    public function test_a_commit_that_does_not_move_the_spend_keeps_the_derivation(): void
    {
        $this->category('Housing');
        RetirementAccount::factory()->for($this->user)->create(['monthly_contribution' => 300]);

        $this->stageWorksheet([['group' => 'Housing', 'planned' => 1200]], 'tracked', 2025);

        $stored = RetirementPlan::first()->retirement_spend_monthly;

        $this->put('/retirement/model', [
            'monthly_contribution' => 900,
            'retirement_spend_monthly' => $stored,
        ])->assertRedirect('/retirement');

        $this->assertSame('900.00', RetirementAccount::first()->monthly_contribution);
        $this->assertTrue(RetirementPlan::first()->spendDerivation()->isDerived());
    }

    public function test_the_slider_commit_clears_a_stale_derivation(): void
    {
        $this->category('Housing');

        $this->stageWorksheet([['group' => 'Housing', 'planned' => 1200]], 'tracked', 2025);

        $this->assertTrue(RetirementPlan::first()->spendDerivation()->isDerived());

        $this->put('/retirement/model', ['retirement_spend_monthly' => 5000])
            ->assertRedirect('/retirement');

        $plan = RetirementPlan::first();
        $this->assertSame('5000.00', $plan->retirement_spend_monthly);
        $this->assertFalse($plan->spendDerivation()->isDerived());
    }

    public function test_an_out_of_range_inflation_rate_is_rejected(): void
    {
        $this->from('/retirement')
            ->stageWorksheet([['group' => 'Housing', 'planned' => 100]], growth: 999)
            ->assertSessionHasErrors('spend_growth_pct');

        $this->assertNull(RetirementPlan::first()->retirement_spend_monthly);
    }

    /**
     * The worksheet writes nothing of its own any more. It used to post a PUT
     * that redirected, and the redirect reset the contribution handle — so a
     * reader who had placed that handle and then opened the worksheet lost it
     * without being told, which is the very defect the unified commit exists to
     * fix, surviving in a third door.
     */
    public function test_the_worksheet_no_longer_has_a_write_endpoint_of_its_own(): void
    {
        $this->put('/retirement/spend/estimate', [
            'source' => 'manual',
            'spend_growth_pct' => 2.5,
            'rows' => [['group' => 'Housing', 'planned' => 1200]],
        ])->assertMethodNotAllowed();

        $this->assertNull(RetirementPlan::first()->retirement_spend_monthly);
    }

    /**
     * Both handles in one write, which is the whole reason the worksheet stages
     * rather than saving: the contribution the reader had dragged to survives
     * the worksheet instead of being reset by its redirect.
     */
    public function test_a_staged_worksheet_commits_beside_the_contribution(): void
    {
        $this->category('Housing');
        RetirementAccount::factory()->for($this->user)->create(['monthly_contribution' => 300]);

        $this->stageWorksheet(
            [['group' => 'Housing', 'planned' => 1800]],
            'tracked',
            2025,
            3.5,
            ['monthly_contribution' => 900],
        )->assertRedirect('/retirement');

        $plan = RetirementPlan::first();

        $this->assertSame('900.00', RetirementAccount::first()->monthly_contribution);
        $this->assertSame('1800.00', $plan->retirement_spend_monthly);
        $this->assertSame('3.5000', $plan->spend_growth_pct);
        $this->assertTrue($plan->spendDerivation()->isDerived());
    }

    /**
     * The rows beat the handle. They are the same figure in practice — the
     * browser pushes their sum onto the slider — but the stored figure has to
     * be the one its own rows add up to, which is the estimator's standing rule
     * carried across to the endpoint that inherited it.
     */
    public function test_a_staged_worksheet_ignores_the_posted_total(): void
    {
        $this->category('Housing');

        $this->stageWorksheet(
            [['group' => 'Housing', 'planned' => 1200]],
            extra: ['retirement_spend_monthly' => 999999],
        )->assertRedirect('/retirement');

        $this->assertSame('1200.00', RetirementPlan::first()->retirement_spend_monthly);
    }

    /**
     * A worksheet is a change to the spend half whatever the total does: it
     * rewrites the rows, the built-at date the staleness rule reads, and the
     * inflation rate. Retyping only the rate would otherwise be waved through
     * as "Nothing to change."
     */
    public function test_a_worksheet_that_only_moves_the_inflation_rate_is_still_a_change(): void
    {
        $this->category('Housing');

        $this->stageWorksheet([['group' => 'Housing', 'planned' => 1200]], 'tracked', 2025, 2.5);
        $this->assertSame('2.5000', RetirementPlan::first()->spend_growth_pct);

        $this->stageWorksheet([['group' => 'Housing', 'planned' => 1200]], 'tracked', 2025, 4)
            ->assertSessionHas('status', 'Retirement spending saved.');

        $plan = RetirementPlan::first();
        $this->assertSame('4.0000', $plan->spend_growth_pct);
        $this->assertSame('1200.00', $plan->retirement_spend_monthly);
    }

    /**
     * The modal must not warn about losing working it is in the middle of
     * replacing — that sentence would talk the reader out of the better figure.
     */
    public function test_the_preview_says_a_staged_worksheet_replaces_rather_than_discards(): void
    {
        $this->category('Housing');
        $this->stageWorksheet([['group' => 'Housing', 'planned' => 1200]], 'tracked', 2025, 2.5);

        $slider = $this->getJson('/retirement/model/preview?retirement_spend_monthly=4000')
            ->assertOk()->json('spend');

        $this->assertTrue($slider['clears_derivation']);
        $this->assertFalse($slider['from_worksheet']);
        $this->assertFalse($slider['growth']['changed']);

        $worksheet = $this->getJson(
            '/retirement/model/preview?retirement_spend_monthly=4000&spend_source=worksheet&spend_growth_pct=3.5'
        )->assertOk()->json('spend');

        $this->assertFalse($worksheet['clears_derivation']);
        $this->assertTrue($worksheet['from_worksheet']);
        $this->assertTrue($worksheet['growth']['changed']);
        $this->assertSame(2.5, $worksheet['growth']['from']);
        $this->assertSame(3.5, $worksheet['growth']['to']);
    }

    public function test_another_users_spending_is_not_visible(): void
    {
        $other = User::factory()->create();
        $theirs = Category::factory()->for($other)->create([
            'name' => 'Theirs', 'group_name' => 'Theirs', 'cash_flow' => CashFlow::Expense,
        ]);
        Budget::factory()->for($other)->create([
            'category_id' => $theirs->id, 'year' => now()->year, 'amount' => 60000,
        ]);

        $seed = $this->getJson('/retirement/spend/estimate')->assertOk()->json();

        $this->assertSame([], $seed['rows']);
    }

    public function test_the_overview_offers_the_worksheet(): void
    {
        $this->get('/retirement')
            ->assertOk()
            ->assertSee('Work it out from my spending')
            ->assertSee('id="spendModal"', false);
    }

    /**
     * Each of the three things the Overview can say about the stored figure,
     * because the page renders them on different branches and only the first
     * is the state a fresh account is in. The middle one shipped broken for a
     * few minutes: an inline php directive written straight after a word
     * compiles to literal text, so the variable it assigns never exists and the
     * page 500s for anyone who has actually set a figure.
     */
    public function test_the_overview_describes_the_stored_spend_figure(): void
    {
        $plan = RetirementPlan::first();

        $this->get('/retirement')->assertOk()->assertSee('Nothing is saved yet');

        $plan->forceFill(['retirement_spend_monthly' => 5000])->save();

        $this->get('/retirement')
            ->assertOk()
            ->assertSee('You currently plan to spend')
            ->assertDontSee('worked out from');

        $this->category('Housing');
        $this->stageWorksheet([['group' => 'Housing', 'planned' => 1200]], 'tracked', 2025);

        $this->get('/retirement')->assertOk()->assertSee('worked out from 2025');
    }

    /** A row is a whole group, so the reason names what was marked when that is only part of it. */
    public function test_a_partly_discretionary_group_names_the_categories_that_are(): void
    {
        $this->category('Groceries')->update(['group_name' => 'Food']);
        $this->category('Restaurants', SpendingStyle::Discretionary)->update(['group_name' => 'Food']);
        $this->category('Fun', SpendingStyle::Discretionary);

        $rows = collect($this->getJson('/retirement/spend/estimate')->assertOk()->json('rows'))->keyBy('group');

        $this->assertStringStartsWith('You marked Restaurants discretionary, so that part', $rows['Food']['reason']);
        $this->assertStringStartsWith('You marked this discretionary', $rows['Fun']['reason']);
    }

    public function test_income_tax_is_left_out_because_the_plan_already_takes_its_own(): void
    {
        foreach (['Taxes' => 900, 'Property Tax' => 250] as $name => $amount) {
            $category = $this->category($name);
            $category->update(['group_name' => 'Taxes']);
            TrackingEntry::factory()->for($this->user)->for($category)->create(['year' => now()->year, 'month' => 1, 'amount' => $amount]);
        }

        $row = $this->getJson('/retirement/spend/estimate')->assertOk()->json('rows.0');
        $this->assertEquals(1150, $row['today']);
        $this->assertEquals(250, $row['planned']);
        $this->assertStringContainsString('Your plan already takes 15% tax', $row['reason']);
        $this->assertStringContainsString('so Taxes ($900.00 a month) need not be counted here', $row['reason']);

        // A plan that takes nothing off withdrawals leaves the row alone.
        RetirementPlan::query()->update(['retirement_tax_rate_pct' => 0]);
        $this->assertEquals(1150, $this->getJson('/retirement/spend/estimate')->json('rows.0.planned'));
    }

    /** Tracked in January of this year, in one group. */
    private function spend(string $group, array $categories): array
    {
        return collect($categories)->map(function (float $amount, string $name) use ($group) {
            $category = $this->category($name);
            $category->update(['group_name' => $group]);
            TrackingEntry::factory()->for($this->user)->for($category)->create(['year' => now()->year, 'month' => 1, 'amount' => $amount]);

            return $category;
        })->all();
    }

    /** Two years of payments at 0%, long before the plan retires. */
    private function clearingDebt(string $name, Category $category, array $attributes = []): DebtAccount
    {
        return DebtAccount::factory()->for($this->user)->create($attributes + [
            'name' => $name, 'category_id' => $category->id, 'balance' => 12000, 'apr_pct' => 0, 'minimum_payment' => 500,
        ]);
    }

    public function test_a_cleared_debt_takes_out_its_own_payment_and_leaves_the_rest_of_the_group(): void
    {
        $housing = $this->spend('Housing', ['Mortgage payment' => 1100.0, 'Property Tax' => 300.0, 'Repairs' => 150.0]);
        $this->clearingDebt('Home loan', $housing['Mortgage payment']);

        $row = $this->getJson('/retirement/spend/estimate')->assertOk()->json('rows.0');

        $this->assertEquals(1550, $row['today']);
        $this->assertEquals(450, $row['planned']);
        $this->assertSame(
            'Home loan is scheduled to be paid off before you retire. That is $1,100.00 a month of this group, and the rest carries on.',
            $row['reason'],
        );
    }

    public function test_a_category_an_outliving_debt_is_also_paid_from_stays(): void
    {
        $loans = $this->spend('Loans', ['Loan payments' => 900.0]);
        $this->clearingDebt('Car', $loans['Loan payments']);
        // Accrues exactly what it pays, so it never clears.
        $this->clearingDebt('Store card', $loans['Loan payments'], ['balance' => 20000, 'apr_pct' => 24, 'minimum_payment' => 400]);

        $row = $this->getJson('/retirement/spend/estimate')->assertOk()->json('rows.0');

        $this->assertEquals(900, $row['planned']);
        $this->assertNull($row['reason']);
    }

    public function test_income_tax_and_a_cleared_debt_come_out_of_one_group_once_each(): void
    {
        $bills = $this->spend('Bills', ['Taxes' => 900.0, 'Car payment' => 400.0, 'Insurance' => 200.0]);
        $this->clearingDebt('Car', $bills['Car payment']);
        // A payment plan with the tax office, filed under the tax itself.
        $this->clearingDebt('Tax plan', $bills['Taxes']);

        $row = $this->getJson('/retirement/spend/estimate')->assertOk()->json('rows.0');

        $this->assertEquals(200, $row['planned']);
        $this->assertStringContainsString('Your plan already takes', $row['reason']);
        $this->assertStringContainsString('Car and Tax plan are scheduled to be paid off', $row['reason']);
    }
}
