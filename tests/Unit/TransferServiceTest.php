<?php

namespace Tests\Unit;

use App\Enums\AccountType;
use App\Enums\CashFlow;
use App\Enums\TransactionSource;
use App\Models\Account;
use App\Models\Category;
use App\Models\Transaction;
use App\Models\User;
use App\Services\TransactionSummaryService;
use App\Services\TransferService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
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
        $category = Category::factory()->for($this->user)->create(['name' => 'Savings Contribution', 'cash_flow' => CashFlow::Expense]);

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
        $this->assertNull($in->category_id, 'a transfer has one category');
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

    /** The other side follows what this edit changed, never what it happened to differ in. */
    public function test_an_edit_carries_only_what_it_changed_to_the_other_side(): void
    {
        $out = $this->pair();
        $in = $out->transferPeer;
        $in->update(['date' => '2026-03-17', 'memo' => 'posted']);

        $this->service->update($out->fresh(), ['date' => '2026-03-15', 'amount' => 300, 'memo' => null]);

        $in->refresh();
        $this->assertSame('300.00', $in->amount);
        $this->assertSame('2026-03-17', $in->date->toDateString());
        $this->assertSame('posted', $in->memo);
    }

    public function test_leaving_the_other_side_alone_still_moves_the_amount(): void
    {
        $out = $this->pair();

        $this->service->update($out, ['date' => '2026-03-20', 'amount' => 300, 'memo' => 'mine', 'change_peer' => false]);

        $in = $out->transferPeer->fresh();
        $this->assertSame('300.00', $in->amount);
        $this->assertSame('2026-03-15', $in->date->toDateString());
        $this->assertNull($in->memo);
    }

    public function test_a_name_somebody_wrote_survives_edits_and_a_moved_account(): void
    {
        $brokerage = Account::factory()->for($this->user)->create(['name' => 'Brokerage']);
        $out = $this->pair();

        $this->service->update($out, ['date' => '2026-03-15', 'amount' => 250, 'payee' => 'Rainy day']);
        $this->service->update($out->fresh(), ['date' => '2026-03-15', 'amount' => 250, 'payee' => 'Rainy day', 'transfer_account_id' => $brokerage->id]);

        $out->refresh();
        $this->assertSame('Rainy day', $out->payee);
        $this->assertSame('Transfer from Checking', $out->transferPeer->payee);
        $this->assertSame('Transfer to Brokerage', $out->transferLabel());
    }

    /**
     * A bank states its own row: a synced or imported side, and a hand-entered
     * one a held bank row was matched to, which keeps its Manual source.
     */
    #[DataProvider('bankRecords')]
    public function test_a_bank_record_on_either_side_locks_the_amount_and_keeps_the_other_side(array $fact, bool $onPeer): void
    {
        $out = $this->pair();
        $in = $out->transferPeer;
        ($onPeer ? $in : $out)->forceFill($fact)->save();

        $this->service->update($out->fresh(), ['date' => '2026-03-16', 'amount' => 250, 'memo' => 'mine', 'change_peer' => true]);
        $this->assertSame('2026-03-16', $out->fresh()->date->toDateString());
        $this->assertSame('2026-03-15', $in->fresh()->date->toDateString(), 'the other side is its own record');

        try {
            $this->service->update($out->fresh(), ['date' => '2026-03-16', 'amount' => 251]);
            $this->fail('the amount should be refused');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('amount', $e->errors());
        }

        $this->assertFalse($this->service->delete($out->fresh()));
        $this->assertNull($out->fresh());
        $this->assertNull($in->fresh()->transfer_id);
    }

    public static function bankRecords(): array
    {
        return [
            'this side synced' => [['source' => TransactionSource::Sync], false],
            'other side synced' => [['source' => TransactionSource::Sync], true],
            'other side imported' => [['source' => TransactionSource::Import], true],
            'other side matched to a bank row' => [['external_id' => 'bank-1'], true],
        ];
    }

    public function test_a_bank_record_does_not_leave_its_account(): void
    {
        $brokerage = Account::factory()->for($this->user)->create();
        $out = $this->pair();
        $out->transferPeer->forceFill(['source' => TransactionSource::Sync])->save();

        $this->expectException(ValidationException::class);
        $this->service->update($out->fresh(), ['date' => '2026-03-15', 'amount' => 250, 'transfer_account_id' => $brokerage->id]);
    }

    public function test_unlink_leaves_both_rows_as_they_read(): void
    {
        $out = $this->pair();
        $in = $out->transferPeer;

        $this->service->unlink($out);

        $this->assertNull($out->fresh()->transfer_id);
        $this->assertNull($in->fresh()->transfer_id);
        $this->assertSame('-250.00', $out->fresh()->amount);
        $this->assertSame('Transfer from Checking', $in->fresh()->payee);
    }

    /**
     * The reader picks a category and never a side, so what matters is what the
     * worksheet then reads: income that arrived is income, and money coming
     * back to checking takes away from the line it left under.
     */
    #[DataProvider('placements')]
    public function test_a_category_lands_where_the_worksheet_reads_it_right(AccountType $from, AccountType $to, CashFlow $flow, bool $incoming, string $reads): void
    {
        $this->actingAs($this->user);
        $a = Account::factory()->for($this->user)->create(['type' => $from]);
        $b = Account::factory()->for($this->user)->create(['type' => $to]);
        $category = Category::factory()->for($this->user)->create(['cash_flow' => $flow]);

        $out = $this->service->create($a, $b, ['date' => '2026-03-15', 'amount' => 100, 'category_id' => $category->id])->fresh();

        $this->assertSame($incoming ? null : $category->id, $out->category_id);
        $this->assertSame($incoming ? $category->id : null, $out->transferPeer->category_id);
        $this->assertSame([$category->id.'_3' => $reads], (new TransactionSummaryService)->totalsForYear(2026));
    }

    public static function placements(): array
    {
        [$checking, $savings, $card, $ira, $cash] = [AccountType::Checking, AccountType::Savings, AccountType::CreditCard, AccountType::Investment, AccountType::Cash];

        return [
            'income from an IRA' => [$ira, $checking, CashFlow::Income, true, '100.00'],
            'a card payment' => [$checking, $card, CashFlow::Expense, false, '100.00'],
            'an HSA paying back a doctor bill' => [AccountType::Other, $checking, CashFlow::Expense, true, '-100.00'],
            'cash drawn from savings to spend' => [$savings, $cash, CashFlow::Expense, false, '100.00'],
            'a loan paid from savings' => [$savings, AccountType::Loan, CashFlow::Expense, false, '100.00'],
            'income sent back to an IRA' => [$checking, $ira, CashFlow::Income, false, '-100.00'],
            'income between two that are not everyday' => [$ira, $savings, CashFlow::Income, true, '100.00'],
            'income between two everyday accounts' => [$checking, $cash, CashFlow::Income, true, '100.00'],
            'into savings' => [$checking, $savings, CashFlow::Transfer, false, '100.00'],
            'back from savings' => [$savings, $checking, CashFlow::Transfer, true, '-100.00'],
            'back from savings, as cash' => [$savings, $cash, CashFlow::Transfer, true, '-100.00'],
            'between two everyday accounts' => [$checking, $cash, CashFlow::Transfer, false, '100.00'],
            'between two that are not' => [$savings, $ira, CashFlow::Transfer, false, '100.00'],
        ];
    }

    /** One transfer, one category: a new one replaces the old, whichever side either sits on. */
    public function test_recategorizing_moves_the_category_and_never_leaves_two(): void
    {
        $this->actingAs($this->user);
        $expense = Category::factory()->for($this->user)->create(['cash_flow' => CashFlow::Expense]);
        $income = Category::factory()->for($this->user)->create(['cash_flow' => CashFlow::Income]);
        // Neither side everyday, so the two categories belong on different sides.
        [$savings, $ira] = [AccountType::Savings, AccountType::Investment];
        $out = $this->service->create(
            Account::factory()->for($this->user)->create(['type' => $savings]),
            Account::factory()->for($this->user)->create(['type' => $ira]),
            ['date' => '2026-03-15', 'amount' => 250],
        );
        $in = $out->transferPeer;

        $this->service->categorize($out, $expense);
        $this->service->categorize($in->fresh(), $income);
        $this->assertNull($out->fresh()->category_id);
        $this->assertSame($income->id, $in->fresh()->category_id);

        // An edit that says nothing about the category leaves it, and one that clears it clears both.
        $this->service->update($out->fresh(), ['date' => '2026-03-16', 'amount' => 250]);
        $this->assertSame($income->id, $in->fresh()->category_id);
        $this->service->update($out->fresh(), ['date' => '2026-03-16', 'amount' => 250, 'category_id' => null]);
        $this->assertNull($in->fresh()->category_id);
    }

    private function pair(): Transaction
    {
        return $this->service->create($this->checking, $this->savings, ['date' => '2026-03-15', 'amount' => 250]);
    }
}
