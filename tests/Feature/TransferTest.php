<?php

namespace Tests\Feature;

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
}
