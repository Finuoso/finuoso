<?php

namespace Tests\Unit;

use App\Enums\RuleMatchField;
use App\Enums\TransactionSource;
use App\Enums\TransactionStatus;
use App\Models\Account;
use App\Models\Category;
use App\Models\CategoryAlias;
use App\Models\CategoryRule;
use App\Models\Transaction;
use App\Models\User;
use App\Services\CsvImportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CsvImportServiceTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Account $account;

    private CsvImportService $service;

    /** @var list<string> */
    private array $tempFiles = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create();
        $this->account = Account::factory()->for($this->user)->create();
        $this->service = new CsvImportService;
    }

    protected function tearDown(): void
    {
        foreach ($this->tempFiles as $file) {
            @unlink($file);
        }
        parent::tearDown();
    }

    private function csvFile(string $content): string
    {
        $path = tempnam(sys_get_temp_dir(), 'finuoso-csv-');
        file_put_contents($path, $content);
        $this->tempFiles[] = $path;

        return $path;
    }

    public function test_parse_reads_headers_and_skips_blank_lines(): void
    {
        $path = $this->csvFile("Date,Description,Amount\n2026-03-01,\"Coffee, twice\",-8.50\n\n2026-03-02,Market,-42.00\n");

        $parsed = $this->service->parse($path);

        $this->assertSame(['Date', 'Description', 'Amount'], $parsed['headers']);
        $this->assertCount(2, $parsed['rows']);
        $this->assertSame('Coffee, twice', $parsed['rows'][0][1]);
    }

    public function test_guess_mapping_finds_common_bank_headers(): void
    {
        $this->assertSame(
            ['date' => 0, 'payee' => 1, 'amount' => 2],
            $this->service->guessMapping(['Posted Date', 'Description', 'Amount']),
        );

        $this->assertSame(
            ['date' => 0, 'payee' => 1, 'debit' => 2, 'credit' => 3, 'memo' => 4],
            $this->service->guessMapping(['Date', 'Merchant Name', 'Debit', 'Credit', 'Memo']),
        );

        $this->assertSame(
            ['date' => 0, 'payee' => 1, 'amount' => 2, 'category' => 3],
            $this->service->guessMapping(['Date', 'Description', 'Amount', 'Category']),
        );
    }

    public function test_guess_mapping_reads_ynabs_outflow_and_inflow_as_the_debit_credit_pair(): void
    {
        // YNAB's register export header row. The category is the bare
        // "Category" (6), not "Category Group/Category" (4), whose combined
        // "Group: Name" values match nothing the user has.
        $this->assertSame(
            ['date' => 2, 'payee' => 3, 'category' => 6, 'memo' => 7, 'debit' => 8, 'credit' => 9],
            $this->service->guessMapping([
                'Account', 'Flag', 'Date', 'Payee', 'Category Group/Category', 'Category Group',
                'Category', 'Memo', 'Outflow', 'Inflow', 'Cleared',
            ]),
        );
    }

    public function test_preview_resolves_category_names_case_insensitively(): void
    {
        $category = Category::factory()->for($this->user)->create(['name' => 'Groceries']);
        $path = $this->csvFile(
            "Date,Payee,Amount,Category\n".
            "2026-03-01,Store,-10.00,gRoCeRiEs\n".
            "2026-03-02,Store,-20.00,Unknown Thing\n".
            "2026-03-03,Store,-30.00,\n"
        );
        $mapping = ['date' => 0, 'payee' => 1, 'amount' => 2, 'category' => 3];

        $preview = $this->service->preview($this->account, $path, $mapping);

        $this->assertSame('gRoCeRiEs', $preview[0]['category_name'], 'raw casing is preserved for display');
        $this->assertSame($category->id, $preview[0]['category_id']);
        $this->assertSame('Unknown Thing', $preview[1]['category_name']);
        $this->assertNull($preview[1]['category_id']);
        $this->assertNull($preview[2]['category_name']);
        $this->assertNull($preview[2]['category_id']);
    }

    public function test_preview_ignores_other_users_categories(): void
    {
        Category::factory()->create(['name' => 'Groceries']); // owned by a different user
        $path = $this->csvFile("Date,Payee,Amount,Category\n2026-03-01,Store,-10.00,Groceries\n");
        $mapping = ['date' => 0, 'payee' => 1, 'amount' => 2, 'category' => 3];

        $preview = $this->service->preview($this->account, $path, $mapping);

        $this->assertNull($preview[0]['category_id']);
    }

    public function test_preview_without_category_mapping_has_null_category_fields(): void
    {
        $path = $this->csvFile("Date,Payee,Amount\n2026-03-01,Store,-10.00\n");
        $mapping = ['date' => 0, 'payee' => 1, 'amount' => 2];

        $preview = $this->service->preview($this->account, $path, $mapping);

        $this->assertNull($preview[0]['category_name']);
        $this->assertNull($preview[0]['category_id']);
    }

    public function test_preview_parses_amount_column_with_flip(): void
    {
        $path = $this->csvFile("Date,Description,Amount\n03/05/2026,Grocery Mart,\"1,234.56\"\n2026-03-06,Refund Depot,(20.00)\n");
        $mapping = ['date' => 0, 'payee' => 1, 'amount' => 2, 'flip' => true];

        $preview = $this->service->preview($this->account, $path, $mapping);

        $this->assertSame('2026-03-05', $preview[0]['date']);
        $this->assertSame(-1234.56, $preview[0]['amount']);
        $this->assertSame(20.0, $preview[1]['amount'], 'flip turns the parenthesized negative into an inflow');
        $this->assertNull($preview[0]['error']);
    }

    public function test_preview_parses_debit_credit_columns(): void
    {
        $path = $this->csvFile("Date,Payee,Debit,Credit\n2026-03-01,Store,25.00,\n2026-03-02,Employer,,1000.00\n");
        $mapping = ['date' => 0, 'payee' => 1, 'debit' => 2, 'credit' => 3];

        $preview = $this->service->preview($this->account, $path, $mapping);

        $this->assertSame(-25.0, $preview[0]['amount']);
        $this->assertSame(1000.0, $preview[1]['amount']);
    }

    public function test_a_negative_debit_is_a_refund_not_a_second_charge(): void
    {
        // The bug this replaced: -abs($debit) forced a bank-reported refund back
        // into an outflow, leaving the month wrong by twice the refund.
        $path = $this->csvFile("Date,Payee,Debit,Credit\n2026-03-01,Store,-25.00,\n2026-03-02,Store,(30.00),\n");
        $mapping = ['date' => 0, 'payee' => 1, 'debit' => 2, 'credit' => 3];

        $preview = $this->service->preview($this->account, $path, $mapping);

        $this->assertSame(25.0, $preview[0]['amount']);
        $this->assertSame(30.0, $preview[1]['amount']);
    }

    public function test_a_negative_credit_is_a_reversed_deposit(): void
    {
        $path = $this->csvFile("Date,Payee,Debit,Credit\n2026-03-01,Employer,,-1000.00\n");
        $mapping = ['date' => 0, 'payee' => 1, 'debit' => 2, 'credit' => 3];

        $this->assertSame(-1000.0, $this->service->preview($this->account, $path, $mapping)[0]['amount']);
    }

    public function test_a_zero_debit_beside_a_blank_credit_is_a_real_zero_row(): void
    {
        // It used to fall through to `default => null` and error the row.
        $path = $this->csvFile("Date,Payee,Debit,Credit\n2026-03-01,Store,0.00,\n");
        $mapping = ['date' => 0, 'payee' => 1, 'debit' => 2, 'credit' => 3];

        $preview = $this->service->preview($this->account, $path, $mapping);

        $this->assertSame(0.0, $preview[0]['amount']);
        $this->assertNull($preview[0]['error']);
    }

    public function test_a_zero_in_the_unused_column_does_not_beat_the_filled_one(): void
    {
        // Plenty of banks write 0.00 rather than leaving the other column blank.
        $path = $this->csvFile("Date,Payee,Debit,Credit\n2026-03-01,Employer,0.00,1000.00\n");
        $mapping = ['date' => 0, 'payee' => 1, 'debit' => 2, 'credit' => 3];

        $this->assertSame(1000.0, $this->service->preview($this->account, $path, $mapping)[0]['amount']);
    }

    public function test_guess_mapping_skips_a_debit_credit_indicator_column(): void
    {
        // Its DR/CR values parse to null, so mapping it errors every row in the
        // file — the one wrong guess that leaves no correct row to correct it from.
        $mapping = $this->service->guessMapping(['Date', 'Description', 'Debit/Credit Indicator', 'Amount']);

        $this->assertArrayNotHasKey('debit', $mapping);
        $this->assertArrayNotHasKey('credit', $mapping);
        $this->assertSame(3, $mapping['amount']);
    }

    public function test_preview_flags_bad_rows_with_errors(): void
    {
        $path = $this->csvFile("Date,Payee,Amount\nnot-a-date,Store,5.00\n2026-03-01,,5.00\n2026-03-01,Store,abc\n");
        $mapping = ['date' => 0, 'payee' => 1, 'amount' => 2];

        $preview = $this->service->preview($this->account, $path, $mapping);

        $this->assertSame('Unrecognized date', $preview[0]['error']);
        $this->assertSame('Missing payee', $preview[1]['error']);
        $this->assertSame('Unrecognized amount', $preview[2]['error']);
    }

    public function test_preview_flags_duplicates_in_db_and_in_file(): void
    {
        Transaction::factory()->for($this->user)->for($this->account)->create([
            'date' => '2026-03-01', 'payee' => 'Grocery Mart', 'amount' => -50,
        ]);
        $path = $this->csvFile(
            "Date,Payee,Amount\n".
            "2026-03-01,GROCERY  mart,-50.00\n".   // same fingerprint as the DB row (normalized payee)
            "2026-03-02,New Shop,-10.00\n".
            "2026-03-02,New Shop,-10.00\n"          // in-file duplicate
        );
        $mapping = ['date' => 0, 'payee' => 1, 'amount' => 2];

        $preview = $this->service->preview($this->account, $path, $mapping);

        $this->assertTrue($preview[0]['duplicate']);
        $this->assertFalse($preview[1]['duplicate']);
        $this->assertTrue($preview[2]['duplicate']);
    }

    /**
     * The gap the dedupe rule closes: an imported row renamed in the ledger
     * keeps the fingerprint of what the bank sent, so re-importing the same
     * file still recognizes it exactly.
     */
    public function test_a_renamed_imported_row_is_still_an_exact_duplicate(): void
    {
        $path = $this->csvFile("Date,Payee,Amount\n2026-03-01,SQ *BLUE BOTTLE 0423,-6.25\n");
        $mapping = ['date' => 0, 'payee' => 1, 'amount' => 2];
        $this->service->commit($this->account, $path, $mapping, [0 => ['import' => 1]]);

        $imported = Transaction::query()->sole();
        $imported->update(['payee' => 'Blue Bottle Coffee']);

        $preview = $this->service->preview($this->account, $path, $mapping);

        $this->assertTrue($preview[0]['duplicate']);
        $this->assertFalse($preview[0]['possible_duplicate']);
    }

    /**
     * The formula guard prepends a character, so it has to run before the cut
     * to the column: truncating first handed a full-length value starting with
     * one of the guarded characters back one character over its column, which
     * MySQL's strict mode refuses — the whole commit failed. SQLite stores the
     * overlong value without complaint, which is why this asserts lengths.
     */
    public function test_a_guarded_value_still_fits_its_column(): void
    {
        $payee = '-'.str_repeat('P', 150);
        $memo = '='.str_repeat('M', 300);
        $category = '@'.str_repeat('C', 150);
        $path = $this->csvFile("Date,Payee,Memo,Category,Amount\n2026-03-01,{$payee},{$memo},{$category},-5.00\n");
        $mapping = ['date' => 0, 'payee' => 1, 'memo' => 2, 'category' => 3, 'amount' => 4];
        $groceries = Category::factory()->for($this->user)->create(['name' => 'Groceries']);

        $row = $this->service->preview($this->account, $path, $mapping)[0];
        $this->assertSame(120, mb_strlen($row['payee']));
        $this->assertSame(255, mb_strlen($row['memo']));
        $this->assertSame(100, mb_strlen($row['category_name']));
        $this->assertStringStartsWith("'-", $row['payee'], 'the guard still ran');

        $this->service->commit($this->account, $path, $mapping, [0 => ['import' => 1, 'category_id' => $groceries->id]]);

        $stored = Transaction::query()->sole();
        $this->assertSame(120, mb_strlen($stored->payee));
        $this->assertSame(255, mb_strlen($stored->memo));
        $this->assertSame(100, mb_strlen(CategoryAlias::query()->sole()->alias));
    }

    public function test_preview_flags_a_same_amount_row_within_the_window_as_a_possible_duplicate(): void
    {
        Transaction::factory()->for($this->user)->for($this->account)->create([
            'date' => '2026-03-01', 'payee' => 'Rent (typed by hand)', 'amount' => -1500,
        ]);
        $path = $this->csvFile(
            "Date,Payee,Amount\n".
            "2026-03-03,ACH LANDLORD LLC,-1500.00\n".
            "2026-03-03,Somewhere Else,-12.00\n"
        );

        $preview = $this->service->preview($this->account, $path, ['date' => 0, 'payee' => 1, 'amount' => 2]);

        $this->assertFalse($preview[0]['duplicate']);
        $this->assertTrue($preview[0]['possible_duplicate']);
        $this->assertSame(['date' => '2026-03-01', 'payee' => 'Rent (typed by hand)'], $preview[0]['duplicate_of']);
        $this->assertFalse($preview[1]['possible_duplicate']);
        $this->assertNull($preview[1]['duplicate_of']);
    }

    public function test_a_same_amount_row_outside_the_window_is_not_flagged(): void
    {
        Transaction::factory()->for($this->user)->for($this->account)->create([
            'date' => '2026-03-01', 'payee' => 'Streaming', 'amount' => -15.99,
        ]);
        $path = $this->csvFile("Date,Payee,Amount\n2026-03-05,NETFLIX.COM,-15.99\n");

        $preview = $this->service->preview($this->account, $path, ['date' => 0, 'payee' => 1, 'amount' => 2]);

        $this->assertFalse($preview[0]['possible_duplicate']);
    }

    /**
     * One existing row accounts for at most one file row, nearest date first:
     * two genuine coffees cannot both be written off against the one already
     * in the ledger.
     */
    public function test_an_existing_row_is_claimed_by_one_file_row_only(): void
    {
        Transaction::factory()->for($this->user)->for($this->account)->create([
            'date' => '2026-03-02', 'payee' => 'Coffee', 'amount' => -5,
        ]);
        $path = $this->csvFile(
            "Date,Payee,Amount\n".
            "2026-03-01,CAFE 12,-5.00\n".
            "2026-03-02,CAFE 12,-5.00\n"
        );

        $preview = $this->service->preview($this->account, $path, ['date' => 0, 'payee' => 1, 'amount' => 2]);

        $this->assertFalse($preview[0]['possible_duplicate']);
        $this->assertTrue($preview[1]['possible_duplicate']);
    }

    public function test_an_exact_duplicate_is_not_also_a_near_match_candidate(): void
    {
        Transaction::factory()->for($this->user)->for($this->account)->create([
            'date' => '2026-03-01', 'payee' => 'Grocery Mart', 'amount' => -50,
        ]);
        $path = $this->csvFile(
            "Date,Payee,Amount\n".
            "2026-03-01,Grocery Mart,-50.00\n".
            "2026-03-02,Other Grocer,-50.00\n"
        );

        $preview = $this->service->preview($this->account, $path, ['date' => 0, 'payee' => 1, 'amount' => 2]);

        $this->assertTrue($preview[0]['duplicate']);
        $this->assertFalse($preview[0]['possible_duplicate']);
        $this->assertFalse($preview[1]['possible_duplicate']);
    }

    public function test_preview_resolves_a_bank_name_through_a_stored_alias(): void
    {
        $fuel = Category::factory()->for($this->user)->create(['name' => 'Fuel']);
        CategoryAlias::remember('Gas/Fuel', $fuel->id, $this->user->id);
        $path = $this->csvFile("Date,Payee,Amount,Category\n2026-03-01,Shell,-40.00,Gas/Fuel\n");

        $row = $this->service->preview($this->account, $path, ['date' => 0, 'payee' => 1, 'amount' => 2, 'category' => 3])[0];

        $this->assertSame($fuel->id, $row['category_id']);
        $this->assertNull($row['suggested_id']);
    }

    public function test_preview_suggests_a_close_bank_name_without_resolving_it(): void
    {
        $groceries = Category::factory()->for($this->user)->create(['name' => 'Groceries']);
        $path = $this->csvFile("Date,Payee,Amount,Category\n2026-03-01,Market,-40.00,Grocery Stores\n");

        $row = $this->service->preview($this->account, $path, ['date' => 0, 'payee' => 1, 'amount' => 2, 'category' => 3])[0];

        // Unlike the tracking worksheet, an unresolved name is not an error here.
        $this->assertNull($row['error']);
        $this->assertNull($row['category_id']);
        $this->assertSame($groceries->id, $row['suggested_id']);
    }

    public function test_a_payee_rule_categorizes_a_file_with_no_category_column(): void
    {
        $shopping = Category::factory()->for($this->user)->create(['name' => 'Shopping']);
        CategoryRule::factory()->for($this->user)->for($shopping)->create([
            'pattern' => 'AMAZON',
            'match_field' => RuleMatchField::Payee,
        ]);
        $path = $this->csvFile("Date,Payee,Amount\n2026-03-01,AMAZON.COM*A1B2C3,-19.99\n");

        $row = $this->service->preview($this->account, $path, ['date' => 0, 'payee' => 1, 'amount' => 2])[0];

        $this->assertSame($shopping->id, $row['category_id']);
    }

    /**
     * A row says which tier resolved it, not just what it resolved to. The
     * import preview offers its create-a-rule button only where nothing
     * confident has answered, and names the rule so a fan-out can tell the
     * rows it just took from the ones an earlier rule already had.
     */
    public function test_preview_reports_the_tier_that_resolved_a_row(): void
    {
        $groceries = Category::factory()->for($this->user)->create(['name' => 'Groceries']);
        $shopping = Category::factory()->for($this->user)->create(['name' => 'Shopping']);
        $rule = CategoryRule::factory()->for($this->user)->for($shopping)->create([
            'pattern' => 'AMAZON',
            'match_field' => RuleMatchField::Payee,
        ]);
        $path = $this->csvFile(
            "Date,Payee,Amount,Category\n"
            ."2026-03-01,WHOLE FOODS,-42.00,Groceries\n"
            ."2026-03-02,AMAZON.COM*A1B2C3,-19.99,\n"
            ."2026-03-03,SOME PLACE NOBODY KNOWS,-5.00,\n"
        );

        $rows = $this->service->preview($this->account, $path, ['date' => 0, 'payee' => 1, 'amount' => 2, 'category' => 3]);

        $this->assertSame('name', $rows[0]['resolved_via']);
        $this->assertNull($rows[0]['resolved_rule_id']);

        $this->assertSame('rule', $rows[1]['resolved_via']);
        $this->assertSame($rule->id, $rows[1]['resolved_rule_id']);

        $this->assertNull($rows[2]['resolved_via']);
        $this->assertNull($rows[2]['resolved_rule_id']);
    }

    public function test_a_category_column_match_wins_over_a_matching_rule(): void
    {
        $groceries = Category::factory()->for($this->user)->create(['name' => 'Groceries']);
        $shopping = Category::factory()->for($this->user)->create(['name' => 'Shopping']);
        CategoryRule::factory()->for($this->user)->for($shopping)->create([
            'pattern' => 'AMAZON',
            'match_field' => RuleMatchField::Payee,
        ]);
        $path = $this->csvFile("Date,Payee,Amount,Category\n2026-03-01,AMAZON.COM*A1B2C3,-19.99,Groceries\n");

        $row = $this->service->preview($this->account, $path, [
            'date' => 0, 'payee' => 1, 'amount' => 2, 'category' => 3,
        ])[0];

        $this->assertSame($groceries->id, $row['category_id']);
    }

    public function test_a_rule_fires_when_the_category_column_fails_to_resolve(): void
    {
        $shopping = Category::factory()->for($this->user)->create(['name' => 'Shopping']);
        CategoryRule::factory()->for($this->user)->for($shopping)->create([
            'pattern' => 'AMAZON',
            'match_field' => RuleMatchField::Payee,
        ]);
        $path = $this->csvFile("Date,Payee,Amount,Category\n2026-03-01,AMAZON.COM*A1B2C3,-19.99,Some Foreign Name\n");

        $row = $this->service->preview($this->account, $path, [
            'date' => 0, 'payee' => 1, 'amount' => 2, 'category' => 3,
        ])[0];

        $this->assertSame($shopping->id, $row['category_id']);
    }

    public function test_commit_remembers_a_chosen_category_for_an_unresolved_name(): void
    {
        $groceries = Category::factory()->for($this->user)->create(['name' => 'Groceries']);
        $path = $this->csvFile("Date,Payee,Amount,Category\n2026-03-01,Market,-40.00,Grocery Stores\n");
        $mapping = ['date' => 0, 'payee' => 1, 'amount' => 2, 'category' => 3];

        $this->service->commit($this->account, $path, $mapping, [
            0 => ['import' => '1', 'category_id' => $groceries->id],
        ]);

        $this->assertDatabaseHas('category_aliases', [
            'category_id' => $groceries->id, 'alias' => 'Grocery Stores', 'alias_key' => 'grocerystores',
        ]);
    }

    public function test_commit_does_not_remember_a_name_that_already_matched(): void
    {
        $groceries = Category::factory()->for($this->user)->create(['name' => 'Groceries']);
        $path = $this->csvFile("Date,Payee,Amount,Category\n2026-03-01,Market,-40.00,Groceries\n");

        $this->service->commit($this->account, $path, ['date' => 0, 'payee' => 1, 'amount' => 2, 'category' => 3], [
            0 => ['import' => '1', 'category_id' => $groceries->id],
        ]);

        $this->assertSame(0, CategoryAlias::count(), 'an exact match needs no alias');
    }

    public function test_commit_honours_the_just_this_once_opt_out(): void
    {
        $groceries = Category::factory()->for($this->user)->create(['name' => 'Groceries']);
        $path = $this->csvFile("Date,Payee,Amount,Category\n2026-03-01,Market,-40.00,Grocery Stores\n");

        $this->service->commit($this->account, $path, ['date' => 0, 'payee' => 1, 'amount' => 2, 'category' => 3], [
            0 => ['import' => '1', 'category_id' => $groceries->id],
        ], ['grocerystores' => '1']);

        $this->assertSame(0, CategoryAlias::count());
    }

    public function test_an_unresolved_name_still_imports_as_uncategorized(): void
    {
        Category::factory()->for($this->user)->create(['name' => 'Groceries']);
        $path = $this->csvFile("Date,Payee,Amount,Category\n2026-03-01,Market,-40.00,Nothing Like It\n");

        $imported = $this->service->commit($this->account, $path, ['date' => 0, 'payee' => 1, 'amount' => 2, 'category' => 3], [
            0 => ['import' => '1'],
        ]);

        // The tracking worksheet blocks the row; the ledger must not.
        $this->assertSame(1, $imported);
        $this->assertNull(Transaction::first()->category_id);
        $this->assertSame(0, CategoryAlias::count());
    }

    public function test_commit_inserts_only_approved_rows_with_import_fields(): void
    {
        $path = $this->csvFile("Date,Payee,Amount\n2026-03-01,Keep Me,-10.00\n2026-03-02,Skip Me,-20.00\nbad-date,Broken,-5.00\n");
        $mapping = ['date' => 0, 'payee' => 1, 'amount' => 2];

        $imported = $this->service->commit($this->account, $path, $mapping, [
            0 => ['import' => 1],
            1 => [],                    // unchecked
            2 => ['import' => 1],       // error row: must be ignored even if checked
        ]);

        $this->assertSame(1, $imported);
        $transaction = Transaction::query()->sole();
        $this->assertSame('Keep Me', $transaction->payee);
        $this->assertSame('-10.00', $transaction->amount);
        $this->assertSame(TransactionStatus::Cleared, $transaction->status);
        $this->assertSame(TransactionSource::Import, $transaction->source);
        $this->assertNotNull($transaction->imported_at);
        $this->assertSame($this->user->id, $transaction->user_id);
    }
}
