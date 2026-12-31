<?php

namespace Tests\Feature;

use App\Enums\TransactionSource;
use App\Models\Account;
use App\Models\Transaction;
use App\Models\User;
use App\Services\TransferService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TransferTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Account $checking;

    private Account $savings;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->signIn();
        $this->checking = Account::factory()->for($this->user)->create(['name' => 'Checking']);
        $this->savings = Account::factory()->for($this->user)->create(['name' => 'Savings']);
    }

    public function test_store_with_is_transfer_creates_linked_pair(): void
    {
        $this->post("/accounts/{$this->checking->id}/transactions", [
            'date' => '2026-04-01',
            'amount' => 200,
            'direction' => 'outflow',
            'is_transfer' => 1,
            'transfer_account_id' => $this->savings->id,
        ])->assertRedirect("/accounts/{$this->checking->id}/ledger");

        $out = Transaction::query()->where('account_id', $this->checking->id)->firstOrFail();
        $in = Transaction::query()->where('account_id', $this->savings->id)->firstOrFail();
        $this->assertSame('-200.00', $out->amount);
        $this->assertSame('200.00', $in->amount);
        $this->assertSame($in->id, $out->transfer_id);
        $this->assertSame($out->id, $in->transfer_id);
    }

    public function test_inflow_direction_swaps_source_and_destination(): void
    {
        $this->post("/accounts/{$this->checking->id}/transactions", [
            'date' => '2026-04-01',
            'amount' => 75,
            'direction' => 'inflow',
            'is_transfer' => 1,
            'transfer_account_id' => $this->savings->id,
        ])->assertRedirect();

        $this->assertSame('75.00', Transaction::query()->where('account_id', $this->checking->id)->firstOrFail()->amount);
        $this->assertSame('-75.00', Transaction::query()->where('account_id', $this->savings->id)->firstOrFail()->amount);
    }

    public function test_updating_one_leg_syncs_the_peer(): void
    {
        $out = app(TransferService::class)->create($this->checking, $this->savings, [
            'date' => '2026-04-01', 'amount' => 100,
        ]);

        $this->put("/transactions/{$out->id}", [
            'date' => '2026-04-05',
            'amount' => 150,
            'transfer_account_id' => $this->savings->id,
        ])->assertRedirect("/accounts/{$this->checking->id}/ledger");

        $this->assertSame('-150.00', $out->refresh()->amount);
        $this->assertSame('150.00', $out->transferPeer->amount);
        $this->assertSame('2026-04-05', $out->transferPeer->date->toDateString());
    }

    public function test_deleting_one_leg_removes_both(): void
    {
        $out = app(TransferService::class)->create($this->checking, $this->savings, [
            'date' => '2026-04-01', 'amount' => 100,
        ]);

        $this->delete("/transactions/{$out->transferPeer->id}")
            ->assertRedirect("/accounts/{$this->savings->id}/ledger");

        $this->assertSame(0, Transaction::query()->count());
    }

    public function test_transfer_to_same_or_foreign_account_is_rejected(): void
    {
        $foreign = Account::factory()->create();

        $this->post("/accounts/{$this->checking->id}/transactions", [
            'date' => '2026-04-01',
            'amount' => 10,
            'direction' => 'outflow',
            'is_transfer' => 1,
            'transfer_account_id' => $this->checking->id,
        ])->assertSessionHasErrors('transfer_account_id');

        $this->post("/accounts/{$this->checking->id}/transactions", [
            'date' => '2026-04-01',
            'amount' => 10,
            'direction' => 'outflow',
            'is_transfer' => 1,
            'transfer_account_id' => $foreign->id,
        ])->assertSessionHasErrors('transfer_account_id');
    }

    /** The dialog's two states: the hidden 0 beside the tick is what makes an untick a decision. */
    public function test_the_change_the_other_side_tick_is_a_decision_only_when_posted(): void
    {
        $out = app(TransferService::class)->create($this->checking, $this->savings, ['date' => '2026-04-01', 'amount' => 100]);
        $body = ['date' => '2026-04-05', 'amount' => 100, 'payee' => 'Transfer to Savings', 'transfer_account_id' => $this->savings->id];

        $this->put("/transactions/{$out->id}", $body + ['change_peer' => 0])->assertSessionHasNoErrors();
        $this->assertSame('2026-04-01', $out->transferPeer->fresh()->date->toDateString());

        $this->put("/transactions/{$out->id}", ['date' => '2026-04-06'] + $body)->assertSessionHasNoErrors();
        $this->assertSame('2026-04-06', $out->transferPeer->fresh()->date->toDateString());
    }

    public function test_deleting_a_bank_side_names_what_stays(): void
    {
        $out = app(TransferService::class)->create($this->checking, $this->savings, ['date' => '2026-04-01', 'amount' => 100]);
        $in = $out->transferPeer;
        $in->forceFill(['source' => TransactionSource::Sync])->save();

        $this->get("/accounts/{$this->checking->id}/ledger")->assertOk()
            ->assertSee('data-transfer-locked="1"', false)
            ->assertSee('data-transfer-account-locked="1"', false)
            ->assertSee('The one in Savings stays');

        $this->delete("/transactions/{$out->id}")
            ->assertSessionHas('status', 'Transaction deleted. The other side stays in Savings.');
        $this->assertNull($in->fresh()->transfer_id);
    }

    public function test_unlink_is_the_owners_and_only_for_a_transfer(): void
    {
        $out = app(TransferService::class)->create($this->checking, $this->savings, ['date' => '2026-04-01', 'amount' => 100]);

        $this->post("/transactions/{$out->id}/unlink")->assertRedirect("/accounts/{$this->checking->id}/ledger");
        $this->assertNull($out->fresh()->transfer_id);
        $this->assertSame(2, Transaction::query()->count());
        $this->post("/transactions/{$out->id}/unlink")->assertNotFound();

        $other = Account::factory()->create();
        $theirs = app(TransferService::class)->create($other, Account::factory()->for($other->user)->create(), ['date' => '2026-04-01', 'amount' => 5]);
        $this->post("/transactions/{$theirs->id}/unlink")->assertNotFound();
        $this->assertNotNull($theirs->fresh()->transfer_id);
    }

    /** The title follows the account's name; the payee is whatever a bank or a reader wrote. */
    public function test_the_row_says_which_account_whatever_the_payee_reads(): void
    {
        $out = app(TransferService::class)->create($this->checking, $this->savings, ['date' => '2026-04-01', 'amount' => 100]);
        $out->update(['payee' => 'Online Transfer to SAV 1234']);
        $this->savings->update(['name' => 'Rainy Day']);

        $this->get("/accounts/{$this->checking->id}/ledger")->assertOk()
            ->assertSee('title="Online Transfer to SAV 1234 (Transfer to Rainy Day)"', false)
            ->assertSee('Online Transfer to SAV 1234');
        $this->get("/accounts/{$this->savings->id}/ledger")->assertOk()
            ->assertSee('title="Transfer from Checking"', false);
    }
}
