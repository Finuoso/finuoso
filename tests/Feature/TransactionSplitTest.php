<?php

namespace Tests\Feature;

use App\Enums\AccountType;
use App\Enums\PayrollPart;
use App\Models\Account;
use App\Models\Category;
use App\Models\Transaction;
use App\Models\TransactionSplit;
use App\Models\User;
use App\Services\TransactionSummaryService;
use App\Services\TransferService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TransactionSplitTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Account $account;

    private Category $groceries;

    private Category $household;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->signIn();
        $this->account = Account::factory()->for($this->user)->create();
        $this->groceries = Category::factory()->for($this->user)->create();
        $this->household = Category::factory()->for($this->user)->create();
    }

    private function transaction(float $amount = -200): Transaction
    {
        return Transaction::factory()->for($this->user)->for($this->account)->create(['amount' => $amount]);
    }

    /** The Edit Transaction form's own fields, as the modal posts them. */
    private function form(array $overrides = []): array
    {
        return $overrides + [
            'date' => '2026-09-02',
            'payee' => 'Costco',
            'amount' => '200.00',
            'direction' => 'outflow',
        ];
    }

    /**
     * Splits post with the transaction's own form now, so one save writes both
     * — and a cancelled edit writes neither, which is what let the editor move
     * into the Edit Transaction modal from a modal of its own.
     */
    public function test_saving_the_form_in_split_mode_splits_without_touching_amount_or_category(): void
    {
        $transaction = $this->transaction(-200);
        $transaction->update(['category_id' => $this->groceries->id]);

        $this->put("/transactions/{$transaction->id}", $this->form([
            'category_id' => $this->household->id,
            'split_mode' => '1',
            'splits' => [
                ['category_id' => $this->groceries->id, 'amount' => '120.00'],
                ['category_id' => $this->household->id, 'amount' => '80.00'],
            ],
        ]))->assertRedirect()->assertSessionHasNoErrors();

        $transaction->refresh();
        $this->assertSame('-200.00', $transaction->amount);
        // Dormant: splitting never writes it, and a posted value is ignored.
        $this->assertSame($this->groceries->id, $transaction->category_id);
        $this->assertSame([120.0, 80.0], $transaction->splits->map(fn ($s) => (float) $s->amount)->all());
        $this->assertSame([0, 1], $transaction->splits->pluck('sort_order')->all());
    }

    public function test_a_new_transaction_can_be_created_already_split(): void
    {
        $this->post("/accounts/{$this->account->id}/transactions", $this->form([
            'split_mode' => '1',
            'splits' => [
                ['category_id' => $this->groceries->id, 'amount' => '150'],
                ['amount' => '50'],
            ],
        ]))->assertRedirect()->assertSessionHasNoErrors();

        $transaction = $this->account->transactions()->sole();
        $this->assertSame('-200.00', $transaction->amount);
        $this->assertNull($transaction->category_id);
        $this->assertSame(2, $transaction->splits()->count());
        $this->assertNull($transaction->splits[1]->category_id);
    }

    /** Gross 5,000, less 1,000 of tax and 500 of saving: a 3,500 deposit. */
    private function paycheck(array $overrides = []): array
    {
        return $this->form($overrides + [
            'payee' => 'Employer', 'amount' => '3500.00', 'direction' => 'inflow', 'split_mode' => '1',
            'splits' => [
                ['category_id' => $this->groceries->id, 'amount' => '5000.00'],
                ['category_id' => $this->household->id, 'amount' => '1000.00', 'deduction' => '1'],
                ['amount' => '500.00', 'deduction' => '1'],
            ],
        ]);
    }

    public function test_a_deposits_deductions_are_stored_negative(): void
    {
        $this->post("/accounts/{$this->account->id}/transactions", $this->paycheck())
            ->assertRedirect()->assertSessionHasNoErrors();

        $transaction = $this->account->transactions()->sole();
        $this->assertSame('3500.00', $transaction->amount);
        $this->assertSame([5000.0, -1000.0, -500.0], $transaction->splits->map(fn ($s) => (float) $s->amount)->all());
        $this->assertSame(3500.0, $transaction->allocatedSplitTotal());
    }

    public function test_only_a_deposit_can_hold_deductions(): void
    {
        $this->postJson("/accounts/{$this->account->id}/transactions", $this->paycheck(['direction' => 'outflow']))
            ->assertStatus(422)->assertJsonValidationErrors('splits');
        $this->assertSame(0, $this->account->transactions()->count());

        // A typed minus sign is not a second way in.
        $this->postJson("/accounts/{$this->account->id}/transactions", $this->paycheck(['splits' => [['amount' => '-5']]]))
            ->assertStatus(422)->assertJsonValidationErrors('splits.0.amount');
    }

    public function test_a_broken_down_deposit_cannot_be_turned_into_a_payment_by_a_plain_edit(): void
    {
        $this->post("/accounts/{$this->account->id}/transactions", $this->paycheck());
        $transaction = $this->account->transactions()->sole();

        $this->putJson("/transactions/{$transaction->id}", $this->form(['amount' => '3500.00', 'direction' => 'outflow']))
            ->assertStatus(422)->assertJsonValidationErrors('amount');
        $this->assertSame('3500.00', $transaction->refresh()->amount);
    }

    public function test_the_worksheet_reads_gross_pay_and_each_deduction(): void
    {
        $salary = Category::factory()->income()->for($this->user)->create();
        $saving = Category::factory()->transfer()->for($this->user)->create();
        $this->post("/accounts/{$this->account->id}/transactions", $this->paycheck(['splits' => [
            ['category_id' => $salary->id, 'amount' => '5000'],
            ['category_id' => $this->household->id, 'amount' => '1000', 'deduction' => '1'],
            ['category_id' => $saving->id, 'amount' => '500', 'deduction' => '1'],
        ]]));

        $service = app(TransactionSummaryService::class);
        $this->assertEquals([
            "{$salary->id}_9" => '5000.00', "{$this->household->id}_9" => '1000.00', "{$saving->id}_9" => '500.00',
        ], $service->totalsForYear(2026));
        $this->assertSame('1000.00', $service->cellBreakdown($this->household, 2026, 9)['total']);
    }

    public function test_the_ledger_offers_a_breakdown_except_on_a_card(): void
    {
        $this->household->update(['payroll_part' => PayrollPart::Tax]);
        $this->get("/accounts/{$this->account->id}/ledger")->assertOk()
            ->assertSee('id="txnPaycheckBtn"', false)
            ->assertSee('data-payroll-categories="['.$this->household->id.']"', false);

        $card = Account::factory()->for($this->user)->create(['type' => AccountType::CreditCard]);
        $this->get("/accounts/{$card->id}/ledger")->assertOk()->assertDontSee('id="txnPaycheckBtn"', false);
    }

    public function test_a_new_transaction_cannot_name_existing_split_rows(): void
    {
        $foreignSplit = TransactionSplit::factory()->create();

        $this->postJson("/accounts/{$this->account->id}/transactions", $this->form([
            'split_mode' => '1',
            'splits' => [['id' => $foreignSplit->id, 'amount' => '10']],
        ]))->assertStatus(422)->assertJsonValidationErrors('splits.0.id');

        $this->assertSame(0, $this->account->transactions()->count());
    }

    public function test_split_mode_creates_updates_and_deletes_rows_in_one_save(): void
    {
        $transaction = $this->transaction(-200);
        $kept = TransactionSplit::factory()->create([
            'transaction_id' => $transaction->id, 'category_id' => $this->groceries->id, 'amount' => 50,
        ]);
        $dropped = TransactionSplit::factory()->create([
            'transaction_id' => $transaction->id, 'category_id' => $this->household->id, 'amount' => 50,
        ]);

        $this->put("/transactions/{$transaction->id}", $this->form([
            'split_mode' => '1',
            'splits' => [
                ['id' => $kept->id, 'category_id' => $this->groceries->id, 'amount' => '30'],
                ['category_id' => $this->household->id, 'amount' => '70'],
            ],
        ]))->assertRedirect()->assertSessionHasNoErrors();

        $this->assertModelMissing($dropped);
        $this->assertEqualsWithDelta(30.0, (float) $kept->refresh()->amount, 0.001);
        $this->assertSame(2, $transaction->splits()->count());
    }

    /**
     * Rows are judged as the final set, so rebalancing through a total that
     * was over mid-edit is never refused — only what is actually saved is.
     */
    public function test_over_allocation_is_rejected_on_the_final_sum_and_writes_nothing(): void
    {
        $transaction = $this->transaction(-200);
        $split = TransactionSplit::factory()->create([
            'transaction_id' => $transaction->id, 'category_id' => $this->groceries->id, 'amount' => 50,
        ]);

        $response = $this->putJson("/transactions/{$transaction->id}", $this->form([
            'payee' => 'Changed',
            'split_mode' => '1',
            'splits' => [
                ['id' => $split->id, 'category_id' => $this->groceries->id, 'amount' => '150'],
                ['category_id' => $this->household->id, 'amount' => '50.01'],
            ],
        ]))->assertStatus(422)->assertJsonValidationErrors('splits');

        $this->assertStringContainsString('$200.01', $response->json('errors.splits.0'));
        $this->assertStringContainsString('$200.00', $response->json('errors.splits.0'));
        $this->assertSame('-200.00', $transaction->refresh()->amount);
        $this->assertNotSame('Changed', $transaction->payee);
        $this->assertSame(1, $transaction->splits()->count());
        $this->assertEqualsWithDelta(50.0, (float) $split->refresh()->amount, 0.001);
    }

    /**
     * The amount and the split move in one save, so the split is judged
     * against the amount posted beside it rather than the stored one — in
     * both directions.
     */
    public function test_split_mode_judges_the_rows_against_the_posted_amount(): void
    {
        $transaction = $this->transaction(-200);

        $this->put("/transactions/{$transaction->id}", $this->form([
            'amount' => '250.00',
            'split_mode' => '1',
            'splits' => [['category_id' => $this->groceries->id, 'amount' => '250']],
        ]))->assertSessionHasNoErrors();
        $this->assertSame('-250.00', $transaction->refresh()->amount);

        $this->put("/transactions/{$transaction->id}", $this->form([
            'amount' => '100.00',
            'split_mode' => '1',
            'splits' => [['category_id' => $this->groceries->id, 'amount' => '120']],
        ]))->assertSessionHasErrors('splits');
        $this->assertSame('-250.00', $transaction->refresh()->amount);
    }

    public function test_split_mode_with_no_rows_is_rejected_rather_than_read_as_unsplit(): void
    {
        $transaction = $this->transaction(-200);
        TransactionSplit::factory()->create([
            'transaction_id' => $transaction->id, 'category_id' => $this->groceries->id, 'amount' => 100,
        ]);

        $this->put("/transactions/{$transaction->id}", $this->form(['split_mode' => '1']))
            ->assertSessionHasErrors('splits');

        $this->assertSame(1, $transaction->splits()->count());
    }

    public function test_split_mode_rejects_an_id_belonging_to_another_transaction(): void
    {
        $transaction = $this->transaction(-200);
        $foreignSplit = TransactionSplit::factory()->create();

        $this->putJson("/transactions/{$transaction->id}", $this->form([
            'split_mode' => '1',
            'splits' => [['id' => $foreignSplit->id, 'amount' => '10']],
        ]))->assertStatus(422)->assertJsonValidationErrors('splits.0.id');

        $this->assertNotNull($foreignSplit->fresh());
    }

    public function test_split_mode_rejects_a_category_belonging_to_another_user(): void
    {
        $transaction = $this->transaction(-200);
        $foreignCategory = Category::factory()->create();

        $this->putJson("/transactions/{$transaction->id}", $this->form([
            'split_mode' => '1',
            'splits' => [['category_id' => $foreignCategory->id, 'amount' => '10']],
        ]))->assertStatus(422)->assertJsonValidationErrors('splits.0.category_id');
    }

    /**
     * "Remove split" in the modal posts split_mode=0: the split rows go and the
     * picker's category — the dormant one unless the reader changed it — is
     * the operative fact again. The amount was never touched by splitting.
     */
    public function test_split_mode_off_removes_the_split_and_writes_the_picked_category(): void
    {
        $transaction = $this->transaction(-200);
        $transaction->update(['category_id' => $this->groceries->id]);
        TransactionSplit::factory()->create([
            'transaction_id' => $transaction->id, 'category_id' => $this->household->id, 'amount' => 100,
        ]);

        $this->put("/transactions/{$transaction->id}", $this->form([
            'split_mode' => '0',
            'category_id' => $this->household->id,
        ]))->assertRedirect()->assertSessionHasNoErrors();

        $transaction->refresh();
        $this->assertSame('-200.00', $transaction->amount);
        $this->assertSame($this->household->id, $transaction->category_id);
        $this->assertSame(0, $transaction->splits()->count());
    }

    public function test_split_mode_off_on_an_unsplit_transaction_is_an_ordinary_save(): void
    {
        $transaction = $this->transaction(-200);

        $this->put("/transactions/{$transaction->id}", $this->form([
            'split_mode' => '0',
            'category_id' => $this->groceries->id,
        ]))->assertSessionHasNoErrors();

        $this->assertSame($this->groceries->id, $transaction->refresh()->category_id);
    }

    public function test_splitting_either_leg_of_a_transfer_is_refused(): void
    {
        $savings = Account::factory()->for($this->user)->create();
        $out = app(TransferService::class)->create($this->account, $savings, [
            'date' => '2026-04-01', 'amount' => 100,
        ]);

        foreach ([$out, $out->transferPeer] as $leg) {
            $this->putJson("/transactions/{$leg->id}", [
                'date' => '2026-04-01',
                'amount' => '100.00',
                'transfer_account_id' => $leg->is($out) ? $savings->id : $this->account->id,
                'split_mode' => '1',
                'splits' => [['amount' => '50']],
            ])->assertStatus(422)->assertJsonValidationErrors('splits');

            $this->assertSame(0, $leg->splits()->count());
        }
    }

    public function test_a_new_transfer_cannot_be_created_split(): void
    {
        $savings = Account::factory()->for($this->user)->create();

        $this->postJson("/accounts/{$this->account->id}/transactions", $this->form([
            'is_transfer' => '1',
            'transfer_account_id' => $savings->id,
            'split_mode' => '1',
            'splits' => [['amount' => '50']],
        ]))->assertStatus(422)->assertJsonValidationErrors('splits');

        $this->assertSame(0, Transaction::count());
    }

    public function test_splitting_a_foreign_transaction_is_not_found(): void
    {
        $foreignTransaction = Transaction::factory()->create();

        $this->put("/transactions/{$foreignTransaction->id}", $this->form([
            'split_mode' => '1',
            'splits' => [['amount' => '10']],
        ]))->assertNotFound();

        $this->assertSame(0, $foreignTransaction->splits()->count());
    }

    /**
     * The old split modal's JSON endpoints went with it — a write surface
     * nothing calls is only somewhere for a stale script to reach.
     */
    public function test_the_standalone_split_endpoints_are_gone(): void
    {
        $transaction = $this->transaction(-200);

        $this->getJson("/transactions/{$transaction->id}/splits")->assertNotFound();
        $this->putJson("/transactions/{$transaction->id}/splits", ['splits' => []])->assertNotFound();
    }

    /**
     * The Edit Transaction form is the one write path that had no isSplit()
     * guard — the inline picker 422s on a split row and bulk categorize skips
     * one, but a modal save wrote category_id straight through. It is dormant
     * while split rows exist, so nothing here is a decision the user made.
     */
    public function test_updating_a_split_transaction_leaves_its_dormant_category_untouched(): void
    {
        $transaction = $this->transaction(-200);
        $transaction->update(['category_id' => $this->groceries->id]);
        TransactionSplit::factory()->create([
            'transaction_id' => $transaction->id, 'category_id' => $this->household->id, 'amount' => 100,
        ]);

        $this->put("/transactions/{$transaction->id}", [
            'date' => '2026-09-02',
            'payee' => 'Costco',
            'amount' => '200.00',
            'direction' => 'outflow',
            'category_id' => $this->household->id,
        ])->assertRedirect();

        $transaction->refresh();
        $this->assertSame($this->groceries->id, $transaction->category_id);
        $this->assertSame('Costco', $transaction->payee);
    }

    public function test_updating_an_unsplit_transaction_still_writes_its_category(): void
    {
        $transaction = $this->transaction(-200);
        $transaction->update(['category_id' => $this->groceries->id]);

        $this->put("/transactions/{$transaction->id}", [
            'date' => '2026-09-02',
            'payee' => 'Costco',
            'amount' => '200.00',
            'direction' => 'outflow',
            'category_id' => $this->household->id,
        ])->assertRedirect();

        $this->assertSame($this->household->id, $transaction->refresh()->category_id);
    }

    /**
     * The mirror of the over-allocation rejection, for a post that leaves the
     * split alone (no split_mode): lowering the amount out from under the
     * splits would otherwise store a transaction allocated past its own total.
     */
    public function test_updating_a_split_transaction_below_the_allocated_total_is_rejected(): void
    {
        $transaction = $this->transaction(-200);
        TransactionSplit::factory()->create([
            'transaction_id' => $transaction->id, 'category_id' => $this->groceries->id, 'amount' => 120,
        ]);
        TransactionSplit::factory()->create([
            'transaction_id' => $transaction->id, 'category_id' => $this->household->id, 'amount' => 60,
        ]);

        $this->put("/transactions/{$transaction->id}", [
            'date' => '2026-09-02',
            'payee' => 'Costco',
            'amount' => '100.00',
            'direction' => 'outflow',
        ])->assertSessionHasErrors('amount');

        $this->assertSame('-200.00', $transaction->refresh()->amount);
    }

    public function test_the_rejection_names_the_allocated_total_and_the_split_count(): void
    {
        $transaction = $this->transaction(-200);
        TransactionSplit::factory()->create([
            'transaction_id' => $transaction->id, 'category_id' => $this->groceries->id, 'amount' => 120,
        ]);
        TransactionSplit::factory()->create([
            'transaction_id' => $transaction->id, 'category_id' => $this->household->id, 'amount' => 60,
        ]);

        $response = $this->putJson("/transactions/{$transaction->id}", [
            'date' => '2026-09-02',
            'payee' => 'Costco',
            'amount' => '100.00',
            'direction' => 'outflow',
        ])->assertStatus(422);

        $this->assertStringContainsString('$180.00', $response->json('errors.amount.0'));
        $this->assertStringContainsString('2 splits', $response->json('errors.amount.0'));
    }

    /**
     * An amount that still covers the allocation goes through — the guard is a
     * floor, not a lock on the field. An inflow is checked on its magnitude,
     * the same way the split target is.
     */
    public function test_updating_a_split_transaction_at_the_allocated_total_is_allowed(): void
    {
        $transaction = $this->transaction(-200);
        TransactionSplit::factory()->create([
            'transaction_id' => $transaction->id, 'category_id' => $this->groceries->id, 'amount' => 120,
        ]);

        $this->put("/transactions/{$transaction->id}", [
            'date' => '2026-09-02',
            'payee' => 'Costco',
            'amount' => '120.00',
            'direction' => 'outflow',
        ])->assertRedirect();

        $this->assertSame('-120.00', $transaction->refresh()->amount);
    }
}
