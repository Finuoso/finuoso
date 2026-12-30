<?php

namespace Tests\Feature;

use App\Dashboard\Widgets\SavingsGoalSpotlightWidget;
use App\Models\Account;
use App\Models\DebtAccount;
use App\Models\EnactmentItem;
use App\Models\SavingsGoal;
use App\Models\User;
use App\Services\AccountLinkReleaser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The two close-out surfaces, end to end.
 *
 * The service's own arithmetic is CloseoutServiceTest's; what is pinned here is
 * the half only a request can prove — that a closed record leaves every live
 * query, that the two sides cannot name each other's neighbours' records, and
 * that a closed record stops being editable without becoming undeletable.
 */
class CloseoutTest extends TestCase
{
    use RefreshDatabase;

    public function test_finishing_a_goal_against_a_debt_closes_both(): void
    {
        $user = $this->signIn();

        $goal = SavingsGoal::factory()->for($user)->create(['current_amount' => 8900, 'target_amount' => 9000]);
        $debt = DebtAccount::factory()->for($user)->create(['balance' => 8400]);

        $this->post(route('savings-goals.close', $goal), [
            'debt_id' => $debt->id,
            'amount' => 8400,
            'already_paid' => 0,
        ])->assertRedirect(route('savings-goals.index'));

        $this->assertNotNull($goal->fresh()->closed_at);
        $this->assertNotNull($debt->fresh()->closed_at);
        $this->assertSame(1, EnactmentItem::forUser()->open()->count());
    }

    public function test_a_closed_goal_leaves_the_list_for_the_finished_section(): void
    {
        $user = $this->signIn();

        $open = SavingsGoal::factory()->for($user)->create(['name' => 'Vacation']);
        $closed = SavingsGoal::factory()->for($user)->create([
            'name' => 'New Roof',
            'closed_at' => now(),
            'closed_spent' => 8400,
            'closed_note' => 'the roof',
        ]);

        $response = $this->get(route('savings-goals.index'))->assertOk();

        $response->assertSee('Vacation');
        // Still on the page — in the collapsed section, with its own record.
        $response->assertSee('New Roof');
        $response->assertSee('Show finished (1)');
        $response->assertSee('spent on the roof');

        // But out of the live roll-up: "1 goal", not "2 goals".
        $response->assertSee('1 goal');
    }

    public function test_a_closed_debt_leaves_every_projection(): void
    {
        $user = $this->signIn();

        DebtAccount::factory()->for($user)->create(['name' => 'Live Card', 'balance' => 5000]);
        DebtAccount::factory()->for($user)->create([
            'name' => 'Cleared Card',
            'balance' => 0,
            'closed_at' => now(),
            'closed_balance' => 8400,
        ]);

        $response = $this->get(route('debt-advisor.debts'))->assertOk();

        $response->assertSee('Live Card');
        $response->assertSee('Show paid off (1)');
        $response->assertSee('Cleared Card');

        // The Overview projects the portfolio; a closed debt must not be in it.
        $this->get(route('debt-advisor'))->assertOk()->assertDontSee('Cleared Card');
    }

    /**
     * The bug this feature's sweep found: releasing account links used to write
     * a balance back onto a paid-off card, because linkedDebts() did not ask
     * whether the debt was still open.
     */
    public function test_turning_accounts_off_does_not_revive_a_closed_debt(): void
    {
        $user = $this->signIn();

        $account = Account::factory()->for($user)->create(['starting_balance' => -2500]);
        $debt = DebtAccount::factory()->for($user)->create([
            'balance' => 0,
            'account_id' => $account->id,
            'closed_at' => now(),
            'closed_balance' => 2500,
        ]);

        app(AccountLinkReleaser::class)->release();

        $this->assertSame('0.00', $debt->fresh()->balance);
    }

    public function test_a_closed_record_cannot_be_edited_but_can_still_be_deleted(): void
    {
        $user = $this->signIn();

        $goal = SavingsGoal::factory()->for($user)->create(['closed_at' => now()]);
        $debt = DebtAccount::factory()->for($user)->create(['closed_at' => now()]);

        $this->put(route('savings-goals.update', $goal), [
            'name' => 'Renamed', 'target_amount' => 100, 'current_amount' => 0,
        ])->assertNotFound();

        $this->put(route('debts.update', $debt), [
            'name' => 'Renamed', 'balance' => 100, 'apr_pct' => 5, 'minimum_payment' => 10,
        ])->assertNotFound();

        // Closing is "this is finished"; deleting is "I do not want the record".
        $this->delete(route('savings-goals.destroy', $goal))->assertRedirect();
        $this->delete(route('debts.destroy', $debt))->assertRedirect();

        $this->assertNull(SavingsGoal::find($goal->id));
        $this->assertNull(DebtAccount::find($debt->id));
    }

    public function test_reopening_restores_the_balance_a_debt_closed_with(): void
    {
        $user = $this->signIn();

        $debt = DebtAccount::factory()->for($user)->create([
            'balance' => 0, 'closed_at' => now(), 'closed_balance' => 8400,
        ]);

        $this->delete(route('debts.reopen', $debt))->assertRedirect(route('debt-advisor.debts'));

        $debt->refresh();

        $this->assertNull($debt->closed_at);
        $this->assertSame('8400.00', $debt->balance);
    }

    public function test_a_close_out_cannot_name_someone_elses_record(): void
    {
        $user = $this->signIn();

        $goal = SavingsGoal::factory()->for($user)->create(['current_amount' => 500]);
        $theirs = DebtAccount::factory()->for(User::factory()->create())->create(['balance' => 500]);

        $this->post(route('savings-goals.close', $goal), [
            'debt_id' => $theirs->id, 'amount' => 500, 'already_paid' => 1,
        ])->assertSessionHasErrors('debt_id');

        $this->assertNull($goal->fresh()->closed_at);
        $this->assertNull($theirs->fresh()->closed_at);
    }

    /**
     * Without this, a reader could close a goal against a debt they had already
     * paid off, writing a second promise with no balance behind it.
     */
    public function test_a_close_out_cannot_name_an_already_closed_record(): void
    {
        $user = $this->signIn();

        $goal = SavingsGoal::factory()->for($user)->create(['current_amount' => 500]);
        $done = DebtAccount::factory()->for($user)->create(['balance' => 0, 'closed_at' => now()]);

        $this->post(route('savings-goals.close', $goal), [
            'debt_id' => $done->id, 'amount' => 500, 'already_paid' => 1,
        ])->assertSessionHasErrors('debt_id');
    }

    public function test_the_preview_answers_without_writing(): void
    {
        $user = $this->signIn();

        $goal = SavingsGoal::factory()->for($user)->create(['current_amount' => 9000]);
        $debt = DebtAccount::factory()->for($user)->create(['balance' => 8400, 'minimum_payment' => 340]);

        $this->getJson(route('savings-goals.close.preview', $goal).'?'.http_build_query([
            'debt_id' => $debt->id, 'amount' => 8400, 'already_paid' => 0,
        ]))
            ->assertOk()
            ->assertJsonPath('leftover', '600.00')
            ->assertJsonPath('freed_payment', '340.00')
            ->assertJsonPath('writes_follow_up', true);

        $this->assertNull($goal->fresh()->closed_at);
    }

    public function test_the_debt_preview_follows_the_timing_answer(): void
    {
        $user = $this->signIn();

        $debt = DebtAccount::factory()->for($user)->create(['balance' => 8400]);
        $preview = fn (int $paid) => $this->getJson(route('debts.close.preview', $debt).'?'.http_build_query([
            'amount' => 8400, 'already_paid' => $paid,
        ]))->assertOk();

        $preview(0)
            ->assertJsonPath('writes_follow_up', true)
            ->assertJsonPath('no_follow_up_reason', null);

        $preview(1)
            ->assertJsonPath('writes_follow_up', false)
            ->assertJsonPath('no_follow_up_reason', 'Nothing goes on a follow-up list: you have already made this payment.');
    }

    /**
     * Lenient on purpose, the POST /debts/requirement arrangement: the reader is
     * mid-decision and a form they have not finished typing must get an answer,
     * never a 422.
     */
    public function test_the_preview_tolerates_a_half_filled_form(): void
    {
        $user = $this->signIn();

        $goal = SavingsGoal::factory()->for($user)->create(['current_amount' => 500]);

        $this->getJson(route('savings-goals.close.preview', $goal))->assertOk();
    }

    public function test_a_closed_goal_is_not_offered_as_a_spotlight_subject(): void
    {
        $user = $this->signIn();

        SavingsGoal::factory()->for($user)->create(['name' => 'Finished Goal', 'closed_at' => now()]);

        $options = app(SavingsGoalSpotlightWidget::class)->configOptions();

        $this->assertNotContains('Finished Goal', $options);
    }

    public function test_the_follow_ups_page_dates_a_close_out_as_recorded(): void
    {
        $user = $this->signIn();

        $goal = SavingsGoal::factory()->for($user)->create(['current_amount' => 500]);
        $debt = DebtAccount::factory()->for($user)->create(['balance' => 500, 'name' => 'Store Card']);

        $this->post(route('savings-goals.close', $goal), [
            'debt_id' => $debt->id, 'amount' => 500, 'already_paid' => 0,
        ])->assertRedirect();

        // "applied" is a plan's verb; nobody applies having paid off a card.
        // The dash is an &mdash; entity in the markup, so this reads the raw HTML.
        $this->get(route('enactment.index'))->assertOk()->assertSee('&mdash; recorded', false);
    }
}
