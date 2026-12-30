<?php

namespace Tests\Feature;

use App\Enums\RuleMatchField;
use App\Models\Account;
use App\Models\Category;
use App\Models\CategoryRule;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Authoring a categorization rule from a row of the ledger import preview —
 * the screen where the user is looking at the descriptors, rather than the
 * Settings card where they have to remember them.
 *
 * The answer that matters is the fan-out: which *other* rows the new rule now
 * claims. It is computed by re-running the importer, so these tests are really
 * about tier precedence surviving the trip.
 */
class ImportRuleTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Account $account;

    private Category $gas;

    protected function setUp(): void
    {
        parent::setUp();
        // Without it these park files in the real folder of whoever is user 1,
        // which holds only 20, so two runs at once evict each other's uploads.
        Storage::fake('local');
        $this->user = User::factory()->create();
        $this->account = Account::factory()->for($this->user)->create();
        $this->gas = Category::factory()->for($this->user)->create(['name' => 'Gas']);
        $this->signIn($this->user);
    }

    /** Uploads a file and hands back the staging token the preview runs on. */
    private function stage(string $csv): string
    {
        $response = $this->post("/accounts/{$this->account->id}/import/preview", [
            'file' => UploadedFile::fake()->createWithContent('bank.csv', $csv),
        ])->assertOk();

        return $response->viewData('token');
    }

    public function test_a_payment_to_a_person_says_why_it_is_blank_and_offers_a_rule_for_them(): void
    {
        $this->post("/accounts/{$this->account->id}/import/preview", [
            'file' => UploadedFile::fake()->createWithContent('bank.csv',
                "Date,Description,Amount\n2026-03-02,CASH APP*JANE DOE*,-950.00\n"),
        ])->assertOk()
            ->assertSee('Payment to a person')
            // The recipient, not the app: a rule for "CASH APP" would file every
            // payment the app makes one way.
            ->assertSee('data-add-pattern="JANE DOE"', false);
    }

    private function threeShellRows(): string
    {
        return "Date,Description,Amount\n"
            ."2026-03-01,SHELL OIL 5721,-51.00\n"
            ."2026-03-04,TRADER JOES 442,-62.10\n"
            ."2026-03-09,SHELL OIL 1180,-44.30\n";
    }

    /** The indices of the rows a write reported as changed, in order. */
    private function changedRows(TestResponse $response): array
    {
        return collect($response->json('rows'))->pluck('row')->all();
    }

    private function post_rule(string $token, array $overrides = []): TestResponse
    {
        return $this->postJson("/accounts/{$this->account->id}/import/rule", array_merge([
            'token' => $token,
            'mapping' => ['date' => 0, 'payee' => 1, 'amount' => 2],
            'pattern' => 'SHELL OIL',
            'match_field' => 'payee',
            'category_id' => $this->gas->id,
        ], $overrides));
    }

    public function test_it_creates_the_rule_and_names_the_rows_it_claims(): void
    {
        $token = $this->stage($this->threeShellRows());

        $response = $this->post_rule($token)->assertOk();

        $this->assertDatabaseHas('category_rules', [
            'user_id' => $this->user->id,
            'pattern' => 'SHELL OIL',
            'category_id' => $this->gas->id,
        ]);
        // Rows 0 and 2 are the Shell ones; row 1 is Trader Joe's.
        $this->assertSame([0, 2], $this->changedRows($response));
        $response->assertJsonPath('using', 2);
    }

    public function test_a_new_rule_is_appended_behind_the_ones_already_deciding_rows(): void
    {
        CategoryRule::factory()->for($this->user)->create([
            'category_id' => $this->gas->id,
            'pattern' => 'x',
            'sort_order' => 7,
        ]);

        $token = $this->stage($this->threeShellRows());
        $id = $this->post_rule($token)->assertOk()->json('rule.id');

        $this->assertSame(8, CategoryRule::find($id)->sort_order);
    }

    /**
     * The reason the endpoint reports rows by *rule id* rather than by category:
     * an earlier rule keeps the row it already had, even when both rules point
     * at the same category and the new pattern also matches.
     */
    public function test_a_row_an_earlier_rule_already_claimed_is_not_reported(): void
    {
        CategoryRule::factory()->for($this->user)->create([
            'category_id' => $this->gas->id,
            'pattern' => 'SHELL OIL 5721',
            'match_field' => RuleMatchField::Payee,
            'sort_order' => 0,
        ]);

        $token = $this->stage($this->threeShellRows());

        // Row 0 belongs to the rule that was already there; only row 2 is new.
        $this->assertSame([2], $this->changedRows($this->post_rule($token)->assertOk()));
    }

    /**
     * The file's own category column outranks a rule, so a row it resolved is
     * not the new rule's to take — the same reason those rows are not offered
     * the button in the first place.
     */
    public function test_a_row_resolved_by_the_files_category_column_is_not_claimed(): void
    {
        $token = $this->stage(
            "Date,Description,Amount,Category\n"
            ."2026-03-01,SHELL OIL 5721,-51.00,Gas\n"
            ."2026-03-09,SHELL OIL 1180,-44.30,\n"
        );

        $response = $this->postJson("/accounts/{$this->account->id}/import/rule", [
            'token' => $token,
            'mapping' => ['date' => 0, 'payee' => 1, 'amount' => 2, 'category' => 3],
            'pattern' => 'SHELL OIL',
            'match_field' => 'payee',
            'category_id' => $this->gas->id,
        ])->assertOk();

        $this->assertSame([1], $this->changedRows($response));
    }

    public function test_a_memo_rule_reads_the_memo_column(): void
    {
        $token = $this->stage(
            "Date,Description,Memo,Amount\n"
            ."2026-03-01,POS PURCHASE,FUEL STOP,-51.00\n"
            ."2026-03-04,POS PURCHASE,BOOKSTORE,-12.00\n"
        );

        $response = $this->postJson("/accounts/{$this->account->id}/import/rule", [
            'token' => $token,
            'mapping' => ['date' => 0, 'payee' => 1, 'memo' => 2, 'amount' => 3],
            'pattern' => 'FUEL',
            'match_field' => 'memo',
            'category_id' => $this->gas->id,
        ])->assertOk();

        $this->assertSame([0], $this->changedRows($response));
    }

    public function test_it_rejects_a_category_belonging_to_another_user(): void
    {
        $other = Category::factory()->for(User::factory()->create())->create();
        $token = $this->stage($this->threeShellRows());

        $this->post_rule($token, ['category_id' => $other->id])
            ->assertStatus(422)
            ->assertJsonValidationErrors('category_id');

        $this->assertDatabaseCount('category_rules', 0);
    }

    public function test_it_rejects_an_empty_pattern(): void
    {
        $token = $this->stage($this->threeShellRows());

        $this->post_rule($token, ['pattern' => ''])
            ->assertStatus(422)
            ->assertJsonValidationErrors('pattern');
    }

    public function test_it_refuses_another_users_account(): void
    {
        $token = $this->stage($this->threeShellRows());
        $foreign = Account::factory()->for(User::factory()->create())->create();

        $this->postJson("/accounts/{$foreign->id}/import/rule", [
            'token' => $token,
            'mapping' => ['date' => 0, 'payee' => 1, 'amount' => 2],
            'pattern' => 'SHELL OIL',
            'match_field' => 'payee',
            'category_id' => $this->gas->id,
        ])->assertNotFound();

        $this->assertDatabaseCount('category_rules', 0);
    }

    public function test_it_refuses_a_token_that_is_not_staged(): void
    {
        $this->post_rule('3f1b8c22-0000-4000-8000-000000000000')->assertNotFound();

        $this->assertDatabaseCount('category_rules', 0);
    }

    public function test_it_refuses_an_incomplete_mapping(): void
    {
        $token = $this->stage($this->threeShellRows());

        $this->post_rule($token, ['mapping' => ['date' => 0]])->assertStatus(422);

        $this->assertDatabaseCount('category_rules', 0);
    }

    // --- editing an existing rule ------------------------------------------

    private function put_rule(CategoryRule $rule, string $token, array $overrides = []): TestResponse
    {
        return $this->putJson("/accounts/{$this->account->id}/import/rule/{$rule->id}", array_merge([
            'token' => $token,
            'mapping' => ['date' => 0, 'payee' => 1, 'amount' => 2],
            'pattern' => 'SHELL OIL',
            'match_field' => 'payee',
            'category_id' => $this->gas->id,
        ], $overrides));
    }

    public function test_an_edit_repoints_the_rows_the_rule_holds(): void
    {
        $dining = Category::factory()->for($this->user)->create(['name' => 'Dining']);
        $rule = CategoryRule::factory()->for($this->user)->for($this->gas)->create([
            'pattern' => 'SHELL OIL', 'match_field' => RuleMatchField::Payee, 'sort_order' => 0,
        ]);
        $token = $this->stage($this->threeShellRows());

        $response = $this->put_rule($rule, $token, ['category_id' => $dining->id])->assertOk();

        $this->assertSame([0, 2], $this->changedRows($response));
        $this->assertSame($dining->id, $rule->fresh()->category_id);
        $response->assertJsonPath('using', 2)->assertJsonPath('released', 0);
        // Each changed row names the rule now holding it, which is what its
        // Edit button reopens.
        $this->assertSame($rule->id, $response->json('rows.0.rule.id'));
    }

    /**
     * The reason an edit's answer is a diff rather than a list of claims: a
     * narrowed pattern *releases* rows, and a released row has to be repainted
     * and handed its Add button back.
     */
    public function test_narrowing_a_pattern_releases_the_rows_it_no_longer_matches(): void
    {
        $rule = CategoryRule::factory()->for($this->user)->for($this->gas)->create([
            'pattern' => 'SHELL OIL', 'match_field' => RuleMatchField::Payee, 'sort_order' => 0,
        ]);
        $token = $this->stage($this->threeShellRows());

        $response = $this->put_rule($rule, $token, ['pattern' => 'SHELL OIL 5721'])->assertOk();

        // Row 2 (SHELL OIL 1180) falls out; row 0 keeps the rule and so did not change.
        $this->assertSame([2], $this->changedRows($response));
        $response->assertJsonPath('using', 1)->assertJsonPath('released', 1);
        $this->assertNull($response->json('rows.0.rule'), 'a released row names no rule');
        $this->assertNull($response->json('rows.0.value'), 'and falls back to nothing');
    }

    /**
     * The case that makes "which rule holds it now" a real question rather than
     * a formality: a rule this one was shadowing takes the row it let go, so
     * the released row must come back in *edit* mode pointing at that other
     * rule — not in add mode, and not still pointing at the edited one.
     */
    public function test_a_released_row_can_fall_to_a_rule_that_was_being_shadowed(): void
    {
        $dining = Category::factory()->for($this->user)->create(['name' => 'Dining']);
        $first = CategoryRule::factory()->for($this->user)->for($this->gas)->create([
            'pattern' => 'SHELL', 'match_field' => RuleMatchField::Payee, 'sort_order' => 0,
        ]);
        $second = CategoryRule::factory()->for($this->user)->for($dining)->create([
            'pattern' => 'OIL', 'match_field' => RuleMatchField::Payee, 'sort_order' => 1,
        ]);
        $token = $this->stage($this->threeShellRows());

        // Narrow the first rule so row 2 falls out of it — the second rule,
        // which has always matched that row, is now the one that answers.
        $response = $this->put_rule($first, $token, ['pattern' => 'SHELL OIL 5721'])->assertOk();

        $this->assertSame([2], $this->changedRows($response));
        $this->assertSame($second->id, $response->json('rows.0.rule.id'));
        $this->assertSame($dining->id, $response->json('rows.0.value'));
    }

    public function test_an_edit_that_matches_nothing_releases_every_row(): void
    {
        $rule = CategoryRule::factory()->for($this->user)->for($this->gas)->create([
            'pattern' => 'SHELL OIL', 'match_field' => RuleMatchField::Payee, 'sort_order' => 0,
        ]);
        $token = $this->stage($this->threeShellRows());

        $response = $this->put_rule($rule, $token, ['pattern' => 'NOTHING HERE'])->assertOk();

        $this->assertSame([0, 2], $this->changedRows($response));
        $response->assertJsonPath('using', 0)->assertJsonPath('released', 2);
    }

    public function test_an_edit_does_not_reorder_the_rule(): void
    {
        $rule = CategoryRule::factory()->for($this->user)->for($this->gas)->create([
            'pattern' => 'SHELL OIL', 'match_field' => RuleMatchField::Payee, 'sort_order' => 3,
        ]);
        $token = $this->stage($this->threeShellRows());

        $this->put_rule($rule, $token, ['pattern' => 'SHELL'])->assertOk();

        $this->assertSame(3, $rule->fresh()->sort_order);
        $this->assertDatabaseCount('category_rules', 1);
    }

    public function test_it_refuses_to_edit_another_users_rule(): void
    {
        $foreign = CategoryRule::factory()->for(User::factory()->create())->create(['pattern' => 'MINE']);
        $token = $this->stage($this->threeShellRows());

        $this->put_rule($foreign, $token)->assertNotFound();

        $this->assertSame('MINE', $foreign->fresh()->pattern);
    }

    public function test_an_edit_rejects_a_category_belonging_to_another_user(): void
    {
        $rule = CategoryRule::factory()->for($this->user)->for($this->gas)->create(['pattern' => 'SHELL OIL']);
        $other = Category::factory()->for(User::factory()->create())->create();
        $token = $this->stage($this->threeShellRows());

        $this->put_rule($rule, $token, ['category_id' => $other->id])
            ->assertStatus(422)
            ->assertJsonValidationErrors('category_id');

        $this->assertSame($this->gas->id, $rule->fresh()->category_id);
    }
}
