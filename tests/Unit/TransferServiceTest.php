<?php

namespace Tests\Unit;

use App\Models\Account;
use App\Models\Category;
use App\Models\Transaction;
use App\Models\User;
use App\Services\TransferService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TransferServiceTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Account $checking;

    private Account $savings;

    private TransferService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create();
        $this->checking = Account::factory()->for($this->user)->create(['name' => 'Checking']);
        $this->savings = Account::factory()->for($this->user)->create(['name' => 'Savings']);
        $this->service = new TransferService;
    }

    public function test_create_builds_cross_linked_pair(): void
    {
        $category = Category::factory()->for($this->user)->create(['name' => 'Savings Contribution']);

        $out = $this->service->create($this->checking, $this->savings, [
            'date' => '2026-03-15',
            'amount' => 250,
            'memo' => 'monthly move',
            'category_id' => $category->id,
        ]);

        $in = $out->transferPeer;
        $this->assertSame('-250.00', $out->amount);
        $this->assertSame('250.00', $in->amount);
        $this->assertSame($this->checking->id, $out->account_id);
        $this->assertSame($this->savings->id, $in->account_id);
        $this->assertSame($out->id, $in->transfer_id);
        $this->assertSame('Transfer to Savings', $out->payee);
        $this->assertSame('Transfer from Checking', $in->payee);
        $this->assertSame($category->id, $out->category_id);
        $this->assertNull($in->category_id, 'category must live on the outflow leg only');
        $this->assertSame('monthly move', $in->memo);
    }

    public function test_update_from_either_leg_syncs_the_pair(): void
    {
        $out = $this->service->create($this->checking, $this->savings, [
            'date' => '2026-03-15', 'amount' => 250,
        ]);
        $in = $out->transferPeer;

        // Edit the inflow leg: new amount and date must reach the outflow leg.
        $this->service->update($in, ['date' => '2026-03-20', 'amount' => 300, 'memo' => 'bumped']);

        $out->refresh();
        $in->refresh();
        $this->assertSame('-300.00', $out->amount);
        $this->assertSame('300.00', $in->amount);
        $this->assertSame('2026-03-20', $out->date->toDateString());
        $this->assertSame('bumped', $out->memo);
    }

    public function test_update_can_move_the_peer_to_another_account(): void
    {
        $brokerage = Account::factory()->for($this->user)->create(['name' => 'Brokerage']);
        $out = $this->service->create($this->checking, $this->savings, [
            'date' => '2026-03-15', 'amount' => 100,
        ]);

        $this->service->update($out, [
            'date' => '2026-03-15', 'amount' => 100,
            'transfer_account_id' => $brokerage->id,
        ]);

        $in = $out->refresh()->transferPeer;
        $this->assertSame($brokerage->id, $in->account_id);
        $this->assertSame('Transfer to Brokerage', $out->payee);
        $this->assertSame('Transfer from Checking', $in->payee);
    }

    public function test_delete_removes_both_legs(): void
    {
        $out = $this->service->create($this->checking, $this->savings, [
            'date' => '2026-03-15', 'amount' => 50,
        ]);
        $inId = $out->transferPeer->id;

        $this->service->delete($out->transferPeer);

        $this->assertSame(0, Transaction::query()->count());
        $this->assertDatabaseMissing('transactions', ['id' => $out->id]);
        $this->assertDatabaseMissing('transactions', ['id' => $inId]);
    }
}
