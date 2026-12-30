<?php

namespace Tests\Feature;

use App\Enums\GivingAllocationMode;
use App\Enums\GivingCadence;
use App\Enums\GivingPoolSource;
use App\Giving\GivingPoolAdvisor;
use App\Giving\GivingYear;
use App\Models\Budget;
use App\Models\BudgetItem;
use App\Models\Category;
use App\Models\GivingAllocation;
use App\Models\GivingCause;
use App\Models\GivingPlan;
use App\Models\GivingPlanLine;
use App\Models\TrackingEntry;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * The giving tool's pages and writes — docs/giving-rules.md.
 */
class GivingTest extends TestCase
{
    use RefreshDatabase;

    private int $year;

    protected function setUp(): void
    {
        parent::setUp();
        $this->year = (int) now()->year;
    }

    private function budgetedUser(float $income = 80000): array
    {
        $user = $this->signIn();
        $paycheck = Category::factory()->income()->create(['user_id' => $user->id, 'name' => 'Paycheck']);
        $giving = Category::factory()->create(['user_id' => $user->id, 'name' => 'Gifts & Giving']);
        Budget::factory()->create(['user_id' => $user->id, 'category_id' => $paycheck->id, 'year' => $this->year, 'amount' => $income]);

        return [$user, $giving];
    }

    private function plan(User $user, float $pool, array $extra = []): GivingPlan
    {
        return GivingPlan::factory()->create(['user_id' => $user->id, 'year' => $this->year, 'pool_amount' => $pool] + $extra);
    }

    public function test_every_page_renders_without_a_plan_and_with_one(): void
    {
        [$user] = $this->budgetedUser();

        $this->get('/giving')->assertOk()->assertSee('No plan for '.$this->year.' yet');
        $this->get("/giving/{$this->year}/amount")->assertOk()
            ->assertSee('Your budgeted income for '.$this->year)
            ->assertSee('1.7%')->assertSee('a tithe');
        $this->get("/giving/{$this->year}/causes")->assertOk()->assertSee('No causes yet');

        $plan = $this->plan($user, 4000);
        $cause = GivingCause::factory()->create(['user_id' => $user->id, 'name' => 'Food Bank']);
        GivingAllocation::factory()->create(['giving_cause_id' => $cause->id, 'year' => $this->year, 'value' => 1000]);

        $this->get('/giving/'.$this->year)->assertOk()->assertSee('Food Bank')->assertSee('$3,000 of your plan is not given', false);
        $this->get("/giving/{$this->year}/causes")->assertOk()->assertSee('Food Bank');
        $this->assertSame(4000.0, (float) $plan->pool_amount);
    }

    public function test_a_share_of_budgeted_income_is_worked_out_by_the_server(): void
    {
        [$user, $giving] = $this->budgetedUser(80000);

        $this->put("/giving/{$this->year}/plan", [
            'pool_source' => 'income_share', 'base' => 'budget', 'pct' => '8', 'category_id' => $giving->id,
            // A posted pool figure is never trusted for a recipe the server can read.
            'pool_amount' => 1,
        ])->assertRedirect(route('giving.causes', $this->year));

        $plan = GivingPlan::query()->where('user_id', $user->id)->sole();
        $this->assertSame(6400.0, (float) $plan->pool_amount);
        $this->assertSame(GivingPoolSource::IncomeShare, $plan->pool_source);
        $this->assertEquals(['pct' => 8, 'base' => 'budget'], $plan->pool_derivation);
        $this->assertSame($giving->id, $plan->category_id);
    }

    public function test_a_share_of_gross_and_a_fixed_amount(): void
    {
        [$user] = $this->budgetedUser();

        $this->put("/giving/{$this->year}/plan", ['pool_source' => 'income_share', 'base' => 'gross', 'pct' => '10', 'gross' => '$95,000'])
            ->assertRedirect();
        $this->assertSame(9500.0, (float) GivingPlan::query()->sole()->pool_amount);

        $this->put("/giving/{$this->year}/plan", ['pool_source' => 'fixed', 'amount' => '2,500', 'base' => 'gross'])
            ->assertRedirect(route('giving.index', $this->year));
        $plan = GivingPlan::query()->sole();
        $this->assertSame(2500.0, (float) $plan->pool_amount);
        $this->assertNull($plan->pool_derivation);
    }

    public function test_a_recipe_that_cannot_be_read_is_refused_rather_than_guessed(): void
    {
        $this->signIn();

        $this->put("/giving/{$this->year}/plan", ['pool_source' => 'income_share', 'base' => 'budget', 'pct' => '5'])
            ->assertSessionHasErrors('base');
        $this->put("/giving/{$this->year}/plan", ['pool_source' => 'budget'])
            ->assertSessionHasErrors('category_id');
        $this->assertSame(0, GivingPlan::query()->count());
    }

    public function test_a_plan_cannot_link_another_users_line_or_an_income_line(): void
    {
        [, $giving] = $this->budgetedUser();
        $income = Category::query()->where('name', 'Paycheck')->sole();
        $foreign = Category::factory()->create();

        foreach ([$income->id, $foreign->id] as $id) {
            $this->put("/giving/{$this->year}/plan", ['pool_source' => 'fixed', 'amount' => '100', 'category_id' => $id])
                ->assertSessionHasErrors('category_id');
        }
        $this->put("/giving/{$this->year}/plan", ['pool_source' => 'fixed', 'amount' => '100', 'category_id' => $giving->id])
            ->assertSessionHasNoErrors();
    }

    public function test_the_grid_autosaves_and_answers_with_the_recomputed_year(): void
    {
        [$user] = $this->budgetedUser();
        $this->plan($user, 1000);
        $cause = GivingCause::factory()->create(['user_id' => $user->id]);
        $url = "/giving/{$this->year}/allocations/{$cause->id}";

        $this->putJson($url, ['value' => '50'])->assertOk()
            ->assertJsonPath('allocation.value', '50.00')
            ->assertJsonPath('summary.allocated', 50)
            ->assertJsonPath('summary.state', 'under');

        $this->putJson($url, ['cadence' => 'monthly'])->assertOk()
            ->assertJsonPath('summary.rows.'.$cause->id.'.annual', 600)
            ->assertJsonPath('summary.rows.'.$cause->id.'.share', 60);

        // Over the plan is a save like any other: the over-plan rule.
        $this->putJson($url, ['value' => '200'])->assertOk()
            ->assertJsonPath('summary.state', 'over')
            ->assertJsonPath('summary.over', 1400);

        // An emptied cell takes the cause out of this year and keeps the cause.
        $this->putJson($url, ['value' => null])->assertOk()->assertJsonPath('allocation', null);
        $this->assertSame(0, GivingAllocation::query()->count());
        $this->assertTrue($cause->fresh() !== null);
    }

    public function test_switching_between_dollars_and_percent_keeps_the_years_figure(): void
    {
        [$user] = $this->budgetedUser();
        $this->plan($user, 2000);
        $cause = GivingCause::factory()->create(['user_id' => $user->id]);
        GivingAllocation::factory()->create(['giving_cause_id' => $cause->id, 'year' => $this->year, 'value' => 500]);
        $url = "/giving/{$this->year}/allocations/{$cause->id}";

        $this->putJson($url, ['mode' => 'percent'])->assertOk()
            ->assertJsonPath('allocation.value', '25.00')
            ->assertJsonPath('summary.rows.'.$cause->id.'.annual', 500);

        $this->putJson($url, ['mode' => 'amount'])->assertOk()
            ->assertJsonPath('allocation.value', '500.00')
            ->assertJsonPath('allocation.cadence', 'annual');

        $this->putJson($url, ['mode' => 'percent', 'value' => '140'])->assertUnprocessable();
    }

    public function test_another_users_cause_is_not_found(): void
    {
        $this->budgetedUser();
        $foreign = GivingCause::factory()->create();

        $this->putJson("/giving/{$this->year}/allocations/{$foreign->id}", ['value' => '5'])->assertNotFound();
        $this->put("/giving-causes/{$foreign->id}", ['name' => 'Mine now', 'kind' => 'charity'])->assertNotFound();
        $this->delete("/giving-causes/{$foreign->id}")->assertNotFound();
    }

    public function test_causes_are_created_named_archived_and_deleted(): void
    {
        [$user] = $this->budgetedUser();

        $this->post('/giving-causes', ['name' => 'Parish', 'kind' => 'worship'])->assertRedirect();
        $this->post('/giving-causes', ['name' => 'Parish', 'kind' => 'worship'])->assertSessionHasErrors('name');
        $cause = GivingCause::query()->sole();
        $this->assertSame($user->id, $cause->user_id);

        // Archived with nothing this year: gone from the year's list. With an
        // amount this year: still listed, so archiving never hides money.
        $this->put("/giving-causes/{$cause->id}", ['archived' => 1])->assertRedirect();
        $this->get("/giving/{$this->year}/causes")->assertOk()->assertDontSee('Parish');
        GivingAllocation::factory()->create(['giving_cause_id' => $cause->id, 'year' => $this->year]);
        $this->get("/giving/{$this->year}/causes")->assertOk()->assertSee('Parish')->assertSee('archived');

        $this->delete("/giving-causes/{$cause->id}")->assertRedirect();
        $this->assertSame(0, GivingAllocation::query()->count());
    }

    public function test_set_as_my_budget_writes_the_line_and_refuses_an_itemized_one(): void
    {
        [$user, $giving] = $this->budgetedUser();
        $this->plan($user, 3000, ['category_id' => $giving->id]);
        $line = Budget::factory()->create(['user_id' => $user->id, 'category_id' => $giving->id, 'year' => $this->year, 'amount' => 1200, 'note' => 'kept']);

        $this->get('/giving/'.$this->year)->assertOk()->assertSee('Set as my budget')->assertSee('$1,800', false);

        $this->put("/giving/{$this->year}/budget")->assertRedirect();
        $this->assertSame(3000.0, (float) $line->fresh()->amount);
        $this->assertSame('kept', $line->fresh()->note);
        $this->get('/giving/'.$this->year)->assertOk()->assertSee('Your budget and your plan agree');

        BudgetItem::query()->create(['budget_id' => $line->id, 'name' => 'Parish', 'amount' => 3000]);
        $line->update(['amount' => 3000]);
        GivingPlan::query()->sole()->update(['pool_amount' => 3500]);
        $this->put("/giving/{$this->year}/budget")->assertSessionHasErrors('budget');
        $this->assertSame(3000.0, (float) $line->fresh()->amount);
    }

    public function test_the_two_over_plan_moves(): void
    {
        [$user] = $this->budgetedUser();
        $plan = $this->plan($user, 1000, ['pool_source' => GivingPoolSource::IncomeShare, 'pool_derivation' => ['pct' => 1.25, 'base' => 'budget']]);
        $a = GivingCause::factory()->create(['user_id' => $user->id]);
        $b = GivingCause::factory()->create(['user_id' => $user->id]);
        GivingAllocation::factory()->create(['giving_cause_id' => $a->id, 'year' => $this->year, 'value' => 900]);
        GivingAllocation::factory()->create(['giving_cause_id' => $b->id, 'year' => $this->year, 'mode' => GivingAllocationMode::Percent, 'value' => 50]);

        $this->get('/giving/'.$this->year)->assertOk()->assertSee('Over plan by')->assertSee('Scale every cause to fit');

        $this->put("/giving/{$this->year}/fit")->assertRedirect();
        $this->assertSame(642.9, (float) GivingAllocation::query()->where('giving_cause_id', $a->id)->sole()->value);
        $this->assertSame(35.71, (float) GivingAllocation::query()->where('giving_cause_id', $b->id)->sole()->value);
        // The once-a-year dollar row took the rounding remainder: on the plan exactly.
        $this->get('/giving/'.$this->year)->assertOk()->assertSee('Your plan is fully allocated');

        GivingAllocation::query()->where('giving_cause_id', $a->id)->update(['value' => 1500]);
        $this->put("/giving/{$this->year}/plan/raise")->assertRedirect();
        $plan->refresh();
        $this->assertSame(1857.1, round((float) $plan->pool_amount, 1));
        $this->assertSame(GivingPoolSource::Fixed, $plan->pool_source);
    }

    public function test_the_overview_offers_the_recipe_again_when_the_budget_moves(): void
    {
        [$user] = $this->budgetedUser(80000);
        $this->plan($user, 4000, ['pool_source' => GivingPoolSource::IncomeShare, 'pool_derivation' => ['pct' => 5, 'base' => 'budget']]);

        $this->get('/giving/'.$this->year)->assertOk()->assertDontSee('Your budget has changed');
        Budget::query()->where('amount', 80000)->update(['amount' => 90000]);
        $this->get('/giving/'.$this->year)->assertOk()->assertSee('Your budget has changed')->assertSee('$4,500', false);

        $this->put("/giving/{$this->year}/plan/refresh")->assertRedirect();
        $this->assertSame(4500.0, (float) GivingPlan::query()->sole()->pool_amount);
    }

    public function test_a_new_year_starts_from_the_last_and_never_overwrites(): void
    {
        [$user, $giving] = $this->budgetedUser(80000);
        $last = $this->year - 1;
        GivingPlan::factory()->create(['user_id' => $user->id, 'year' => $last, 'pool_amount' => 3000,
            'pool_source' => GivingPoolSource::IncomeShare, 'pool_derivation' => ['pct' => 5, 'base' => 'budget'], 'category_id' => $giving->id]);
        $kept = GivingCause::factory()->create(['user_id' => $user->id, 'name' => 'Kept']);
        $gone = GivingCause::factory()->create(['user_id' => $user->id, 'name' => 'Gone', 'archived_at' => now()]);
        GivingAllocation::factory()->create(['giving_cause_id' => $kept->id, 'year' => $last, 'value' => 40, 'cadence' => GivingCadence::Monthly]);
        GivingAllocation::factory()->create(['giving_cause_id' => $gone->id, 'year' => $last, 'value' => 99]);

        $this->get('/giving/'.$this->year)->assertOk()->assertSee('Start '.$this->year.' from '.$last);
        $this->post("/giving/{$this->year}/copy")->assertRedirect(route('giving.index', $this->year));

        // The recipe is re-read for the new year: 5% of this year's $80,000.
        $this->assertSame(4000.0, (float) GivingPlan::query()->where('year', $this->year)->sole()->pool_amount);
        $copied = GivingAllocation::query()->where('year', $this->year)->get();
        $this->assertCount(1, $copied);
        $this->assertSame(GivingCadence::Monthly, $copied->first()->cadence);

        $this->post("/giving/{$this->year}/copy")->assertSessionHasErrors('copy');
        $this->assertSame(1, GivingPlan::query()->where('year', $this->year)->count());
    }

    public function test_the_how_much_step_reports_what_was_given_last_year(): void
    {
        [$user, $giving] = $this->budgetedUser();
        $paycheck = Category::query()->where('name', 'Paycheck')->sole();
        TrackingEntry::factory()->create(['user_id' => $user->id, 'category_id' => $paycheck->id, 'year' => $this->year - 1, 'month' => 1, 'amount' => 50000]);
        TrackingEntry::factory()->create(['user_id' => $user->id, 'category_id' => $giving->id, 'year' => $this->year - 1, 'month' => 1, 'amount' => 3050]);

        // The giving line is offered because its name says so, never saved silently.
        $this->get("/giving/{$this->year}/amount")->assertOk()
            ->assertSee('6.1%')->assertSee('what you gave in '.($this->year - 1));
        $this->assertSame(0, GivingPlan::query()->count());
    }

    /** @return array{User, Category, Category} a user with Tithe (main) and Donations, budgeted at 4,000 and 1,200 */
    private function twoLines(): array
    {
        $user = $this->signIn();
        $paycheck = Category::factory()->income()->create(['user_id' => $user->id, 'name' => 'Paycheck']);
        Budget::factory()->create(['user_id' => $user->id, 'category_id' => $paycheck->id, 'year' => $this->year, 'amount' => 60000]);
        $lines = [];
        foreach (['Tithe' => 4000, 'Donations' => 1200] as $name => $amount) {
            $lines[] = $line = Category::factory()->create(['user_id' => $user->id, 'name' => $name]);
            Budget::factory()->create(['user_id' => $user->id, 'category_id' => $line->id, 'year' => $this->year, 'amount' => $amount]);
        }

        return [$user, ...$lines];
    }

    private function savePlan(Category $main, array $lines, array $extra = []): TestResponse
    {
        return $this->put("/giving/{$this->year}/plan", $extra + [
            'pool_source' => 'fixed', 'amount' => '6000', 'category_id' => $main->id, 'lines' => $lines,
        ]);
    }

    /** @return array<string, float> the year's lines by name, with what is on none under '' */
    private function planned(): array
    {
        $lines = GivingYear::load($this->year)->lines;

        return array_filter(['' => $lines->offLine])
            + array_combine(array_map(fn ($l) => $l->category->name, $lines->lines), array_map(fn ($l) => $l->planned, $lines->lines));
    }

    public function test_an_extra_line_takes_its_share_and_the_main_line_the_rest(): void
    {
        [, $tithe, $donations] = $this->twoLines();

        foreach ([
            ['fixed', '$1,000', 1000.0],
            ['plan_share', '25%', 1500.0],
            ['income_share', '2', 1200.0],
            ['budget', '', 1200.0],
        ] as [$source, $value, $expected]) {
            $this->savePlan($tithe, [['category_id' => $donations->id, 'source' => $source, 'value' => $value]], ['base' => 'budget'])
                ->assertSessionHasNoErrors();
            $this->assertEquals(['Tithe' => 6000 - $expected, 'Donations' => $expected], $this->planned(), $source);
        }

        $this->assertSame(1, GivingPlanLine::query()->count());
        $this->get('/giving/'.$this->year)->assertOk()->assertSee('Donations')->assertSee('Held to its budget')->assertDontSee('Not on a line');
        $this->get("/giving/{$this->year}/amount")->assertOk()->assertSee('Add another line');
    }

    public function test_a_line_can_be_a_share_of_gross_income_under_a_fixed_plan(): void
    {
        [, $tithe, $donations] = $this->twoLines();
        $line = [['category_id' => $donations->id, 'source' => 'income_share', 'value' => '2']];

        $this->savePlan($tithe, $line, ['base' => 'gross'])->assertSessionHasErrors('gross');
        $this->savePlan($tithe, $line, ['base' => 'gross', 'gross' => '100,000'])->assertSessionHasNoErrors();
        $this->assertEquals(2000.0, $this->planned()['Donations']);
        $this->assertEquals(['base' => 'gross', 'gross' => 100000], GivingPlan::query()->sole()->pool_derivation);

        // Raising the plan makes it a fixed amount and keeps the income the line is read from.
        $this->put("/giving/{$this->year}/plan/raise")->assertRedirect();
        $this->assertEquals(['base' => 'gross', 'gross' => 100000], GivingPlan::query()->sole()->pool_derivation);
    }

    public function test_the_lines_cannot_come_to_more_than_the_plan(): void
    {
        [, $tithe, $donations] = $this->twoLines();

        $this->savePlan($tithe, [['category_id' => $donations->id, 'source' => 'fixed', 'value' => '6500']])->assertSessionHasErrors('lines');
        $this->savePlan($tithe, [['category_id' => $donations->id, 'source' => 'fixed', 'value' => '2500']],
            ['main_source' => 'budget'])->assertSessionHasErrors('lines');
        $this->savePlan($tithe, [['category_id' => $donations->id, 'source' => 'plan_share', 'value' => '140']])->assertSessionHasErrors('lines.0.value');
        $this->savePlan($tithe, [['category_id' => $donations->id, 'source' => 'fixed', 'value' => '']])->assertSessionHasErrors('lines.0.value');
        $this->assertSame(0, GivingPlan::query()->count());

        $this->savePlan($tithe, [['category_id' => $donations->id, 'source' => 'plan_share', 'value' => '100']])->assertSessionHasNoErrors();
        $this->assertEquals(['Tithe' => 0, 'Donations' => 6000], $this->planned());
    }

    public function test_a_line_is_the_users_own_and_listed_once(): void
    {
        [, $tithe, $donations] = $this->twoLines();
        $paycheck = Category::query()->where('name', 'Paycheck')->sole();
        $foreign = Category::factory()->create();
        $row = fn (Category $c) => ['category_id' => $c->id, 'source' => 'fixed', 'value' => '10'];

        foreach ([$paycheck, $foreign, $tithe] as $bad) {
            $this->savePlan($tithe, [$row($bad)])->assertSessionHasErrors('lines.0.category_id');
        }
        $this->savePlan($tithe, [$row($donations), $row($donations)])->assertSessionHasErrors('lines.0.category_id');
        // A row added and left alone is not a line.
        $this->savePlan($tithe, [['category_id' => '', 'source' => 'plan_share', 'value' => '']])->assertSessionHasNoErrors();
        $this->assertSame(0, GivingPlanLine::query()->count());
    }

    public function test_limiting_the_main_line_leaves_the_rest_on_no_line(): void
    {
        [$user, $tithe, $donations] = $this->twoLines();
        $this->savePlan($tithe, [['category_id' => $donations->id, 'source' => 'fixed', 'value' => '1000']], ['main_source' => 'budget'])
            ->assertSessionHasNoErrors();

        $this->assertEquals(['' => 1000, 'Tithe' => 4000, 'Donations' => 1000], $this->planned());
        $this->get('/giving/'.$this->year)->assertOk()->assertSee('Not on a line')
            ->assertSee('Over and above what you budgeted')->assertDontSee('text-warning-emphasis small');

        // A cause can be given to from that money, and says so on the grid.
        $cause = GivingCause::factory()->create(['user_id' => $user->id]);
        $this->putJson("/giving/{$this->year}/allocations/{$cause->id}", ['value' => '700', 'line' => 'none'])->assertOk()
            ->assertJsonPath('allocation.line', 'none')
            ->assertJsonPath('lines.off_line', 1000)
            ->assertJsonPath('lines.off_line_used', 700);
        $this->get("/giving/{$this->year}/causes")->assertOk()->assertSee('Comes out of')->assertSee('Not on a line');

        // One limited line on its own says so too.
        $this->savePlan($tithe, [], ['main_source' => 'budget'])->assertSessionHasNoErrors();
        $this->assertEquals(['' => 2000, 'Tithe' => 4000], $this->planned());
    }

    public function test_one_line_taking_the_whole_plan_says_nothing_about_lines(): void
    {
        [$user, $tithe] = $this->twoLines();
        GivingCause::factory()->create(['user_id' => $user->id]);
        $this->savePlan($tithe, [])->assertSessionHasNoErrors();

        $this->get('/giving/'.$this->year)->assertOk()->assertDontSee('Allocated to causes')->assertSee('Set as my budget');
        $this->get("/giving/{$this->year}/causes")->assertOk()->assertDontSee('Comes out of');

        // Nor does a plan with no line at all, whatever its causes come to.
        GivingPlan::query()->update(['category_id' => null]);
        GivingAllocation::factory()->create(['giving_cause_id' => GivingCause::query()->sole()->id, 'year' => $this->year]);
        $this->get('/giving/'.$this->year)->assertOk()->assertSee('not linked to a budget line');
        $this->get("/giving/{$this->year}/causes")->assertOk()->assertDontSee('Comes out of');
    }

    public function test_a_plan_read_off_the_budget_is_the_sum_of_its_lines(): void
    {
        [, $tithe, $donations] = $this->twoLines();
        // Whatever a line was set to does not count: the budget says it all.
        $this->savePlan($tithe, [['category_id' => $donations->id, 'source' => 'fixed', 'value' => '9999']], ['pool_source' => 'budget', 'main_source' => 'fixed', 'main_value' => '1'])
            ->assertSessionHasNoErrors();
        $this->assertSame(5200.0, (float) GivingPlan::query()->sole()->pool_amount);
        $this->assertEquals(['Tithe' => 4000, 'Donations' => 1200], $this->planned());

        Budget::query()->where('category_id', $donations->id)->update(['amount' => 1500]);
        $this->get('/giving/'.$this->year)->assertOk()->assertSee('Update to')->assertSee('$5,500', false);
        $this->put("/giving/{$this->year}/plan/refresh")->assertRedirect();
        $this->assertEquals(['Tithe' => 4000, 'Donations' => 1500], $this->planned());

        $this->put("/giving/{$this->year}/budget", ['category_id' => $donations->id])->assertNotFound();
    }

    public function test_each_line_is_set_as_its_own_budget(): void
    {
        [, $tithe, $donations] = $this->twoLines();
        $this->savePlan($tithe, [['category_id' => $donations->id, 'source' => 'fixed', 'value' => '1000']]);
        $amount = fn (Category $c) => (float) Budget::query()->where('category_id', $c->id)->sole()->amount;

        $this->put("/giving/{$this->year}/budget", ['category_id' => $donations->id])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame([4000.0, 1000.0], [$amount($tithe), $amount($donations)]);
        $this->put("/giving/{$this->year}/budget", ['category_id' => $tithe->id])->assertRedirect();
        $this->assertSame(5000.0, $amount($tithe));

        $other = Category::query()->where('name', 'Paycheck')->sole();
        $this->put("/giving/{$this->year}/budget", ['category_id' => $other->id])->assertNotFound();

        BudgetItem::query()->create(['budget_id' => Budget::query()->where('category_id', $donations->id)->sole()->id, 'name' => 'Shelter', 'amount' => 1000]);
        GivingPlanLine::query()->sole()->update(['amount' => 1100]);
        $this->get('/giving/'.$this->year)->assertOk()->assertSee('It is itemized');
        $this->put("/giving/{$this->year}/budget", ['category_id' => $donations->id])->assertSessionHasErrors('budget');
        $this->assertSame(1000.0, $amount($donations));
    }

    public function test_causes_count_against_the_line_they_come_out_of(): void
    {
        [$user, $tithe, $donations] = $this->twoLines();
        $this->savePlan($tithe, [['category_id' => $donations->id, 'source' => 'fixed', 'value' => '1000']]);
        $cause = GivingCause::factory()->create(['user_id' => $user->id, 'name' => 'Shelter']);
        $url = "/giving/{$this->year}/allocations/{$cause->id}";

        $this->putJson($url, ['value' => '1200'])->assertOk()
            ->assertJsonPath('allocation.line', (string) $tithe->id)
            ->assertJsonPath('lines.lines.0.used', 1200);

        // Over a line is a save like any other, and reads amber.
        $this->putJson($url, ['line' => (string) $donations->id])->assertOk()
            ->assertJsonPath('allocation.line', (string) $donations->id)
            ->assertJsonPath('allocation.value', '1200.00')
            ->assertJsonPath('lines.lines.0.used', 0)
            ->assertJsonPath('lines.lines.1.over', 200);
        $this->get('/giving/'.$this->year)->assertOk()->assertSee('$200', false);

        $paycheck = Category::query()->where('name', 'Paycheck')->sole();
        $this->putJson($url, ['line' => (string) $paycheck->id])->assertUnprocessable();

        // A removed line gives its causes back to the main line, and does not take them again.
        $this->savePlan($tithe, []);
        $this->assertNull(GivingAllocation::query()->sole()->category_id);
    }

    public function test_deleting_a_category_keeps_the_plan_and_its_causes(): void
    {
        [$user, $tithe, $donations] = $this->twoLines();
        $this->savePlan($tithe, [['category_id' => $donations->id, 'source' => 'fixed', 'value' => '1000']]);
        $cause = GivingCause::factory()->create(['user_id' => $user->id]);
        $allocation = GivingAllocation::factory()->create(['giving_cause_id' => $cause->id, 'year' => $this->year, 'category_id' => $donations->id]);

        $donations->delete();
        $this->assertEquals(['Tithe' => 6000], $this->planned());
        $this->assertNull($allocation->fresh()->category_id);

        // Losing the main line leaves its money on none, and the pages still answer.
        $second = Category::factory()->create(['user_id' => $user->id, 'name' => 'Second']);
        $this->savePlan($tithe, [['category_id' => $second->id, 'source' => 'fixed', 'value' => '1000']])->assertSessionHasNoErrors();
        $tithe->delete();
        $this->assertEquals(['' => 5000, 'Second' => 1000], $this->planned());
        foreach (['', '/amount', '/causes'] as $page) {
            $this->get("/giving/{$this->year}{$page}")->assertOk();
        }
    }

    public function test_a_plan_that_shrinks_under_its_lines_says_so(): void
    {
        [, $tithe, $donations] = $this->twoLines();
        $this->savePlan($tithe, [['category_id' => $donations->id, 'source' => 'fixed', 'value' => '2500']],
            ['pool_source' => 'income_share', 'base' => 'budget', 'pct' => '10'])->assertSessionHasNoErrors();

        Budget::query()->where('amount', 60000)->update(['amount' => 20000]);
        $this->put("/giving/{$this->year}/plan/refresh")->assertRedirect();
        $this->assertEquals(['Tithe' => 0, 'Donations' => 2500], $this->planned());
        $this->get('/giving/'.$this->year)->assertOk()->assertSee('Your budget lines add up to')->assertSee('$500', false);
    }

    public function test_a_line_offers_its_own_recipe_again(): void
    {
        [, $tithe, $donations] = $this->twoLines();
        $this->savePlan($tithe, [['category_id' => $donations->id, 'source' => 'budget']]);

        Budget::query()->where('category_id', $donations->id)->update(['amount' => 1800]);
        $this->get('/giving/'.$this->year)->assertOk()->assertSee('Your budget has changed since you set this')->assertSee('$1,800', false);
        $this->assertEquals(1200.0, $this->planned()['Donations']);
        $this->put("/giving/{$this->year}/plan/refresh", ['category_id' => $donations->id])->assertRedirect();
        $this->assertEquals(['Tithe' => 4200, 'Donations' => 1800], $this->planned());

        // Past the plan it is refused, as the form refuses it, and nothing is written.
        Budget::query()->where('category_id', $donations->id)->update(['amount' => 7000]);
        $this->put("/giving/{$this->year}/plan/refresh", ['category_id' => $donations->id])->assertSessionHasErrors('lines');
        $this->assertEquals(1800.0, $this->planned()['Donations']);
    }

    public function test_a_new_year_copies_the_lines_and_reads_them_again(): void
    {
        [$user, $tithe, $donations] = $this->twoLines();
        $last = $this->year - 1;
        $plan = GivingPlan::factory()->create(['user_id' => $user->id, 'year' => $last, 'pool_amount' => 3000, 'category_id' => $tithe->id]);
        GivingPlanLine::factory()->create(['giving_plan_id' => $plan->id, 'category_id' => $donations->id, 'source' => 'budget', 'amount' => 900]);
        $cause = GivingCause::factory()->create(['user_id' => $user->id]);
        GivingAllocation::factory()->create(['giving_cause_id' => $cause->id, 'year' => $last, 'category_id' => $donations->id]);

        $this->post("/giving/{$this->year}/copy")->assertRedirect(route('giving.index', $this->year));

        $this->assertEquals(['Tithe' => 1800, 'Donations' => 1200], $this->planned());
        $copied = GivingAllocation::query()->where('year', $this->year)->sole();
        $this->assertSame($donations->id, $copied->category_id);

        // The choice is that year's alone.
        $copied->update(['category_id' => null]);
        $this->assertSame($donations->id, GivingAllocation::query()->where('year', $last)->sole()->category_id);
    }

    public function test_last_years_giving_adds_up_every_line(): void
    {
        [$user, $tithe, $donations] = $this->twoLines();
        $this->savePlan($tithe, [['category_id' => $donations->id, 'source' => 'fixed', 'value' => '1000']]);
        foreach ([[Category::query()->where('name', 'Paycheck')->sole(), 50000], [$tithe, 3000], [$donations, 1000]] as [$category, $amount]) {
            TrackingEntry::factory()->create(['user_id' => $user->id, 'category_id' => $category->id, 'year' => $this->year - 1, 'month' => 1, 'amount' => $amount]);
        }

        $this->get("/giving/{$this->year}/amount")->assertOk()->assertSee('data-giving-ref="8"', false);
        $this->assertEquals(6000 * -1 + 60000 - 5200 + 5200, app(GivingPoolAdvisor::class)->remainingAfter($this->year, 6000, [$tithe->id, $donations->id]));
    }
}
