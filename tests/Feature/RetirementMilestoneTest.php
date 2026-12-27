<?php

namespace Tests\Feature;

use App\Enums\MilestoneAnchor;
use App\Enums\RiskProfile;
use App\Models\RetirementAccount;
use App\Models\RetirementMilestone;
use App\Models\RetirementPlan;
use App\Models\RetirementStrategy;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Milestones as a surface: who owns one, who may edit it, and what the two
 * create routes mean.
 *
 * The arithmetic is pinned by RetirementDrawdownTest and the unit suite. What
 * is here is the seam — that the registry supplies validation the controller
 * never names, that a type cannot be changed under an edit, and that applying a
 * strategy re-parents its milestones rather than writing anything.
 */
class RetirementMilestoneTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->signIn();

        RetirementPlan::factory()->for($this->user)->create([
            'birth_date' => '1986-07-06',
            'target_retirement_age' => 65,
            'life_expectancy' => 90,
            'target_amount' => 1000000,
            'retirement_spend_monthly' => 4000,
        ]);
    }

    private function account(string $name = 'Main 401(k)'): RetirementAccount
    {
        return RetirementAccount::factory()->for($this->user)->create([
            'name' => $name,
            'balance' => 200000,
            'monthly_contribution' => 500,
            'expected_return_pct' => 7,
        ]);
    }

    private function strategy(string $name = 'Steady'): RetirementStrategy
    {
        return RetirementStrategy::factory()->for($this->user)->create(['name' => $name]);
    }

    // -------------------------------------------------------------- ownership

    public function test_posting_to_the_situation_makes_a_fact_every_course_inherits(): void
    {
        $this->from(route('retirement.index'))
            ->post(route('retirement.milestones.store'), [
                'type' => 'income_stream',
                'anchor' => 'age',
                'anchor_offset' => 67,
                'params' => ['monthly_amount' => '2,800', 'growth_pct' => '2.5'],
                'note' => 'Social Security',
            ])
            ->assertRedirect(route('retirement.index'));

        $milestone = RetirementMilestone::firstOrFail();

        $this->assertNull($milestone->strategy_id);
        $this->assertTrue($milestone->isSituational());
        $this->assertSame(MilestoneAnchor::Age, $milestone->anchor);
        $this->assertSame(67, $milestone->anchor_offset);
        // The money field arrived formatted and was sanitized before validation.
        $this->assertSame('2800', $milestone->params['monthly_amount']);
    }

    public function test_posting_to_a_strategy_makes_a_proposal_that_strategy_owns(): void
    {
        $account = $this->account();
        $other = $this->account('Bond fund');
        $strategy = $this->strategy();

        $this->from(route('retirement.strategies.index'))
            ->post(route('retirement.strategies.milestones.store', $strategy), [
                'type' => 'allocation_shift',
                'anchor' => 'retirement',
                'anchor_offset' => -5,
                'params' => [
                    'from_account_id' => $account->id,
                    'to_account_id' => $other->id,
                    'percent' => '40',
                ],
            ])
            ->assertRedirect(route('retirement.strategies.index'));

        $milestone = RetirementMilestone::firstOrFail();

        $this->assertSame($strategy->id, $milestone->strategy_id);
        $this->assertSame(MilestoneAnchor::Retirement, $milestone->anchor);
        $this->assertSame(-5, $milestone->anchor_offset);
    }

    public function test_a_foreign_milestone_is_not_reachable(): void
    {
        $milestone = RetirementMilestone::factory()->for(User::factory())->create();

        $this->put(route('retirement.milestones.update', $milestone), [
            'anchor' => 'age', 'anchor_offset' => 70,
            'params' => ['mode' => 'share', 'share_pct' => 50],
        ])->assertNotFound();

        $this->delete(route('retirement.milestones.destroy', $milestone))->assertNotFound();
    }

    public function test_a_foreign_strategy_cannot_be_given_a_milestone(): void
    {
        $strategy = RetirementStrategy::factory()->for(User::factory())->create();

        $this->post(route('retirement.strategies.milestones.store', $strategy), [
            'type' => 'spend_change',
            'anchor' => 'age',
            'anchor_offset' => 75,
            'params' => ['mode' => 'share', 'share_pct' => 85],
        ])->assertNotFound();
    }

    // -------------------------------------------------------------- validation

    /**
     * The controller names no kind-specific field anywhere — the registry hands
     * it the rules. The DebtPlanTest precedent, and the assertion is on a key
     * that appears in no controller.
     */
    public function test_the_note_is_bounded_and_must_be_text(): void
    {
        $milestone = [
            'type' => 'income_stream', 'anchor' => 'age', 'anchor_offset' => 67,
            'params' => ['monthly_amount' => '2800', 'growth_pct' => '2.5'],
        ];

        $this->post(route('retirement.milestones.store'), $milestone + ['note' => str_repeat('x', 2001)])
            ->assertSessionHasErrors('note');
        $this->post(route('retirement.milestones.store'), $milestone + ['note' => ['x']])
            ->assertSessionHasErrors('note');
        $this->assertSame(0, RetirementMilestone::count());
    }

    public function test_a_kind_is_validated_by_its_own_handler(): void
    {
        $this->post(route('retirement.milestones.store'), [
            'type' => 'allocation_shift',
            'anchor' => 'age',
            'anchor_offset' => 60,
            'params' => ['from_account_id' => 1, 'to_account_id' => 2],
        ])->assertSessionHasErrors('params.percent');
    }

    public function test_an_unknown_kind_is_rejected(): void
    {
        $this->post(route('retirement.milestones.store'), [
            'type' => 'invent_a_kind',
            'anchor' => 'age',
            'anchor_offset' => 60,
            'params' => [],
        ])->assertSessionHasErrors('type');
    }

    /**
     * An age and a calendar year are not the same range. One span for both would
     * accept "at age 2038".
     */
    public function test_the_offsets_bounds_come_from_the_anchor(): void
    {
        $this->post(route('retirement.milestones.store'), [
            'type' => 'spend_change',
            'anchor' => 'age',
            'anchor_offset' => 2038,
            'params' => ['mode' => 'share', 'share_pct' => 85],
        ])->assertSessionHasErrors('anchor_offset');

        $this->post(route('retirement.milestones.store'), [
            'type' => 'spend_change',
            'anchor' => 'year',
            'anchor_offset' => 2038,
            'params' => ['mode' => 'share', 'share_pct' => 85],
        ])->assertSessionHasNoErrors();
    }

    public function test_a_spend_change_must_carry_the_figure_its_mode_names(): void
    {
        $this->post(route('retirement.milestones.store'), [
            'type' => 'spend_change',
            'anchor' => 'age',
            'anchor_offset' => 75,
            'params' => ['mode' => 'amount'],
        ])->assertSessionHasErrors('params.amount_monthly');
    }

    public function test_a_contribution_change_carries_a_bounded_share(): void
    {
        foreach ([[], ['percent' => -10], ['percent' => 600]] as $params) {
            $this->post(route('retirement.milestones.store'), [
                'type' => 'contribution_change',
                'anchor' => 'age',
                'anchor_offset' => 50,
                'params' => $params,
            ])->assertSessionHasErrors('params.percent');
        }

        // A stop is a real answer, not a blank one.
        $this->post(route('retirement.milestones.store'), [
            'type' => 'contribution_change',
            'anchor' => 'age',
            'anchor_offset' => 60,
            'params' => ['percent' => 0],
        ])->assertSessionHasNoErrors();

        $this->assertDatabaseHas('retirement_milestones', ['type' => 'contribution_change']);
    }

    // ------------------------------------------------------------------- edits

    public function test_an_edit_cannot_change_the_kind(): void
    {
        $milestone = RetirementMilestone::factory()->for($this->user)->create([
            'type' => 'spend_change',
            'params' => ['mode' => 'share', 'share_pct' => 85],
        ]);

        $this->from(route('retirement.index'))
            ->put(route('retirement.milestones.update', $milestone), [
                // Posted and ignored: update() re-validates against the stored
                // type, which is why the modal disables the picker.
                'type' => 'one_off',
                'anchor' => 'age',
                'anchor_offset' => 80,
                'params' => ['mode' => 'share', 'share_pct' => 70],
            ])
            ->assertRedirect(route('retirement.index'));

        $milestone->refresh();

        $this->assertSame('spend_change', $milestone->type);
        $this->assertSame(80, $milestone->anchor_offset);
        $this->assertSame(70, (int) $milestone->params['share_pct']);
    }

    public function test_a_milestone_can_be_removed(): void
    {
        $milestone = RetirementMilestone::factory()->for($this->user)->create();

        $this->from(route('retirement.index'))
            ->delete(route('retirement.milestones.destroy', $milestone))
            ->assertRedirect(route('retirement.index'));

        $this->assertModelMissing($milestone);
    }

    // ---------------------------------------------------------------- surfaces

    public function test_the_overview_lists_the_situations_own_milestones(): void
    {
        $this->account();

        RetirementMilestone::factory()->for($this->user)
            ->income(2800, 2.5)
            ->at(MilestoneAnchor::Age, 67)
            ->create();

        $this->get(route('retirement.index'))
            ->assertOk()
            ->assertSee('What else happens along the way')
            ->assertSee('At age 67')
            ->assertSee('$2,800.00 a month in today’s money, rising 2.5% a year.');
    }

    public function test_a_strategys_milestones_appear_on_its_own_card(): void
    {
        $this->account();
        $strategy = $this->strategy();

        RetirementMilestone::factory()->forStrategy($strategy)
            ->ofType('return_change', ['account_id' => null, 'return_pct' => 3.5])
            ->at(MilestoneAnchor::Retirement, 0)
            ->create();

        $this->get(route('retirement.strategies.index'))
            ->assertOk()
            ->assertSee('What this strategy changes along the way')
            ->assertSee('At retirement')
            ->assertSee('Everything earns 3.5% from then on.');
    }

    public function test_a_shift_dated_after_retirement_is_flagged_on_the_card(): void
    {
        $a = $this->account();
        $b = $this->account('Bond fund');

        RetirementMilestone::factory()->for($this->user)
            ->allocationShift($a->id, $b->id, 40)
            ->at(MilestoneAnchor::Age, 80)
            ->create();

        $this->get(route('retirement.index'))
            ->assertOk()
            ->assertSee('drawn down as one pot', false);
    }

    // ------------------------------------------------------------------- apply

    /**
     * The divergence from DebtPlanApplier, and the point of it: there is nothing
     * to write, so adopting a strategy moves its timeline onto the situation and
     * every course inherits it from there.
     */
    public function test_applying_a_strategy_adopts_its_milestones(): void
    {
        $this->account();
        $strategy = $this->strategy();

        $milestone = RetirementMilestone::factory()->forStrategy($strategy)
            ->income(1900)
            ->at(MilestoneAnchor::Age, 67)
            ->create();

        $this->post(route('retirement.strategies.apply', $strategy))->assertRedirect();

        $this->assertNull($milestone->refresh()->strategy_id);
        $this->assertNotNull($strategy->refresh()->applied_at);
    }

    public function test_the_confirm_modal_names_each_milestone_before_anything_moves(): void
    {
        $this->account();
        $strategy = $this->strategy();

        RetirementMilestone::factory()->forStrategy($strategy)
            ->income(1900)
            ->at(MilestoneAnchor::Age, 67)
            ->create();

        $this->get(route('retirement.strategies.index'))
            ->assertOk()
            ->assertSee('Milestones this adopts')
            ->assertSee('$1,900.00 a month, never rising.');
    }

    /**
     * A strategy stating no rates and no age used to preview empty and hide the
     * Apply button. Milestones are a thing it states, so they have to count.
     */
    public function test_a_strategy_stating_only_milestones_is_still_worth_applying(): void
    {
        $this->account();
        $strategy = RetirementStrategy::factory()->for($this->user)->create([
            'name' => 'Just the plan',
            'risk_profile' => RiskProfile::Custom,
            'expected_return_pct' => null,
            'retirement_age' => null,
            'monthly_contribution' => null,
        ]);

        RetirementMilestone::factory()->forStrategy($strategy)
            ->oneOff(150000)
            ->at(MilestoneAnchor::Year, 2040)
            ->create();

        $this->get(route('retirement.strategies.index'))
            ->assertOk()
            ->assertSee('Apply');
    }

    public function test_a_new_income_says_how_it_rises(): void
    {
        $post = fn (array $params) => $this->postJson(route('retirement.milestones.store'), [
            'type' => 'income_stream', 'anchor' => 'age', 'anchor_offset' => 67, 'params' => ['monthly_amount' => '2850'] + $params,
        ]);

        $post(['rises' => 'rate'])->assertStatus(422)->assertJsonValidationErrors('params.growth_pct');
        $post(['rises' => 'sometimes'])->assertStatus(422)->assertJsonValidationErrors('params.rises');
        $post(['rises' => 'inflation'])->assertRedirect();

        $this->assertSame('inflation', RetirementMilestone::sole()->params['rises']);
    }

    public function test_an_older_flat_income_is_answered_from_the_list_in_one_click(): void
    {
        $this->account();
        $milestone = RetirementMilestone::factory()->for($this->user)
            ->ofType('income_stream', ['monthly_amount' => 2850, 'growth_pct' => null])
            ->at(MilestoneAnchor::Age, 67)->create(['note' => 'Social Security']);

        $this->get(route('retirement.index'))->assertOk()
            ->assertSee('This stays at $2,850.00 every year')
            ->assertSee('Rise with prices')
            ->assertSee('Keep it fixed')
            ->assertSee('name="params[rises]" value="inflation"', false);

        // Exactly what the button's form carries.
        $this->put(route('retirement.milestones.update', $milestone), [
            'anchor' => 'age', 'anchor_offset' => 67, 'note' => 'Social Security',
            'params' => ['rises' => 'inflation', 'monthly_amount' => '2850', 'growth_pct' => ''],
        ])->assertSessionHasNoErrors()->assertRedirect();

        $this->assertSame('Social Security', $milestone->refresh()->note);
        $this->get(route('retirement.index'))->assertOk()
            ->assertSee('$2,850.00 a month in today’s money, rising with prices.')
            ->assertDontSee('Keep it fixed');
    }

    public function test_the_chart_labels_a_calendar_year_as_that_year(): void
    {
        // January 2030 is 37 months from here, which rounds to 2029.
        $this->travelTo('2026-12-27 12:00:00');
        $this->account();
        RetirementMilestone::factory()->for($this->user)->oneOff(5000)->at(MilestoneAnchor::Year, 2030)->create();

        $this->get(route('retirement.index'))->assertOk()
            ->assertViewHas('curve', fn (array $curve) => $curve['milestones'][0]['year'] === 2030
                && $curve['milestones'][0]['offset'] === 3.083);
    }
}
