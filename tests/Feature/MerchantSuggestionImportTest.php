<?php

namespace Tests\Feature;

use App\Enums\AliasSource;
use App\Enums\RuleMatchField;
use App\Models\Account;
use App\Models\Category;
use App\Models\CategoryAlias;
use App\Models\CategoryRule;
use App\Models\Transaction;
use App\Models\User;
use App\Services\CsvImportService;
use App\Support\RulePattern;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * The case the merchant tier exists for: a bank export with **no category
 * column**, which is most of them. Before this tier those files had no
 * categorization path at all and imported entirely Uncategorized.
 */
class MerchantSuggestionImportTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Account $account;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create();
        $this->account = Account::factory()->for($this->user)->create();
    }

    private function preview(string $csv): array
    {
        Storage::fake('local');
        $path = Storage::path('preview.csv');
        file_put_contents($path, $csv);

        return app(CsvImportService::class)->preview(
            $this->account,
            $path,
            ['date' => 0, 'payee' => 1, 'amount' => 2],
        );
    }

    public function test_a_payment_to_a_person_is_left_for_the_user_and_a_rule_still_files_them(): void
    {
        // Transfer is mapped, so before the payment-app tier the bundled
        // table's first names would have preselected it for this row.
        $transfer = Category::factory()->for($this->user)->create(['name' => 'Transfer']);
        $rent = Category::factory()->for($this->user)->create(['name' => 'Rent']);
        $csv = "Date,Description,Amount\n"
            ."2026-03-01,ZELLE PAYMENT TO ANDREW SMITH 19238,-40.00\n"
            ."2026-03-02,ZELLE PAYMENT TO JANE DOE 55120,-950.00\n";

        $rows = $this->preview($csv);

        $this->assertNull($rows[0]['category_id']);
        $this->assertNull($rows[0]['suggested_id'], 'a person is never guessed as '.$transfer->name);
        $this->assertSame('peer', $rows[0]['suggested_via']);
        $this->assertNull($rows[0]['suggested_label']);

        // The rule the row's own button proposes.
        CategoryRule::factory()->for($this->user)->for($rent)->create([
            'pattern' => RulePattern::forPayee('ZELLE PAYMENT TO JANE DOE 55120'),
            'match_field' => RuleMatchField::Payee,
        ]);

        $rows = $this->preview($csv);

        $this->assertSame($rent->id, $rows[1]['category_id']);
        $this->assertNull($rows[0]['category_id'], 'a rule for one person files nobody else');
    }

    public function test_a_file_with_no_category_column_still_gets_suggestions(): void
    {
        Category::factory()->for($this->user)->create(['name' => 'Groceries']);

        $rows = $this->preview("Date,Description,Amount\n2026-03-01,PUBLIX #3611,-84.20\n");

        $this->assertNull($rows[0]['category_id'], 'a guess must never resolve');
        $this->assertNotNull($rows[0]['suggested_id']);
        $this->assertSame('merchant', $rows[0]['suggested_via']);
        $this->assertSame('Groceries', $rows[0]['suggested_label']);
    }

    public function test_a_suggestion_reaches_a_differently_named_category_through_the_map(): void
    {
        $food = Category::factory()->for($this->user)->create(['name' => 'Food']);
        CategoryAlias::remember('Groceries', $food->id, $this->user->id, AliasSource::Merchant);

        $rows = $this->preview("Date,Description,Amount\n2026-03-01,PUBLIX #3611,-84.20\n");

        $this->assertSame($food->id, $rows[0]['suggested_id']);
    }

    public function test_a_recognised_merchant_with_no_mapping_names_its_label(): void
    {
        Category::factory()->for($this->user)->create(['name' => 'Rent']);

        $rows = $this->preview("Date,Description,Amount\n2026-03-01,PUBLIX #3611,-84.20\n");

        $this->assertNull($rows[0]['suggested_id']);
        $this->assertSame('Groceries', $rows[0]['suggested_label'], 'the preview needs this to offer a fix');
    }

    public function test_the_users_own_history_beats_the_bundled_table(): void
    {
        $household = Category::factory()->for($this->user)->create(['name' => 'Household']);
        Category::factory()->for($this->user)->create(['name' => 'Groceries']);
        Transaction::factory()->for($this->account)->create([
            'user_id' => $this->user->id, 'payee' => 'PUBLIX #2201',
            'category_id' => $household->id, 'amount' => -30.00,
        ]);

        $rows = $this->preview("Date,Description,Amount\n2026-03-01,PUBLIX #3611,-84.20\n");

        $this->assertSame($household->id, $rows[0]['suggested_id']);
        $this->assertSame('history', $rows[0]['suggested_via']);
    }

    public function test_the_file_s_own_category_column_still_outranks_the_payee(): void
    {
        // A file that names a category is making a claim about itself; reading
        // the payee is guessing about a file that did not say.
        Storage::fake('local');
        $path = Storage::path('c.csv');
        file_put_contents($path, "Date,Description,Category,Amount\n2026-03-01,PUBLIX #3611,Household,-84.20\n");
        $household = Category::factory()->for($this->user)->create(['name' => 'Household']);
        Category::factory()->for($this->user)->create(['name' => 'Groceries']);

        $rows = app(CsvImportService::class)->preview(
            $this->account, $path, ['date' => 0, 'payee' => 1, 'category' => 2, 'amount' => 3],
        );

        $this->assertSame($household->id, $rows[0]['category_id']);
        $this->assertNull($rows[0]['suggested_id']);
    }

    public function test_nothing_is_written_without_the_row_being_approved(): void
    {
        Category::factory()->for($this->user)->create(['name' => 'Groceries']);
        Storage::fake('local');
        $path = Storage::path('c.csv');
        file_put_contents($path, "Date,Description,Amount\n2026-03-01,PUBLIX #3611,-84.20\n");

        $imported = app(CsvImportService::class)->commit(
            $this->account, $path, ['date' => 0, 'payee' => 1, 'amount' => 2], [],
        );

        $this->assertSame(0, $imported);
        $this->assertSame(0, Transaction::query()->count());
    }

    public function test_confirming_a_suggestion_imports_it_but_learns_no_alias(): void
    {
        // A merchant suggestion is not a statement about a *name*, and the user
        // was never shown the label, so there is nothing here they agreed to
        // remember. Mapping a label is an act on the settings card.
        $groceries = Category::factory()->for($this->user)->create(['name' => 'Groceries']);
        Storage::fake('local');
        $path = Storage::path('c.csv');
        file_put_contents($path, "Date,Description,Amount\n2026-03-01,PUBLIX #3611,-84.20\n");

        $imported = app(CsvImportService::class)->commit(
            $this->account, $path, ['date' => 0, 'payee' => 1, 'amount' => 2],
            [0 => ['import' => '1', 'category_id' => $groceries->id]],
        );

        $this->assertSame(1, $imported);
        $this->assertSame($groceries->id, Transaction::query()->first()->category_id);
        $this->assertSame(0, CategoryAlias::query()->count());
    }

    public function test_the_preview_names_a_recognised_merchant_it_cannot_map(): void
    {
        $this->actingAs($this->user);
        Category::factory()->for($this->user)->create(['name' => 'Rent']);

        $response = $this->post(route('import.preview', $this->account), [
            'file' => UploadedFile::fake()->createWithContent(
                'bank.csv', "Date,Description,Amount\n2026-03-01,PUBLIX #3611,-84.20\n",
            ),
        ]);

        // The label, its row count, and a picker to fix it on the spot — this
        // used to be a notice pointing at a Settings card that no longer exists.
        $response->assertOk()
            ->assertViewHas('unmappedLabels', fn ($labels) => $labels['Groceries']['count'] === 1)
            ->assertSee('Recognized, but not mapped to your categories')
            ->assertSee('labels[Groceries]', escape: false);
    }
}
