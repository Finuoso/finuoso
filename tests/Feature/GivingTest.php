<?php

namespace Tests\Feature;

use App\Enums\GivingAllocationMode;
use App\Enums\GivingCadence;
use App\Enums\GivingPoolSource;
use App\Models\Budget;
use App\Models\BudgetItem;
use App\Models\Category;
use App\Models\GivingAllocation;
use App\Models\GivingCause;
use App\Models\GivingPlan;
use App\Models\TrackingEntry;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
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
        $this->get("/giving/{$this->year}/causes")->assertDontSee('Parish');
        GivingAllocation::factory()->create(['giving_cause_id' => $cause->id, 'year' => $this->year]);
        $this->get("/giving/{$this->year}/causes")->assertSee('Parish')->assertSee('archived');

        $this->delete("/giving-causes/{$cause->id}")->assertRedirect();
        $this->assertSame(0, GivingAllocation::query()->count());
    }

    public function test_set_as_my_budget_writes_the_line_and_refuses_an_itemized_one(): void
    {
        [$user, $giving] = $this->budgetedUser();
        $this->plan($user, 3000, ['category_id' => $giving->id]);
        $line = Budget::factory()->create(['user_id' => $user->id, 'category_id' => $giving->id, 'year' => $this->year, 'amount' => 1200, 'note' => 'kept']);

        $this->get('/giving/'.$this->year)->assertSee('Set as my budget')->assertSee('$1,800', false);

        $this->put("/giving/{$this->year}/budget")->assertRedirect();
        $this->assertSame(3000.0, (float) $line->fresh()->amount);
        $this->assertSame('kept', $line->fresh()->note);
        $this->get('/giving/'.$this->year)->assertSee('Your budget and your plan agree');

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

        $this->get('/giving/'.$this->year)->assertSee('Over plan by')->assertSee('Scale every cause to fit');

        $this->put("/giving/{$this->year}/fit")->assertRedirect();
        $this->assertSame(642.9, (float) GivingAllocation::query()->where('giving_cause_id', $a->id)->sole()->value);
        $this->assertSame(35.71, (float) GivingAllocation::query()->where('giving_cause_id', $b->id)->sole()->value);
        // The once-a-year dollar row took the rounding remainder: on the plan exactly.
        $this->get('/giving/'.$this->year)->assertSee('Your plan is fully allocated');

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

        $this->get('/giving/'.$this->year)->assertDontSee('Your budget has changed');
        Budget::query()->where('amount', 80000)->update(['amount' => 90000]);
        $this->get('/giving/'.$this->year)->assertSee('Your budget has changed')->assertSee('$4,500', false);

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

        $this->get('/giving/'.$this->year)->assertSee('Start '.$this->year.' from '.$last);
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
}
