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
use Illuminate\Support\Facades\DB;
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

    /** A line taking all of a plan, or whatever the plan's others leave. */
    private function onLine(GivingPlan $plan, Category $category): GivingPlanLine
    {
        return GivingPlanLine::factory()->create(['giving_plan_id' => $plan->id, 'category_id' => $category->id, 'source' => 'rest', 'amount' => null]);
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
            'pool_source' => 'income_share', 'base' => 'budget', 'pct' => '8', 'lines' => [['category_id' => $giving->id, 'source' => 'rest']],
            // A posted pool figure is never trusted for a recipe the server can read.
            'pool_amount' => 1,
        ])->assertRedirect(route('giving.causes', $this->year));

        $plan = GivingPlan::query()->where('user_id', $user->id)->sole();
        $this->assertSame(6400.0, (float) $plan->pool_amount);
        $this->assertSame(GivingPoolSource::IncomeShare, $plan->pool_source);
        $this->assertEquals(['pct' => 8, 'base' => 'budget'], $plan->pool_derivation);
        $this->assertSame([$giving->id], $plan->lineIds());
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
            ->assertSessionHasErrors('lines');
        $this->assertSame(0, GivingPlan::query()->count());
    }

    public function test_a_plan_cannot_link_another_users_line_or_an_income_line(): void
    {
        [, $giving] = $this->budgetedUser();
        $income = Category::query()->where('name', 'Paycheck')->sole();
        $foreign = Category::factory()->create();

        foreach ([$income->id, $foreign->id] as $id) {
            $this->put("/giving/{$this->year}/plan", ['pool_source' => 'fixed', 'amount' => '100', 'lines' => [['category_id' => $id, 'source' => 'rest']]])
                ->assertSessionHasErrors('lines.0.category_id');
        }
        $this->put("/giving/{$this->year}/plan", ['pool_source' => 'fixed', 'amount' => '100', 'lines' => [['category_id' => $giving->id, 'source' => 'rest']]])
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

        $this->post('/giving-causes', ['name' => 'Youth Club', 'kind' => 'charity'])->assertRedirect();
        $this->post('/giving-causes', ['name' => 'Youth Club', 'kind' => 'charity'])->assertSessionHasErrors('name');
        $cause = GivingCause::query()->sole();
        $this->assertSame($user->id, $cause->user_id);

        // Archived with nothing this year: gone from the year's list. With an
        // amount this year: still listed, so archiving never hides money.
        $this->put("/giving-causes/{$cause->id}", ['archived' => 1])->assertRedirect();
        $this->get("/giving/{$this->year}/causes")->assertOk()->assertDontSee('Youth Club');
        GivingAllocation::factory()->create(['giving_cause_id' => $cause->id, 'year' => $this->year]);
        $this->get("/giving/{$this->year}/causes")->assertOk()->assertSee('Youth Club')->assertSee('archived');

        $this->delete("/giving-causes/{$cause->id}")->assertRedirect();
        $this->assertSame(0, GivingAllocation::query()->count());
    }

    public function test_set_as_my_budget_writes_the_line_and_refuses_an_itemized_one(): void
    {
        [$user, $giving] = $this->budgetedUser();
        $this->onLine($this->plan($user, 3000), $giving);
        $line = Budget::factory()->create(['user_id' => $user->id, 'category_id' => $giving->id, 'year' => $this->year, 'amount' => 1200, 'note' => 'kept']);

        $this->get('/giving/'.$this->year)->assertOk()->assertSee('Set as my budget')->assertSee('$1,800', false);

        $this->put("/giving/{$this->year}/budget", ['category_id' => $giving->id])->assertRedirect();
        $this->assertSame(3000.0, (float) $line->fresh()->amount);
        $this->assertSame('kept', $line->fresh()->note);
        $this->get('/giving/'.$this->year)->assertOk()->assertSee('Matches your budget');

        BudgetItem::query()->create(['budget_id' => $line->id, 'name' => 'Youth Club', 'amount' => 3000]);
        $line->update(['amount' => 3000]);
        GivingPlan::query()->sole()->update(['pool_amount' => 3500]);
        $this->put("/giving/{$this->year}/budget", ['category_id' => $giving->id])->assertSessionHasErrors('budget');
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
            'pool_source' => GivingPoolSource::IncomeShare, 'pool_derivation' => ['pct' => 5, 'base' => 'budget']]);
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

    /** @return array{User, Category, Category} a user with two lines, Community and Donations, budgeted at 4,000 and 1,200 */
    private function twoLines(): array
    {
        $user = $this->signIn();
        $paycheck = Category::factory()->income()->create(['user_id' => $user->id, 'name' => 'Paycheck']);
        Budget::factory()->create(['user_id' => $user->id, 'category_id' => $paycheck->id, 'year' => $this->year, 'amount' => 60000]);
        $lines = [];
        foreach (['Community' => 4000, 'Donations' => 1200] as $name => $amount) {
            $lines[] = $line = Category::factory()->create(['user_id' => $user->id, 'name' => $name]);
            Budget::factory()->create(['user_id' => $user->id, 'category_id' => $line->id, 'year' => $this->year, 'amount' => $amount]);
        }

        return [$user, ...$lines];
    }

    private function row(Category $category, string $source = 'rest', string $value = ''): array
    {
        return ['category_id' => $category->id, 'source' => $source, 'value' => $value];
    }

    private function savePlan(array $lines, array $extra = []): TestResponse
    {
        return $this->put("/giving/{$this->year}/plan", $extra + ['pool_source' => 'fixed', 'amount' => '6000', 'lines' => $lines]);
    }

    /** @return array<string, float> the year's lines by name, with what is on none under '' */
    private function planned(): array
    {
        $lines = GivingYear::load($this->year)->lines;

        return array_filter(['' => $lines->offLine])
            + array_combine(array_map(fn ($l) => $l->category()->name, $lines->lines), array_map(fn ($l) => $l->planned, $lines->lines));
    }

    private function budgeted(Category $category): float
    {
        return (float) Budget::query()->where('category_id', $category->id)->sole()->amount;
    }

    public function test_each_line_takes_its_share_and_one_may_take_the_rest(): void
    {
        [, $community, $donations] = $this->twoLines();

        foreach ([
            ['fixed', '$1,000', 1000.0],
            ['plan_share', '25%', 1500.0],
            ['income_share', '2', 1200.0],
            ['budget', '', 1200.0],
        ] as [$source, $value, $expected]) {
            // Which row takes the rest makes no difference: no line is the main one.
            foreach ([[$community, $donations], [$donations, $community]] as [$rest, $other]) {
                if ($source === 'budget' && $other === $community) {
                    $expected = 4000.0;
                }
                $this->savePlan([$this->row($other, $source, $value), $this->row($rest)], ['base' => 'budget'])->assertSessionHasNoErrors();
                $this->assertEquals([$other->name => $expected, $rest->name => 6000 - $expected], $this->planned(), $source);
            }
        }

        $this->assertSame(2, GivingPlanLine::query()->count());
        $this->savePlan([$this->row($community), $this->row($donations)])->assertSessionHasErrors('lines');
    }

    public function test_every_line_is_a_row_of_one_table_even_when_there_is_only_one(): void
    {
        [$user, $community, $donations] = $this->twoLines();
        GivingCause::factory()->create(['user_id' => $user->id]);
        $this->savePlan([$this->row($community)])->assertSessionHasNoErrors();

        $this->get('/giving/'.$this->year)->assertOk()->assertSee('Budget line')->assertSee('All of the plan')->assertDontSee('Not on a line');
        // With one line taking everything there is nothing to choose between.
        $this->get("/giving/{$this->year}/causes")->assertOk()->assertDontSee('Comes out of');
        $page = $this->get("/giving/{$this->year}/amount")->assertOk()->assertSee('Add a budget line')->getContent();
        $this->assertSame(2, substr_count($page, 'data-giving-line-row'), 'one row, and the template');

        $this->savePlan([$this->row($community), $this->row($donations, 'fixed', '1000')]);
        $this->get('/giving/'.$this->year)->assertOk()->assertSee('The rest of the plan');
        $this->get("/giving/{$this->year}/causes")->assertOk()->assertSee('Comes out of');

        // No line at all is a plan the budget is not compared with, and causes are not asked about one.
        $this->savePlan([['category_id' => '', 'source' => 'rest', 'value' => '']])->assertSessionHasNoErrors();
        $this->assertSame(0, GivingPlanLine::query()->count());
        $this->get('/giving/'.$this->year)->assertOk()->assertSee('not linked to a budget line');
        $this->get("/giving/{$this->year}/causes")->assertOk()->assertDontSee('Comes out of');
    }

    public function test_a_line_can_be_a_share_of_gross_income_under_a_fixed_plan(): void
    {
        [, $community, $donations] = $this->twoLines();
        $lines = [$this->row($community), $this->row($donations, 'income_share', '2')];

        $this->savePlan($lines, ['base' => 'gross'])->assertSessionHasErrors('gross');
        $this->savePlan($lines, ['base' => 'gross', 'gross' => '100,000'])->assertSessionHasNoErrors();
        $this->assertEquals(2000.0, $this->planned()['Donations']);
        $this->assertEquals(['base' => 'gross', 'gross' => 100000], GivingPlan::query()->sole()->pool_derivation);

        // Raising the plan makes it a fixed amount and keeps the income the line is read from.
        $this->put("/giving/{$this->year}/plan/raise")->assertRedirect();
        $this->assertEquals(['base' => 'gross', 'gross' => 100000], GivingPlan::query()->sole()->pool_derivation);
    }

    public function test_the_lines_cannot_come_to_more_than_the_plan(): void
    {
        [, $community, $donations] = $this->twoLines();

        $this->savePlan([$this->row($community), $this->row($donations, 'fixed', '6500')])->assertSessionHasErrors('lines');
        $this->savePlan([$this->row($community, 'budget'), $this->row($donations, 'fixed', '2500')])->assertSessionHasErrors('lines');
        $this->savePlan([$this->row($community), $this->row($donations, 'plan_share', '140')])->assertSessionHasErrors('lines.1.value');
        $this->savePlan([$this->row($community), $this->row($donations, 'fixed')])->assertSessionHasErrors('lines.1.value');
        $this->assertSame(0, GivingPlan::query()->count());

        $this->savePlan([$this->row($community), $this->row($donations, 'plan_share', '100')])->assertSessionHasNoErrors();
        $this->assertEquals(['Community' => 0, 'Donations' => 6000], $this->planned());
    }

    public function test_a_line_is_the_users_own_and_listed_once(): void
    {
        [, $community, $donations] = $this->twoLines();
        $paycheck = Category::query()->where('name', 'Paycheck')->sole();

        foreach ([$paycheck, Category::factory()->create()] as $bad) {
            $this->savePlan([$this->row($community), $this->row($bad, 'fixed', '10')])->assertSessionHasErrors('lines.1.category_id');
        }
        $this->savePlan([$this->row($donations), $this->row($donations, 'fixed', '10')])->assertSessionHasErrors('lines.0.category_id');
        $this->assertSame(0, GivingPlanLine::query()->count());
    }

    public function test_money_no_line_takes_is_on_none_and_is_not_a_warning(): void
    {
        [$user, $community, $donations] = $this->twoLines();
        $this->savePlan([$this->row($community, 'budget'), $this->row($donations, 'fixed', '1000')])->assertSessionHasNoErrors();

        $this->assertEquals(['' => 1000, 'Community' => 4000, 'Donations' => 1000], $this->planned());
        $this->get('/giving/'.$this->year)->assertOk()->assertSee('Not on a line')->assertSee('Over and above what you budgeted');

        // A new cause is on no line until one is chosen, since either would be a guess.
        $cause = GivingCause::factory()->create(['user_id' => $user->id]);
        $this->putJson("/giving/{$this->year}/allocations/{$cause->id}", ['value' => '700'])->assertOk()
            ->assertJsonPath('allocation.line', 'none')
            ->assertJsonPath('lines.off_line', 1000)
            ->assertJsonPath('lines.off_line_used', 700);

        // One line that takes less than the plan leaves a choice too.
        $this->savePlan([$this->row($community, 'budget')])->assertSessionHasNoErrors();
        $this->assertEquals(['' => 2000, 'Community' => 4000], $this->planned());
        $this->get("/giving/{$this->year}/causes")->assertOk()->assertSee('Comes out of');
    }

    public function test_a_plan_read_off_the_budget_is_the_sum_of_its_lines(): void
    {
        [, $community, $donations] = $this->twoLines();
        // Whatever a line was set to does not count: the budget says it all.
        $this->savePlan([$this->row($community), $this->row($donations, 'fixed', '9999')], ['pool_source' => 'budget'])->assertSessionHasNoErrors();
        $this->assertSame(5200.0, (float) GivingPlan::query()->sole()->pool_amount);
        $this->assertEquals(['Community' => 4000, 'Donations' => 1200], $this->planned());

        Budget::query()->where('category_id', $donations->id)->update(['amount' => 1500]);
        $this->get('/giving/'.$this->year)->assertOk()->assertSee('Update to')->assertSee('$5,500', false);
        $this->put("/giving/{$this->year}/plan/refresh")->assertRedirect();
        $this->assertEquals(['Community' => 4000, 'Donations' => 1500], $this->planned());

        $this->put("/giving/{$this->year}/budget", ['category_id' => $donations->id])->assertNotFound();
    }

    public function test_each_line_is_set_as_its_own_budget(): void
    {
        [, $community, $donations] = $this->twoLines();
        $this->savePlan([$this->row($community), $this->row($donations, 'fixed', '1000')]);

        $this->put("/giving/{$this->year}/budget", ['category_id' => $donations->id])->assertRedirect()->assertSessionHasNoErrors();
        $this->assertSame([4000.0, 1000.0], [$this->budgeted($community), $this->budgeted($donations)]);
        $this->put("/giving/{$this->year}/budget", ['category_id' => $community->id])->assertRedirect();
        $this->assertSame(5000.0, $this->budgeted($community));

        $this->put("/giving/{$this->year}/budget", ['category_id' => Category::query()->where('name', 'Paycheck')->sole()->id])->assertNotFound();
        $this->put("/giving/{$this->year}/budget")->assertNotFound();

        BudgetItem::query()->create(['budget_id' => Budget::query()->where('category_id', $donations->id)->sole()->id, 'name' => 'Shelter', 'amount' => 1000]);
        GivingPlanLine::query()->where('category_id', $donations->id)->update(['amount' => 1100]);
        $this->get('/giving/'.$this->year)->assertOk()->assertSee('It is itemized');
        $this->put("/giving/{$this->year}/budget", ['category_id' => $donations->id])->assertSessionHasErrors('budget');
        $this->assertSame(1000.0, $this->budgeted($donations));
    }

    public function test_causes_follow_the_plans_lines_as_they_change(): void
    {
        [$user, $community, $donations] = $this->twoLines();
        $cause = GivingCause::factory()->create(['user_id' => $user->id]);
        $url = "/giving/{$this->year}/allocations/{$cause->id}";
        $line = fn () => GivingAllocation::query()->sole()->category_id;

        // Given before there is a plan, it goes on the plan's first line once there is one.
        $this->putJson($url, ['value' => '1200'])->assertOk();
        $this->assertNull($line());
        $this->savePlan([$this->row($community)]);
        $this->assertSame($community->id, $line());

        // A second line leaves it where it is, and a new amount on one line goes there by itself.
        $this->savePlan([$this->row($community), $this->row($donations, 'fixed', '1000')]);
        $this->putJson($url, ['value' => '1200'])->assertOk()
            ->assertJsonPath('allocation.line', (string) $community->id)
            ->assertJsonPath('lines.lines.0.used', 1200);

        // Over a line is a save like any other.
        $this->putJson($url, ['line' => (string) $donations->id])->assertOk()
            ->assertJsonPath('allocation.value', '1200.00')
            ->assertJsonPath('lines.lines.0.used', 0)
            ->assertJsonPath('lines.lines.1.over', 200);
        $this->putJson($url, ['line' => (string) Category::query()->where('name', 'Paycheck')->sole()->id])->assertUnprocessable();

        // Its line removed with one left, it moves there. With several left, or none, it is on no line.
        $third = Category::factory()->create(['user_id' => $user->id]);
        $this->savePlan([$this->row($community)]);
        $this->assertSame($community->id, $line());
        $this->savePlan([$this->row($donations), $this->row($third, 'fixed', '10')]);
        $this->assertNull($line());

        // And there it stays: only a plan's first line gathers up causes on none.
        $this->savePlan([$this->row($donations)]);
        $this->assertNull($line());

        $this->putJson($url, ['value' => null])->assertOk();
        $this->putJson($url, ['value' => '5'])->assertOk()->assertJsonPath('allocation.line', (string) $donations->id);
    }

    public function test_deleting_a_category_keeps_the_plan_and_its_causes(): void
    {
        [$user, $community, $donations] = $this->twoLines();
        $this->savePlan([$this->row($community), $this->row($donations, 'fixed', '1000')]);
        $cause = GivingCause::factory()->create(['user_id' => $user->id]);
        $allocation = GivingAllocation::factory()->create(['giving_cause_id' => $cause->id, 'year' => $this->year, 'category_id' => $community->id]);

        $community->delete();
        $this->assertEquals(['' => 5000, 'Donations' => 1000], $this->planned());
        $this->assertNull($allocation->fresh()->category_id);
        foreach (['', '/amount', '/causes'] as $page) {
            $this->get("/giving/{$this->year}{$page}")->assertOk();
        }
    }

    public function test_a_plan_that_shrinks_under_its_lines_says_so(): void
    {
        [, $community, $donations] = $this->twoLines();
        $this->savePlan([$this->row($community), $this->row($donations, 'fixed', '2500')],
            ['pool_source' => 'income_share', 'base' => 'budget', 'pct' => '10'])->assertSessionHasNoErrors();

        Budget::query()->where('amount', 60000)->update(['amount' => 20000]);
        $this->put("/giving/{$this->year}/plan/refresh")->assertRedirect();
        $this->assertEquals(['Community' => 0, 'Donations' => 2500], $this->planned());
        $this->get('/giving/'.$this->year)->assertOk()->assertSee('Your budget lines add up to')->assertSee('$500', false);
    }

    public function test_a_line_offers_its_own_recipe_again(): void
    {
        [, $community, $donations] = $this->twoLines();
        $this->savePlan([$this->row($community), $this->row($donations, 'budget')]);

        Budget::query()->where('category_id', $donations->id)->update(['amount' => 1800]);
        $this->get('/giving/'.$this->year)->assertOk()->assertSee('Your budget has changed since you set this')->assertSee('$1,800', false);
        $this->assertEquals(1200.0, $this->planned()['Donations']);
        $this->put("/giving/{$this->year}/plan/refresh", ['category_id' => $donations->id])->assertRedirect();
        $this->assertEquals(['Community' => 4200, 'Donations' => 1800], $this->planned());

        // Past the plan it is refused, as the form refuses it, and nothing is written.
        Budget::query()->where('category_id', $donations->id)->update(['amount' => 7000]);
        $this->put("/giving/{$this->year}/plan/refresh", ['category_id' => $donations->id])->assertSessionHasErrors('lines');
        $this->assertEquals(1800.0, $this->planned()['Donations']);
    }

    public function test_a_new_year_copies_the_lines_and_reads_them_again(): void
    {
        [$user, $community, $donations] = $this->twoLines();
        $last = $this->year - 1;
        $plan = GivingPlan::factory()->create(['user_id' => $user->id, 'year' => $last, 'pool_amount' => 3000]);
        $this->onLine($plan, $community);
        GivingPlanLine::factory()->create(['giving_plan_id' => $plan->id, 'category_id' => $donations->id, 'source' => 'budget', 'amount' => 900]);
        $cause = GivingCause::factory()->create(['user_id' => $user->id]);
        GivingAllocation::factory()->create(['giving_cause_id' => $cause->id, 'year' => $last, 'category_id' => $donations->id]);

        $this->post("/giving/{$this->year}/copy")->assertRedirect(route('giving.index', $this->year));

        $this->assertEquals(['Community' => 1800, 'Donations' => 1200], $this->planned());
        $copied = GivingAllocation::query()->where('year', $this->year)->sole();
        $this->assertSame($donations->id, $copied->category_id);

        // The choice is that year's alone.
        $copied->update(['category_id' => null]);
        $this->assertSame($donations->id, GivingAllocation::query()->where('year', $last)->sole()->category_id);
    }

    public function test_last_years_giving_adds_up_every_line(): void
    {
        [$user, $community, $donations] = $this->twoLines();
        $this->savePlan([$this->row($community), $this->row($donations, 'fixed', '1000')]);
        foreach ([[Category::query()->where('name', 'Paycheck')->sole(), 50000], [$community, 3000], [$donations, 1000]] as [$category, $amount]) {
            TrackingEntry::factory()->create(['user_id' => $user->id, 'category_id' => $category->id, 'year' => $this->year - 1, 'month' => 1, 'amount' => $amount]);
        }

        $this->get("/giving/{$this->year}/amount")->assertOk()->assertSee('data-giving-ref="8"', false);
        // 60,000 in, 5,200 of it already budgeted to the two lines, and 6,000 given.
        $this->assertEquals(54000.0, app(GivingPoolAdvisor::class)->remainingAfter($this->year, 6000, [$community->id, $donations->id]));
    }

    public function test_the_migration_moves_each_plans_one_line(): void
    {
        [$user, $community, $donations] = $this->twoLines();
        $migration = require database_path('migrations/2026_12_30_000001_create_giving_plan_lines_table.php');
        $migration->down();

        $cause = DB::table('giving_causes')->insertGetId(['user_id' => $user->id, 'name' => 'Community Fund', 'kind' => 'worship']);
        foreach ([[2024, 'fixed', $community->id], [2025, 'budget', $donations->id], [2026, 'fixed', null]] as [$year, $source, $line]) {
            DB::table('giving_plans')->insert(['user_id' => $user->id, 'year' => $year, 'pool_amount' => 1200, 'pool_source' => $source, 'category_id' => $line]);
            DB::table('giving_allocations')->insert(['user_id' => $user->id, 'giving_cause_id' => $cause, 'year' => $year, 'mode' => 'amount', 'value' => 100, 'cadence' => 'annual']);
        }
        $migration->up();
        (require database_path('migrations/2026_12_30_000002_fold_worship_into_charity_on_giving_causes.php'))->up();

        $this->assertEquals(
            [[$community->id, 'rest', null], [$donations->id, 'budget', 1200.0]],
            DB::table('giving_plan_lines')->orderBy('id')->get()->map(fn ($l) => [$l->category_id, $l->source, $l->amount === null ? null : (float) $l->amount])->all(),
        );
        $this->assertEquals([$community->id, $donations->id, null], GivingAllocation::query()->orderBy('year')->pluck('category_id')->all());
        $this->assertSame('charity', DB::table('giving_causes')->value('kind'));
        foreach ([2024, 2025, 2026] as $year) {
            $this->get("/giving/{$year}")->assertOk();
        }
    }
}
