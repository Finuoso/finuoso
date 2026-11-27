<?php

namespace Tests\Unit;

use App\Models\Account;
use App\Models\DebtAccount;
use App\Models\EnactmentItem;
use App\Models\SavingsGoal;
use App\Models\Transaction;
use App\Models\User;
use App\Services\CloseoutService;
use App\Support\CloseoutRequest;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

/**
 * The arithmetic and the writes, with no request in the way.
 *
 * The cases worth pinning are the ones a simpler implementation gets wrong: the
 * freeze-then-detach ordering on a linked goal, the cents-exact leftover, and
 * the three separate reasons a close-out writes no follow-up.
 */
class CloseoutServiceTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private CloseoutService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        Auth::setUser($this->user);
        $this->service = app(CloseoutService::class);
    }

    public function test_finishing_a_goal_records_what_was_spent_and_keeps_the_leftover(): void
    {
        $goal = $this->goal(current: 8900);

        $this->service->apply(new CloseoutRequest(
            goal: $goal, debt: null, amount: 8400, alreadyPaid: true, note: 'a new roof',
        ));

        $goal->refresh();

        $this->assertTrue($goal->isClosed());
        $this->assertSame('8400.00', $goal->closed_spent);
        $this->assertSame('a new roof', $goal->closed_note);
        // The leftover stays in current_amount, which is what closedLeftover()
        // names — the two halves still describe the balance it closed at.
        $this->assertSame('500.00', $goal->current_amount);
        $this->assertSame(500.0, $goal->closedLeftover());
    }

    /**
     * The ordering that a simpler implementation gets wrong. A linked goal's
     * currentAmount() is a live SUM over accounts, so it has to be frozen and
     * detached *before* a closing balance is written — otherwise the write lands
     * on a column nothing reads and the goal goes on reporting the ledger.
     */
    public function test_finishing_a_linked_goal_freezes_and_detaches_it(): void
    {
        $account = Account::factory()->for($this->user)->create(['starting_balance' => 0]);
        Transaction::factory()->for($account)->for($this->user)->create(['amount' => 6000]);

        $goal = $this->goal(current: 0);
        $goal->accounts()->attach($account);
        $goal->load('accounts');

        $this->assertSame(6000.0, $goal->currentAmount());

        $this->service->apply(new CloseoutRequest(
            goal: $goal, debt: null, amount: 4000, alreadyPaid: true,
        ));

        $goal->refresh();

        $this->assertCount(0, $goal->accounts);
        $this->assertSame('2000.00', $goal->current_amount);
        // The ledger is untouched: closing a goal is not a statement about the
        // account it was reading.
        $this->assertSame(6000.0, $account->fresh()->currentBalance());
    }

    public function test_the_joint_case_closes_both_records_and_zeroes_the_debt(): void
    {
        $goal = $this->goal(current: 8900);
        $debt = $this->debt(balance: 8400, minimum: 340);

        $this->service->apply(new CloseoutRequest(
            goal: $goal, debt: $debt, amount: 8400, alreadyPaid: true,
        ));

        $goal->refresh();
        $debt->refresh();

        $this->assertTrue($goal->isClosed());
        $this->assertTrue($debt->isClosed());
        $this->assertSame('0.00', $debt->balance);
        // What was cleared is kept, which is what the Finished row prints and
        // what Reopen restores.
        $this->assertSame('8400.00', $debt->closed_balance);
        // Nothing else is touched — that is what makes Reopen restore the debt
        // rather than a husk of it.
        $this->assertSame('340.00', $debt->minimum_payment);
        // The note defaults to the partner's name, frozen at write time.
        $this->assertSame($debt->name, $goal->closed_note);
    }

    public function test_a_payment_still_to_come_writes_one_follow_up(): void
    {
        $goal = $this->goal(current: 8900);
        $debt = $this->debt(balance: 8400, minimum: 340);

        $this->service->apply(new CloseoutRequest(
            goal: $goal, debt: $debt, amount: 8400, alreadyPaid: false,
        ));

        $items = EnactmentItem::forUser()->get();

        $this->assertCount(1, $items);
        $this->assertSame(EnactmentItem::SOURCE_CLOSEOUT, $items[0]->source_type);
        // source_id is the debt, never the goal — a goal closing alone emits
        // nothing, so the recorder's superseding rule has a debt to key on.
        $this->assertSame($debt->id, (int) $items[0]->source_id);
        $this->assertStringContainsString('from '.$goal->name, $items[0]->title);
        // The honesty clause quotes the figures as they were *before* the write.
        $this->assertStringContainsString('$8,400.00', $items[0]->title);
        $this->assertStringContainsString('neither is true', $items[0]->detail);
    }

    /**
     * Three silences, and they are different. Only the first is a rule about
     * what the app can honestly say; the other two are ordinary.
     */
    public function test_nothing_is_emitted_without_a_counterparty_or_a_payment_to_come(): void
    {
        // A goal spent on its own purpose: nobody to settle with.
        $this->service->apply(new CloseoutRequest(
            goal: $this->goal(current: 5000), debt: null, amount: 5000, alreadyPaid: false,
        ));

        // A debt already paid: no errand left.
        $this->service->apply(new CloseoutRequest(
            goal: null, debt: $this->debt(balance: 1000), amount: 1000, alreadyPaid: true,
        ));

        // Nothing moving at all.
        $this->service->apply(new CloseoutRequest(
            goal: $this->goal(current: 200), debt: $this->debt(balance: 900), amount: 0, alreadyPaid: false,
        ));

        $this->assertSame(0, EnactmentItem::forUser()->count());
    }

    public function test_a_leftover_can_be_moved_into_another_goal(): void
    {
        $goal = $this->goal(current: 9000);
        $other = $this->goal(current: 250);

        $this->service->apply(new CloseoutRequest(
            goal: $goal, debt: null, amount: 8400, alreadyPaid: true, leftoverTo: $other,
        ));

        $this->assertSame('850.00', $other->fresh()->current_amount);
        $this->assertSame('600.00', $goal->fresh()->current_amount);
    }

    public function test_reopening_restores_a_debts_balance_and_drops_its_open_follow_ups(): void
    {
        $debt = $this->debt(balance: 8400, minimum: 340);

        $this->service->apply(new CloseoutRequest(
            goal: null, debt: $debt, amount: 8400, alreadyPaid: false,
        ));

        $this->assertSame(1, EnactmentItem::forUser()->open()->count());

        $this->service->reopen($debt->fresh());

        $debt->refresh();

        $this->assertFalse($debt->isClosed());
        $this->assertSame('8400.00', $debt->balance);
        $this->assertNull($debt->closed_balance);
        // The promise went with it: a reader reopening the debt is saying the
        // payment did not happen at all.
        $this->assertSame(0, EnactmentItem::forUser()->open()->count());
    }

    /**
     * A ticked follow-up records something the reader actually did, which no
     * later edit undoes — the recorder's own rule, and reopen must respect it.
     */
    public function test_reopening_keeps_a_follow_up_that_was_already_ticked(): void
    {
        $debt = $this->debt(balance: 500);

        $this->service->apply(new CloseoutRequest(
            goal: null, debt: $debt, amount: 500, alreadyPaid: false,
        ));

        EnactmentItem::forUser()->first()->forceFill(['completed_at' => now()])->save();

        $this->service->reopen($debt->fresh());

        $this->assertSame(1, EnactmentItem::forUser()->done()->count());
    }

    public function test_the_preview_writes_nothing(): void
    {
        $goal = $this->goal(current: 9000);
        $debt = $this->debt(balance: 8400, minimum: 340);

        $preview = $this->service->preview(new CloseoutRequest(
            goal: $goal, debt: $debt, amount: 8400, alreadyPaid: false,
        ));

        $this->assertSame(600.0, $preview->leftover);
        // The *stored* minimum, not the clamped one: a debt already at $0 would
        // clamp to nothing and report that finishing it frees nothing.
        $this->assertSame(340.0, $preview->freedPayment);
        $this->assertTrue($preview->writesFollowUp);
        $this->assertNull($preview->noFollowUpReason);

        $this->assertFalse($goal->fresh()->isClosed());
        $this->assertFalse($debt->fresh()->isClosed());
        $this->assertSame(0, EnactmentItem::forUser()->count());
    }

    public function test_a_goal_closed_against_more_than_it_holds_leaves_nothing_over(): void
    {
        $goal = $this->goal(current: 300);

        $this->service->apply(new CloseoutRequest(
            goal: $goal, debt: null, amount: 900, alreadyPaid: true,
        ));

        // Clamped rather than negative, the same rule Account::deleting and
        // AccountLinkReleaser both apply to a "saved so far".
        $this->assertSame('0.00', $goal->fresh()->current_amount);
    }

    private function goal(float $current): SavingsGoal
    {
        return SavingsGoal::factory()->for($this->user)->create([
            'target_amount' => 9000,
            'current_amount' => $current,
        ]);
    }

    private function debt(float $balance, float $minimum = 100): DebtAccount
    {
        return DebtAccount::factory()->for($this->user)->create([
            'balance' => $balance,
            'minimum_payment' => $minimum,
        ]);
    }
}
