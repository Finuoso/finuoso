<?php

namespace Tests\Feature;

use App\Enums\RuleMatchField;
use App\Models\Account;
use App\Models\Category;
use App\Models\CategoryRule;
use App\Models\Transaction;
use App\Models\TransactionSplit;
use App\Models\User;
use App\Services\TransferService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * A payee rule written from the ledger (the ledger-rule rule in
 * docs/csv-import-rules.md): from one row in the edit dialog, from a selection
 * in the bulk Categorize dialog, and the rule that already matches a row named
 * on its Edit button.
 *
 * What these pin is the doctrine the review dialog already keeps: a rule files
 * rows as they arrive and never re-files a row someone filed, so the only write
 * beyond the rule is filing rows still waiting, and only when asked.
 */
class LedgerRuleTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Account $account;

    private Category $fuel;

    private Category $pharmacy;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->signIn();
        $this->account = Account::factory()->for($this->user)->create();
        $this->fuel = Category::factory()->for($this->user)->create(['name' => 'Fuel']);
        $this->pharmacy = Category::factory()->for($this->user)->create(['name' => 'Pharmacy']);
    }

    private function row(string $payee, ?Category $category = null, array $attributes = []): Transaction
    {
        return Transaction::factory()->for($this->user)->for($this->account)->create([
            'payee' => $payee,
            'category_id' => $category?->id,
            ...$attributes,
        ]);
    }

    private function rule(string $pattern, Category $category, int $order = 0, RuleMatchField $field = RuleMatchField::Payee): CategoryRule
    {
        return CategoryRule::factory()->for($this->user)->create([
            'pattern' => $pattern, 'category_id' => $category->id, 'sort_order' => $order, 'match_field' => $field,
        ]);
    }

    private function reach(array $query, ?Account $account = null): TestResponse
    {
        return $this->getJson('/accounts/'.($account ?? $this->account)->id.'/rules/reach?'.http_build_query($query + ['match_field' => 'payee']));
    }

    /** The edit dialog's post: the row's own fields plus the rule section's. */
    private function edit(Transaction $row, ?Category $category, array $rule = []): TestResponse
    {
        return $this->put("/transactions/{$row->id}", [
            'date' => $row->date->toDateString(),
            'payee' => $row->payee,
            'amount' => abs((float) $row->amount),
            'direction' => (float) $row->amount < 0 ? 'outflow' : 'inflow',
            'category_id' => $category?->id,
            'split_mode' => '0',
            'rule' => $rule,
        ]);
    }

    // ------------------------------------------------------------------ reach

    public function test_reach_counts_what_the_pattern_would_claim_by_where_each_row_sits_now(): void
    {
        $this->row('SHELL OIL 5721', $this->fuel);
        $this->row('SHELL OIL 1180', $this->fuel);
        $waiting = $this->row('SHELL OIL 9002');
        $this->row('SHELL OIL STATION SNACKS', $this->pharmacy);
        $this->row('Corner Grocer', $this->fuel);

        $this->reach(['pattern' => 'shell oil', 'category_id' => $this->fuel->id])
            ->assertOk()
            ->assertJson([
                'matches' => 4,
                'decides' => 4,
                'filed' => 2,
                'waiting' => [$waiting->id],
                'elsewhere_total' => 1,
                'elsewhere' => [['category' => 'Pharmacy', 'count' => 1, 'example' => 'SHELL OIL STATION SNACKS']],
                'outranked' => 0,
                'duplicate' => null,
            ]);
    }

    /** A new rule goes last, so a row an earlier rule matches is that rule's. */
    public function test_reach_gives_a_row_an_earlier_rule_matches_to_that_rule(): void
    {
        $this->rule('SHELL', $this->pharmacy);
        $this->row('SHELL OIL 5721');

        $this->reach(['pattern' => 'SHELL OIL', 'category_id' => $this->fuel->id])
            ->assertJson([
                'matches' => 1,
                'decides' => 0,
                'waiting' => [],
                'outranked' => 1,
                'outranked_by' => ['pattern' => 'SHELL', 'category' => 'Pharmacy'],
            ]);
    }

    public function test_reach_says_whether_the_pattern_matches_the_row_it_was_written_from(): void
    {
        $row = $this->row('SHELL OIL 5721');

        // The row being saved into the category counts as filed there, so the
        // breakdown adds up to the total.
        $this->reach(['pattern' => 'SHELL', 'row' => $row->id, 'exclude' => [$row->id], 'category_id' => $this->fuel->id])
            ->assertJson(['matches_row' => true, 'matches' => 1, 'filed' => 1, 'waiting' => []]);
        $this->reach(['pattern' => 'EXXON', 'row' => $row->id])
            ->assertJson(['matches_row' => false, 'matches' => 0]);
    }

    public function test_reach_names_a_rule_that_already_says_the_same_pattern(): void
    {
        $this->rule('Shell Oil', $this->fuel);

        $this->reach(['pattern' => 'SHELL OIL'])
            ->assertJson(['duplicate' => ['pattern' => 'Shell Oil', 'category' => 'Fuel']]);
        // The same words on another field are a different rule.
        $this->reach(['pattern' => 'SHELL OIL', 'match_field' => 'memo'])
            ->assertJson(['duplicate' => null]);
    }

    /** An edit keeps its place, and says which rows it would let go. */
    public function test_reach_of_an_edit_counts_the_rows_it_would_release(): void
    {
        $rule = $this->rule('SHELL', $this->fuel);
        $this->row('SHELL OIL 5721', $this->fuel);
        $this->row('SHELL GAS 1180', $this->fuel);

        $this->reach(['pattern' => 'SHELL OIL', 'rule_id' => $rule->id, 'category_id' => $this->fuel->id])
            ->assertJson(['matches' => 1, 'filed' => 1, 'released' => 1, 'duplicate' => null]);
    }

    public function test_reach_leaves_out_transfer_legs_and_split_rows(): void
    {
        $other = Account::factory()->for($this->user)->create(['name' => 'Shell Savings']);
        app(TransferService::class)->create($this->account, $other, ['date' => '2026-03-01', 'amount' => 25]);
        $split = $this->row('SHELL OIL 5721');
        TransactionSplit::factory()->create(['transaction_id' => $split->id, 'amount' => 5]);

        $this->reach(['pattern' => 'Shell'])->assertJson(['matches' => 0]);
    }

    public function test_reach_cannot_read_another_users_account_or_rule(): void
    {
        $stranger = User::factory()->create();
        $theirs = Account::factory()->for($stranger)->create();
        $theirRule = CategoryRule::factory()->for($stranger)->create(['pattern' => 'X', 'category_id' => Category::factory()->for($stranger)]);

        $this->reach(['pattern' => 'SHELL'], $theirs)->assertNotFound();
        $this->reach(['pattern' => 'SHELL', 'rule_id' => $theirRule->id])->assertNotFound();
    }

    // ----------------------------------------------------- the edit dialog (A)

    public function test_saving_an_edit_with_the_rule_section_open_appends_a_rule(): void
    {
        $this->rule('EXISTING', $this->pharmacy, order: 4);
        $row = $this->row('SHELL OIL 5721');

        $this->edit($row, $this->fuel, ['open' => '1', 'pattern' => 'SHELL OIL', 'match_field' => 'payee', 'file_waiting' => '0'])
            ->assertRedirect("/accounts/{$this->account->id}/ledger")
            ->assertSessionHas('status', 'Transaction updated · rule “SHELL OIL” added.');

        $rule = CategoryRule::query()->where('pattern', 'SHELL OIL')->sole();
        $this->assertSame($this->fuel->id, $rule->category_id);
        $this->assertSame(RuleMatchField::Payee, $rule->match_field);
        $this->assertSame(5, $rule->sort_order);
        $this->assertSame($this->fuel->id, $row->fresh()->category_id);
    }

    /**
     * Filing what waits is asked for, and reaches only rows with no category:
     * a row someone filed elsewhere stays where they put it.
     */
    public function test_file_waiting_files_only_uncategorized_matches_in_this_account(): void
    {
        $row = $this->row('SHELL OIL 5721');
        $waiting = $this->row('SHELL OIL 1180');
        $filedElsewhere = $this->row('SHELL OIL 9002', $this->pharmacy);
        $otherAccount = Transaction::factory()->for($this->user)
            ->for(Account::factory()->for($this->user))->create(['payee' => 'SHELL OIL 3333']);

        $this->edit($row, $this->fuel, ['open' => '1', 'pattern' => 'SHELL OIL', 'match_field' => 'payee', 'file_waiting' => '1'])
            ->assertSessionHas('status', 'Transaction updated · rule “SHELL OIL” added · filed 1 more transaction.');

        $this->assertSame($this->fuel->id, $waiting->fresh()->category_id);
        $this->assertSame($this->pharmacy->id, $filedElsewhere->fresh()->category_id);
        $this->assertNull($otherAccount->fresh()->category_id);
    }

    public function test_a_closed_rule_section_writes_no_rule(): void
    {
        $row = $this->row('SHELL OIL 5721');

        $this->edit($row, $this->fuel, ['open' => '0', 'pattern' => 'SHELL OIL', 'match_field' => 'payee'])
            ->assertSessionHas('status', 'Transaction updated.');

        $this->assertSame(0, CategoryRule::query()->count());
    }

    /** A rule files into the picker's category, so none is no rule, and no edit either. */
    public function test_a_rule_beside_uncategorized_is_refused_and_nothing_is_written(): void
    {
        $row = $this->row('SHELL OIL 5721', attributes: ['memo' => 'before']);

        $this->put("/transactions/{$row->id}", [
            'date' => $row->date->toDateString(), 'payee' => $row->payee, 'memo' => 'after',
            'amount' => abs((float) $row->amount), 'direction' => 'outflow', 'category_id' => null, 'split_mode' => '0',
            'rule' => ['open' => '1', 'pattern' => 'SHELL OIL', 'match_field' => 'payee'],
        ])->assertSessionHasErrors('category_id');

        $this->assertSame(0, CategoryRule::query()->count());
        $this->assertSame('before', $row->fresh()->memo);
    }

    public function test_a_duplicate_pattern_is_refused_and_the_edit_rolls_back(): void
    {
        $this->rule('Shell Oil', $this->pharmacy);
        $row = $this->row('SHELL OIL 5721');

        $this->edit($row, $this->fuel, ['open' => '1', 'pattern' => 'SHELL OIL', 'match_field' => 'payee'])
            ->assertSessionHasErrors('rule.pattern');

        $this->assertSame(1, CategoryRule::query()->count());
        $this->assertNull($row->fresh()->category_id);
    }

    /** Edit rule (C's button): the rule changes in place and keeps its order. */
    public function test_editing_the_rule_that_matches_a_row_updates_it_without_reordering(): void
    {
        $rule = $this->rule('SHELL', $this->pharmacy, order: 2);
        $this->rule('LATER', $this->pharmacy, order: 3);
        $row = $this->row('SHELL OIL 5721', $this->pharmacy);

        $this->edit($row, $this->fuel, ['open' => '1', 'id' => $rule->id, 'pattern' => 'SHELL OIL', 'match_field' => 'payee'])
            ->assertSessionHas('status', 'Transaction updated · rule “SHELL OIL” updated.');

        $rule->refresh();
        $this->assertSame('SHELL OIL', $rule->pattern);
        $this->assertSame($this->fuel->id, $rule->category_id);
        $this->assertSame(2, $rule->sort_order);
        $this->assertSame(2, CategoryRule::query()->count());
    }

    public function test_another_users_rule_cannot_be_edited_from_my_row(): void
    {
        $stranger = User::factory()->create();
        $theirs = CategoryRule::factory()->for($stranger)->create(['pattern' => 'X', 'category_id' => Category::factory()->for($stranger)]);
        $row = $this->row('SHELL OIL 5721');

        $this->edit($row, $this->fuel, ['open' => '1', 'id' => $theirs->id, 'pattern' => 'SHELL', 'match_field' => 'payee'])
            ->assertNotFound();

        $this->assertSame('X', $theirs->fresh()->pattern);
    }

    /** A split row's category is dormant, so a posted rule there is ignored. */
    public function test_a_split_row_edited_outside_the_split_editor_writes_no_rule(): void
    {
        $row = $this->row('SHELL OIL 5721', attributes: ['amount' => -20]);
        TransactionSplit::factory()->create(['transaction_id' => $row->id, 'amount' => -20, 'category_id' => $this->fuel->id]);

        $this->put("/transactions/{$row->id}", [
            'date' => $row->date->toDateString(), 'payee' => $row->payee, 'amount' => 20, 'direction' => 'outflow',
            'category_id' => $this->fuel->id,
            'rule' => ['open' => '1', 'pattern' => 'SHELL OIL', 'match_field' => 'payee'],
        ])->assertRedirect();

        $this->assertSame(0, CategoryRule::query()->count());
    }

    // ------------------------------------------------------ the ledger page (C)

    public function test_the_edit_button_names_the_rule_that_matches_its_row(): void
    {
        $rule = $this->rule('SHELL', $this->fuel);
        $matched = $this->row('SHELL OIL 5721', $this->fuel);
        $unmatched = $this->row('7-ELEVEN 33812');

        $html = $this->get("/accounts/{$this->account->id}/ledger")->assertOk()->getContent();

        $this->assertMatchesRegularExpression(
            '/data-id="'.$matched->id.'"[^>]*data-rule-id="'.$rule->id.'"[^>]*data-rule-pattern="SHELL"[^>]*data-rule-category="'.$this->fuel->id.'"[^>]*data-rule-category-name="Fuel"/s',
            $html,
        );
        // The proposal is a slice of the payee that still matches it.
        $this->assertMatchesRegularExpression('/data-id="'.$unmatched->id.'"[^>]*data-rule-proposal="7-ELEVEN"/s', $html);
        $this->assertStringNotContainsString('data-rule-id', $this->editButton($html, $unmatched));
    }

    public function test_a_transfer_legs_edit_button_carries_no_rule(): void
    {
        $this->rule('Savings', $this->fuel);
        $other = Account::factory()->for($this->user)->create(['name' => 'Savings']);
        $leg = app(TransferService::class)->create($this->account, $other, ['date' => '2026-03-01', 'amount' => 25]);

        $html = $this->get("/accounts/{$this->account->id}/ledger")->assertOk()->getContent();
        $button = $this->editButton($html, $leg);

        $this->assertStringNotContainsString('data-rule-id', $button);
        $this->assertStringNotContainsString('data-rule-proposal', $button);
    }

    public function test_the_page_renders_both_rule_sections(): void
    {
        $this->row('SHELL OIL 5721');

        $this->get("/accounts/{$this->account->id}/ledger")->assertOk()
            ->assertSee('id="txnRuleField"', false)
            ->assertSee('name="rule[pattern]"', false)
            ->assertSee('data-bulk-rule data-derive-url="/accounts/'.$this->account->id.'/rules/derive"', false)
            ->assertSee('data-reach-url="/accounts/'.$this->account->id.'/rules/reach"', false);
    }

    /** The row's Edit button tag alone, so one row's attributes are never read as another's. */
    private function editButton(string $html, Transaction $row): string
    {
        preg_match('/<button[^>]*data-bs-target="#transactionModal"[^>]*data-id="'.$row->id.'".*?>/s', $html, $match);
        $this->assertNotEmpty($match, "No edit button for row {$row->id}");

        return $match[0];
    }

    // -------------------------------------------------- the selection (B)

    public function test_derive_finds_the_pattern_a_selection_shares(): void
    {
        $a = $this->row('SHELL OIL 5721');
        $b = $this->row('Shell Oil 1180');

        $this->postJson("/accounts/{$this->account->id}/rules/derive", ['ids' => [$a->id, $b->id]])
            ->assertOk()->assertJson(['pattern' => 'SHELL OIL', 'payees' => 2]);
    }

    public function test_derive_offers_nothing_when_the_payees_share_no_text(): void
    {
        $a = $this->row('SHELL OIL 5721');
        $b = $this->row('Corner Grocer');

        $this->postJson("/accounts/{$this->account->id}/rules/derive", ['ids' => [$a->id, $b->id]])
            ->assertOk()->assertJson(['pattern' => null, 'payees' => 2]);
    }

    /** A transfer leg's payee is an account name, so it never shapes a pattern. */
    public function test_derive_ignores_transfer_legs_in_the_selection(): void
    {
        $other = Account::factory()->for($this->user)->create(['name' => 'Savings']);
        $leg = app(TransferService::class)->create($this->account, $other, ['date' => '2026-03-01', 'amount' => 25]);
        $a = $this->row('SHELL OIL 5721');

        $this->postJson("/accounts/{$this->account->id}/rules/derive", ['ids' => [$a->id, $leg->id]])
            ->assertJson(['pattern' => 'SHELL OIL', 'payees' => 1]);
    }

    public function test_derive_reads_all_mode_through_the_filter(): void
    {
        $this->row('SHELL OIL 5721', $this->fuel);
        $this->row('SHELL OIL 1180', $this->fuel);
        $this->row('Corner Grocer', $this->pharmacy);

        $this->postJson("/accounts/{$this->account->id}/rules/derive", ['all' => true, 'filter' => ['category' => $this->fuel->id]])
            ->assertJson(['pattern' => 'SHELL OIL']);
    }

    public function test_a_bulk_categorize_can_carry_a_rule(): void
    {
        $a = $this->row('SHELL OIL 5721');
        $b = $this->row('SHELL OIL 1180');
        $waiting = $this->row('SHELL OIL 9002');

        $this->postJson("/accounts/{$this->account->id}/transactions/bulk", [
            'action' => 'category',
            'ids' => [$a->id, $b->id],
            'category_id' => $this->fuel->id,
            'rule' => ['pattern' => 'SHELL OIL', 'match_field' => 'payee', 'file_waiting' => true],
        ])->assertOk()->assertJson([
            'applied' => 2,
            'message' => 'Categorized 2 transactions · rule “SHELL OIL” added · filed 1 more transaction',
        ]);

        $this->assertSame($this->fuel->id, CategoryRule::query()->sole()->category_id);
        $this->assertSame($this->fuel->id, $waiting->fresh()->category_id);
    }

    public function test_a_bulk_rule_beside_uncategorized_is_refused_and_no_row_changes(): void
    {
        $a = $this->row('SHELL OIL 5721', $this->pharmacy);

        $this->postJson("/accounts/{$this->account->id}/transactions/bulk", [
            'action' => 'category', 'ids' => [$a->id], 'category_id' => null,
            'rule' => ['pattern' => 'SHELL OIL', 'match_field' => 'payee'],
        ])->assertUnprocessable()->assertJsonValidationErrors('rule.pattern');

        $this->assertSame($this->pharmacy->id, $a->fresh()->category_id);
        $this->assertSame(0, CategoryRule::query()->count());
    }

    public function test_a_refused_bulk_rule_rolls_back_the_batch(): void
    {
        $this->rule('SHELL OIL', $this->pharmacy);
        $a = $this->row('SHELL OIL 5721');

        $this->postJson("/accounts/{$this->account->id}/transactions/bulk", [
            'action' => 'category', 'ids' => [$a->id], 'category_id' => $this->fuel->id,
            'rule' => ['pattern' => 'shell oil', 'match_field' => 'payee'],
        ])->assertUnprocessable()->assertJsonValidationErrors('rule.pattern');

        $this->assertNull($a->fresh()->category_id);
    }

    public function test_the_rule_endpoints_are_gone_when_accounts_are_turned_off(): void
    {
        $this->user->settings()->create(['accounts_enabled' => false]);

        $this->reach(['pattern' => 'SHELL'])->assertNotFound();
        $this->postJson("/accounts/{$this->account->id}/rules/derive", ['all' => true])->assertNotFound();
    }
}
