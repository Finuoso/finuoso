<?php

namespace Tests\Feature;

use App\Enactment\EnactmentAction;
use App\Enactment\EnactmentKind;
use App\Models\DebtAccount;
use App\Models\DebtPlan;
use App\Models\DebtPlanAction;
use App\Models\EnactmentItem;
use App\Models\User;
use App\Services\EnactmentRecorder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The follow-ups page, and the two endpoints that answer it.
 *
 * The invariant worth defending here is the one that licenses the feature at
 * all: **ticking moves nothing**. The debt Overview refuses to offer a button
 * for cutting spending because "a control that only recorded the intention
 * would be a plan to spend less rather than spending less"; a follow-up escapes
 * that objection only by being inert.
 */
class EnactmentTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->signIn();
    }

    private function item(array $attributes = []): EnactmentItem
    {
        return EnactmentItem::create($attributes + [
            'user_id' => $this->user->id,
            'source_type' => EnactmentItem::SOURCE_DEBT_PLAN,
            'source_id' => 1,
            'source_label' => 'Snowball 2027',
            'kind' => EnactmentKind::RequestRate,
            'subject' => 'Chase',
            'title' => 'Get Chase onto 4.9%.',
            'detail' => 'Finuoso is projecting this card at 4.9% from today.',
            'sort_order' => 0,
            'applied_at' => now(),
        ]);
    }

    public function test_the_page_lists_open_items_under_the_apply_that_caused_them(): void
    {
        $this->item();

        $this->get('/follow-ups')
            ->assertOk()
            ->assertSee('Get Chase onto 4.9%.')
            ->assertSee('Snowball 2027')
            // The counterparty, derived from the kind rather than stored.
            ->assertSee('The debt’s issuer', false);
    }

    public function test_an_empty_list_says_so_rather_than_rendering_a_bare_page(): void
    {
        $this->get('/follow-ups')
            ->assertOk()
            ->assertSee('Nothing to do out in the world right now.');
    }

    public function test_ticking_and_unticking_both_work(): void
    {
        $item = $this->item();

        $this->putJson("/follow-ups/{$item->id}", ['done' => true])
            ->assertOk()
            ->assertJson(['done' => true]);
        $this->assertNotNull($item->fresh()->completed_at);

        // A mis-tick is a lie in the other direction, so the control has to go
        // both ways.
        $this->putJson("/follow-ups/{$item->id}", ['done' => false])
            ->assertOk()
            ->assertJson(['done' => false]);
        $this->assertNull($item->fresh()->completed_at);
    }

    public function test_a_done_item_moves_into_the_collapsed_history_section(): void
    {
        $item = $this->item();
        $item->forceFill(['completed_at' => now()])->save();

        $this->get('/follow-ups')
            ->assertOk()
            ->assertSee('Done <span class="text-body-secondary">(1)</span>', false)
            // Nothing is left open, so the empty state speaks for the live list.
            ->assertSee('Nothing to do out in the world right now.');
    }

    public function test_an_item_can_be_removed_when_it_was_never_the_users_to_do(): void
    {
        $item = $this->item();

        $this->deleteJson("/follow-ups/{$item->id}")->assertOk();

        $this->assertDatabaseMissing('enactment_items', ['id' => $item->id]);
    }

    public function test_another_users_item_is_not_reachable(): void
    {
        $item = $this->item();

        $this->signIn(User::factory()->create());

        $this->putJson("/follow-ups/{$item->id}", ['done' => true])->assertNotFound();
        $this->deleteJson("/follow-ups/{$item->id}")->assertNotFound();
        $this->get('/follow-ups')->assertOk()->assertDontSee('Get Chase onto 4.9%.');
    }

    /**
     * Applying is what writes these, and it writes them inside the same
     * transaction as the debt rewrites they are about.
     */
    public function test_applying_a_plan_writes_its_follow_ups_and_names_the_count(): void
    {
        $debt = DebtAccount::forceCreate([
            'user_id' => $this->user->id, 'name' => 'Chase',
            'balance' => 5000, 'apr_pct' => 22.99, 'minimum_payment' => 100,
        ]);

        $plan = DebtPlan::forceCreate([
            'user_id' => $this->user->id, 'name' => 'Refi', 'strategy' => 'avalanche', 'rollover' => true,
        ]);
        DebtPlanAction::forceCreate([
            'user_id' => $this->user->id, 'plan_id' => $plan->id, 'sort_order' => 0,
            'type' => 'rate_change', 'params' => ['debt_id' => $debt->id, 'apr_pct' => 4.9],
        ]);

        $this->post("/debt-plans/{$plan->id}/apply")
            ->assertRedirect('/debt-advisor/plans')
            ->assertSessionHas('status', 'Refi is now your current course. 1 thing to go do outside Finuoso.');

        $this->assertDatabaseHas('enactment_items', [
            'user_id' => $this->user->id,
            'source_type' => EnactmentItem::SOURCE_DEBT_PLAN,
            'source_id' => $plan->id,
            'title' => 'Get Chase onto 4.9%.',
        ]);

        // And the tab the apply lands on carries the card.
        $this->get('/debt-advisor/plans')->assertOk()->assertSee('What to go do now');
    }

    /**
     * An applied plan stays live and editable, so re-applying an edited one is
     * ordinary. Without superseding, the reader would be left with two
     * near-identical unticked promises and no way to tell which was live.
     */
    public function test_re_applying_replaces_what_is_still_open_and_keeps_what_is_done(): void
    {
        $done = $this->item(['title' => 'Already did this', 'source_id' => 7]);
        $done->forceFill(['completed_at' => now()])->save();
        $open = $this->item(['title' => 'Still to do', 'source_id' => 7]);

        app(EnactmentRecorder::class)->record(
            EnactmentItem::SOURCE_DEBT_PLAN,
            7,
            'Snowball 2027',
            [new EnactmentAction(
                kind: EnactmentKind::RequestRate,
                subject: 'Chase',
                title: 'The new instruction',
            )],
        );

        $this->assertDatabaseMissing('enactment_items', ['id' => $open->id]);
        $this->assertDatabaseHas('enactment_items', ['id' => $done->id]);
        $this->assertDatabaseHas('enactment_items', ['title' => 'The new instruction']);
    }

    /**
     * A follow-up from one feature must not supersede another's, or applying a
     * retirement strategy would quietly wipe the debt errands.
     */
    public function test_superseding_is_scoped_to_one_source(): void
    {
        $debtItem = $this->item(['source_id' => 7]);

        app(EnactmentRecorder::class)->record(
            EnactmentItem::SOURCE_RETIREMENT_STRATEGY,
            7,
            'Steady',
            [],
        );

        $this->assertDatabaseHas('enactment_items', ['id' => $debtItem->id]);
    }

    /** The controls belong on screen, not on paper — the list is ticked with a pen. */
    public function test_the_page_keeps_its_controls_off_the_printed_copy(): void
    {
        $this->item();

        $html = $this->get('/follow-ups')->assertOk()->getContent();

        $this->assertStringContainsString('enactment-remove', $html);
        $this->assertStringContainsString('d-print-none', $html);
        // The tick itself stays a real input so it can be filled in by hand.
        $this->assertStringContainsString('enactment-toggle', $html);
    }
}
