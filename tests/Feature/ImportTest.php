<?php

namespace Tests\Feature;

use App\Enums\RuleMatchField;
use App\Models\Account;
use App\Models\Category;
use App\Models\CategoryRule;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ImportTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Account $account;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->user = $this->signIn();
        $this->account = Account::factory()->for($this->user)->create();
    }

    private function uploadCsv(string $content): string
    {
        $this->post("/accounts/{$this->account->id}/import/preview", [
            'file' => UploadedFile::fake()->createWithContent('bank.csv', $content),
        ])->assertOk();

        $files = Storage::files('imports/'.$this->user->id);
        $this->assertCount(1, $files);

        return basename($files[0], '.csv');
    }

    public function test_upload_shows_preview_with_guessed_mapping(): void
    {
        $this->post("/accounts/{$this->account->id}/import/preview", [
            'file' => UploadedFile::fake()->createWithContent(
                'bank.csv',
                "Date,Description,Amount\n2026-03-01,Coffee Shop,-4.50\n",
            ),
        ])->assertOk()
            ->assertSee('Coffee Shop')
            ->assertSee('Import Checked Rows');
    }

    /**
     * The flip checkbox is only honoured for a single signed Amount column —
     * in a Debit/Credit pair the columns already say which way each amount goes.
     * It used to render enabled there and do nothing, so a user could tick it,
     * watch it survive preview and commit, and have it change no figure at all.
     */
    public function test_the_preview_disables_the_flip_checkbox_in_debit_credit_mode(): void
    {
        $this->post("/accounts/{$this->account->id}/import/preview", [
            'file' => UploadedFile::fake()->createWithContent(
                'bank.csv',
                "Date,Description,Debit,Credit\n2026-03-01,Coffee Shop,4.50,\n",
            ),
        ])->assertOk()
            ->assertSee('x-bind:disabled="amountDisabled"', false);
    }

    public function test_commit_imports_checked_rows_with_categories(): void
    {
        $category = Category::factory()->for($this->user)->create();
        $token = $this->uploadCsv("Date,Description,Amount\n2026-03-01,Coffee Shop,-4.50\n2026-03-02,Skipped Store,-9.99\n");

        $this->post("/accounts/{$this->account->id}/import", [
            'token' => $token,
            'mapping' => ['date' => 0, 'payee' => 1, 'amount' => 2],
            'rows' => [
                0 => ['import' => 1, 'category_id' => $category->id],
                1 => [],
            ],
        ])->assertRedirect("/accounts/{$this->account->id}/ledger")
            ->assertSessionHas('status', 'Imported 1 transaction.');

        $transaction = Transaction::query()->sole();
        $this->assertSame('Coffee Shop', $transaction->payee);
        $this->assertSame($category->id, $transaction->category_id);
        Storage::assertMissing('imports/'.$this->user->id.'/'.$token.'.csv');
    }

    public function test_another_users_import_token_cannot_be_previewed_or_committed(): void
    {
        // User A parks an upload; its token is scoped to A's own directory.
        $token = $this->uploadCsv("Date,Description,Amount\n2026-03-01,Coffee Shop,-4.50\n");

        // User B signs in with their own account and replays A's token.
        $intruder = $this->signIn();
        $account = Account::factory()->for($intruder)->create();

        $this->post("/accounts/{$account->id}/import/preview", [
            'token' => $token,
            'mapping' => ['date' => 0, 'payee' => 1, 'amount' => 2],
        ])->assertNotFound();

        $this->post("/accounts/{$account->id}/import", [
            'token' => $token,
            'mapping' => ['date' => 0, 'payee' => 1, 'amount' => 2],
            'rows' => [0 => ['import' => 1]],
        ])->assertNotFound();

        $this->assertSame(0, Transaction::query()->count());
    }

    public function test_reimporting_the_same_rows_flags_duplicates(): void
    {
        $csv = "Date,Description,Amount\n2026-03-01,Coffee Shop,-4.50\n";
        $token = $this->uploadCsv($csv);
        $this->post("/accounts/{$this->account->id}/import", [
            'token' => $token,
            'mapping' => ['date' => 0, 'payee' => 1, 'amount' => 2],
            'rows' => [0 => ['import' => 1]],
        ])->assertRedirect();

        $this->post("/accounts/{$this->account->id}/import/preview", [
            'file' => UploadedFile::fake()->createWithContent('bank.csv', $csv),
        ])->assertOk()
            ->assertSee('Likely duplicate')
            ->assertSee('duplicate flagged')
            ->assertDontSee('duplicate unchecked');
    }

    public function test_a_possible_duplicate_is_named_and_left_unticked(): void
    {
        Transaction::factory()->for($this->user)->for($this->account)->create([
            'date' => '2026-03-01', 'payee' => 'Rent by hand', 'amount' => -1500,
        ]);

        $html = $this->post("/accounts/{$this->account->id}/import/preview", [
            'file' => UploadedFile::fake()->createWithContent('bank.csv', "Date,Description,Amount\n2026-03-02,ACH LANDLORD,-1500.00\n"),
        ])->assertOk()
            ->assertSee('Possible duplicate')
            ->assertSee('Rent by hand')
            ->getContent();

        $this->assertDoesNotMatchRegularExpression('/name="rows\[0\]\[import\]"[^>]*checked/', $html);
    }

    /**
     * Duplicate (a fingerprint match against an existing row) and suggested
     * (a guessed category) are independent signals — a row can carry both at
     * once — and both badges now live in the Status column rather than one
     * sitting above the category select. They must coexist rather than one
     * crowding out the other.
     */
    public function test_a_row_can_be_both_a_duplicate_and_a_suggestion(): void
    {
        Category::factory()->for($this->user)->create(['name' => 'Groceries']);
        $csv = "Date,Description,Amount,Category\n2026-03-01,Coffee Shop,-4.50,Grocerie\n";
        $token = $this->uploadCsv($csv);
        $this->post("/accounts/{$this->account->id}/import", [
            'token' => $token,
            'mapping' => ['date' => 0, 'payee' => 1, 'amount' => 2, 'category' => 3],
            'rows' => [0 => ['import' => 1]],
        ])->assertRedirect();

        $this->post("/accounts/{$this->account->id}/import/preview", [
            'file' => UploadedFile::fake()->createWithContent('bank.csv', $csv),
        ])->assertOk()
            ->assertSee('Likely duplicate')
            ->assertSee('Suggested');
    }

    public function test_foreign_account_and_foreign_category_are_rejected(): void
    {
        $foreignAccount = Account::factory()->create();
        $this->get("/accounts/{$foreignAccount->id}/import")->assertNotFound();

        $foreignCategory = Category::factory()->create();
        $token = $this->uploadCsv("Date,Description,Amount\n2026-03-01,Shop,-1.00\n");

        $this->post("/accounts/{$this->account->id}/import", [
            'token' => $token,
            'mapping' => ['date' => 0, 'payee' => 1, 'amount' => 2],
            'rows' => [0 => ['import' => 1, 'category_id' => $foreignCategory->id]],
        ])->assertSessionHasErrors('rows.0.category_id');
    }

    public function test_preview_with_category_column_prefills_and_lists_distinct_names(): void
    {
        $category = Category::factory()->for($this->user)->create(['name' => 'Groceries']);
        $token = $this->uploadCsv(
            "Date,Description,Amount,Category\n".
            "2026-03-01,Store,-10.00,groceries\n".
            "2026-03-02,Shop,-20.00,Mystery\n".
            "2026-03-03,Kiosk,-30.00,mystery\n"
        );

        $response = $this->post("/accounts/{$this->account->id}/import/preview", [
            'token' => $token,
            'mapping' => ['date' => 0, 'payee' => 1, 'amount' => 2, 'category' => 3],
        ])->assertOk()
            ->assertSee('Categories Found in File')
            ->assertSee('value="'.$category->id.'" selected', false)
            // The row-count popover, present per entry and naming the payees it covers.
            ->assertSee('data-cat-kind="category"', escape: false)
            ->assertSee('data-bs-toggle="popover"', escape: false)
            ->assertSee('2 rows', escape: false)
            ->assertSee('Shop', escape: false)
            ->assertSee('Kiosk', escape: false);

        // Case-insensitive dedupe: one distinct-card entry, keeping the first-seen casing
        $this->assertSame(1, substr_count($response->getContent(), 'data-cat-name="Mystery"'));
        $this->assertStringNotContainsString('data-cat-name="mystery"', $response->getContent());
    }

    /**
     * A suggestion has to reach the *row* selects, not just the distinct card. The card
     * only fans its value out on `change`, so a row rendered from the resolved id alone
     * sat on "Uncategorized" under a card showing the suggestion — and committing
     * imported it uncategorized unless the user happened to toggle the card away and back.
     */
    public function test_preview_preselects_a_suggested_category_on_every_row(): void
    {
        $category = Category::factory()->for($this->user)->create(['name' => 'Groceries']);
        $token = $this->uploadCsv(
            "Date,Description,Amount,Category\n".
            "2026-03-01,Store,-10.00,Grocerie\n".
            "2026-03-02,Shop,-20.00,Grocerie\n"
        );

        $html = $this->post("/accounts/{$this->account->id}/import/preview", [
            'token' => $token,
            'mapping' => ['date' => 0, 'payee' => 1, 'amount' => 2, 'category' => 3],
        ])->assertOk()->assertSee('Suggested')->getContent();

        // Per row rather than a page-wide count: the column-mapping selects above carry
        // `selected` options of their own, whose values are column indexes.
        foreach ([0, 1] as $row) {
            $this->assertMatchesRegularExpression(
                '/name="rows\['.$row.'\]\[category_id\]".*?value="'.$category->id.'" selected.*?<\/select>/s',
                $html,
                "row {$row}",
            );
        }
    }

    public function test_commit_round_trips_category_mapping(): void
    {
        Category::factory()->for($this->user)->create(['name' => 'Groceries']);
        $token = $this->uploadCsv("Date,Description,Amount,Category\n2026-03-01,Store,-10.00,Groceries\n");

        $this->post("/accounts/{$this->account->id}/import", [
            'token' => $token,
            'mapping' => ['date' => 0, 'payee' => 1, 'amount' => 2, 'category' => 3],
            'rows' => [0 => ['import' => 1]],
        ])->assertRedirect("/accounts/{$this->account->id}/ledger")
            ->assertSessionHas('status', 'Imported 1 transaction.');

        // The commit is decision-driven: no category_id in the row decision means
        // uncategorized, even though the CSV cell matched an existing category.
        $this->assertNull(Transaction::query()->sole()->category_id);
    }

    /**
     * One button, two modes, picked by the row's own tier. A row nothing holds
     * offers Add; a row a rule holds offers Edit, which is the only place the
     * rule that decided it is identified at all. A row whose own category
     * column resolved gets neither — that tier outranks rules, so a rule
     * written there would sit inert — and an errored row has nothing to write
     * a rule about.
     */
    public function test_the_preview_offers_add_or_edit_by_which_tier_holds_the_row(): void
    {
        $groceries = Category::factory()->for($this->user)->create(['name' => 'Groceries']);
        $shopping = Category::factory()->for($this->user)->create(['name' => 'Shopping']);
        CategoryRule::factory()->for($this->user)->for($shopping)->create([
            'pattern' => 'AMAZON',
            'match_field' => RuleMatchField::Payee,
        ]);

        $response = $this->post("/accounts/{$this->account->id}/import/preview", [
            'file' => UploadedFile::fake()->createWithContent('bank.csv',
                "Date,Description,Amount,Category\n"
                ."2026-03-01,WHOLE FOODS,-42.00,Groceries\n"   // row 0: category column resolved
                ."2026-03-02,AMAZON.COM*A1B2,-19.99,\n"        // row 1: a rule already has it
                ."2026-03-03,SOME PLACE,-5.00,\n"              // row 2: nothing has it
                ."not-a-date,BROKEN ROW,-1.00,\n"              // row 3: errored
            ),
        ])->assertOk();

        $html = $response->getContent();

        // Row 0's category came from the file's own column, which outranks
        // rules — neither offer applies.
        $this->assertStringNotContainsString('data-row="0"', $html);
        // Row 3 errored and renders no category cell at all.
        $this->assertStringNotContainsString('data-row="3"', $html);

        // Row 1 is held by a rule, so it offers Edit, prefilled from the rule.
        $this->assertMatchesRegularExpression('/data-row="1"[^>]*is-editing|is-editing[^>]*data-row="1"/', $html);
        $this->assertStringContainsString('data-pattern="AMAZON"', $html);

        // Row 2 is held by nothing, so it offers Add, prefilled from its payee.
        $this->assertStringContainsString('data-row="2"', $html);
        $this->assertStringContainsString('data-add-pattern="SOME PLACE"', $html);
    }

    public function test_upload_requires_a_csv_file(): void
    {
        $this->post("/accounts/{$this->account->id}/import/preview", [
            'file' => UploadedFile::fake()->create('statement.pdf', 10, 'application/pdf'),
        ])->assertSessionHasErrors('file');
    }
}
