<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\ImportLayout;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * The remembered ledger-import column layout — see the remembered-layout rule
 * in docs/csv-import-rules.md.
 *
 * Every header row here is deliberately unguessable ("Col1,Col2,Col3"), because
 * a header CsvImportService::guessMapping() can read would make each assertion
 * ambiguous: the columns would be filled in correctly whether the layout was
 * remembered or merely guessed, so a test that passed would prove nothing. With
 * a header the guesser cannot read, an arriving preview either has a remembered
 * mapping or has none at all, and the two are told apart by whether the rows
 * render or the "map at least" prompt does.
 */
class ImportLayoutMemoryTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Account $account;

    private const MAPPING = ['date' => 0, 'payee' => 1, 'amount' => 2];

    private const HEADERS = 'Col1,Col2,Col3';

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->user = $this->signIn();
        $this->account = Account::factory()->for($this->user)->create(['name' => 'Everyday Checking']);
    }

    private function csv(string $headers = self::HEADERS): string
    {
        return $headers."\n2026-03-01,Coffee Shop,-4.50\n";
    }

    private function upload(Account $account, string $headers = self::HEADERS): string
    {
        $this->post("/accounts/{$account->id}/import/preview", [
            'file' => UploadedFile::fake()->createWithContent('bank.csv', $this->csv($headers)),
        ])->assertOk();

        $files = Storage::files('imports/'.$account->user_id);

        return basename(end($files), '.csv');
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function commit(Account $account, string $token, array $extra = []): void
    {
        $this->post("/accounts/{$account->id}/import", array_merge([
            'token' => $token,
            'mapping' => self::MAPPING,
            'rows' => [0 => ['import' => 1]],
            'remember_layout' => 1,
        ], $extra))->assertRedirect("/accounts/{$account->id}/ledger");
    }

    public function test_committing_an_import_remembers_its_column_layout(): void
    {
        $this->commit($this->account, $this->upload($this->account));

        $layout = ImportLayout::query()->sole();
        $this->assertSame($this->account->id, $layout->account_id);
        $this->assertSame($this->user->id, $layout->user_id);
        $this->assertSame(self::MAPPING, $layout->mapping);
        $this->assertSame(['Col1', 'Col2', 'Col3'], $layout->headers);
    }

    /**
     * The whole point: the second file from the same source skips the mapping
     * step entirely and arrives on the rows.
     */
    public function test_the_next_file_with_the_same_headings_arrives_already_mapped(): void
    {
        $this->commit($this->account, $this->upload($this->account));

        $this->post("/accounts/{$this->account->id}/import/preview", [
            'file' => UploadedFile::fake()->createWithContent('bank.csv', $this->csv()),
        ])->assertOk()
            ->assertSee('Coffee Shop')
            ->assertSee('(using the column layout you saved)')
            ->assertDontSee('Map at least a Date and Payee');
    }

    /**
     * An own saved layout is a decision already reported, so the Column
     * Mapping card starts collapsed with the Edit Mapping affordance and a
     * title naming why.
     */
    public function test_an_own_saved_layout_starts_the_mapping_card_collapsed(): void
    {
        $this->commit($this->account, $this->upload($this->account));

        $this->post("/accounts/{$this->account->id}/import/preview", [
            'file' => UploadedFile::fake()->createWithContent('bank.csv', $this->csv()),
        ])->assertOk()
            ->assertSee('(using the column layout you saved)')
            ->assertSee('Edit Mapping')
            ->assertSee('class="card-body collapse" id="columnMappingBody"', false);
    }

    /**
     * A fresh guess with no saved layout is still an open question, so the
     * card stays open with no Edit Mapping button — until Apply Mapping is
     * pressed (see test_applying_a_mapping_collapses_the_card below).
     */
    public function test_a_fresh_guess_leaves_the_mapping_card_open(): void
    {
        $this->post("/accounts/{$this->account->id}/import/preview", [
            'file' => UploadedFile::fake()->createWithContent('bank.csv', $this->csv()),
        ])->assertOk()
            ->assertDontSee('Edit Mapping')
            ->assertSee('class="card-body collapse show" id="columnMappingBody"', false);
    }

    /**
     * Pressing Apply Mapping settles the question even with nothing saved:
     * the card collapses onto the rows below, with a plain (unsuffixed)
     * title since nothing was remembered.
     */
    public function test_applying_a_mapping_collapses_the_card(): void
    {
        $token = $this->upload($this->account);

        $this->post("/accounts/{$this->account->id}/import/preview", [
            'token' => $token,
            'mapping' => self::MAPPING,
        ])->assertOk()
            ->assertSee('Edit Mapping')
            ->assertDontSee('(using the column layout you saved)')
            ->assertSee('class="card-body collapse" id="columnMappingBody"', false);
    }

    /**
     * The staleness guard, and the reason the signature is in the key at all: a
     * stored mapping is column *indices*, so a bank that adds or renames a
     * column must miss rather than silently point every field one column over.
     */
    public function test_a_changed_header_row_falls_back_to_the_mapping_step(): void
    {
        $this->commit($this->account, $this->upload($this->account));

        $this->post("/accounts/{$this->account->id}/import/preview", [
            'file' => UploadedFile::fake()->createWithContent('bank.csv', $this->csv('Col1,Col2,Col4')),
        ])->assertOk()
            ->assertSee('Map at least a Date and Payee')
            ->assertDontSee('(using the column layout you saved)');
    }

    /**
     * A miss writes its own row rather than overwriting the one that missed —
     * two shapes from one account are two layouts, which is what lets a user
     * who downloads from the bank some months and exports from a budgeting app
     * in others keep both answers.
     */
    public function test_a_second_shape_on_one_account_is_remembered_alongside_the_first(): void
    {
        $this->commit($this->account, $this->upload($this->account));
        $this->commit($this->account, $this->upload($this->account, 'Col1,Col2,Col4'));

        $this->assertSame(2, ImportLayout::query()->count());
    }

    public function test_case_and_spacing_in_the_headings_do_not_make_it_a_different_file(): void
    {
        $this->commit($this->account, $this->upload($this->account));

        $this->post("/accounts/{$this->account->id}/import/preview", [
            'file' => UploadedFile::fake()->createWithContent('bank.csv', $this->csv('COL1, col2 ,Col3')),
        ])->assertOk()->assertSee('(using the column layout you saved)');
    }

    public function test_declining_to_remember_writes_nothing(): void
    {
        $this->commit($this->account, $this->upload($this->account), ['remember_layout' => null]);

        $this->assertSame(0, ImportLayout::query()->count());
    }

    /**
     * Tier two: the same header row under another of the user's accounts is
     * offered as a guess, not applied as a decision — so the columns are
     * prefilled and the banner says to check them.
     */
    public function test_a_layout_from_another_account_is_offered_as_a_guess(): void
    {
        $other = Account::factory()->for($this->user)->create(['name' => 'Rainy Day Savings']);
        $this->commit($other, $this->upload($other));

        $this->post("/accounts/{$this->account->id}/import/preview", [
            'file' => UploadedFile::fake()->createWithContent('bank.csv', $this->csv()),
        ])->assertOk()
            ->assertSee('Coffee Shop')
            ->assertSee('Check these columns')
            ->assertSee('Rainy Day Savings')
            ->assertDontSee('(using the column layout you saved)');
    }

    /**
     * A borrowed layout is a guess being offered, not a decision being
     * reported, so it gets no collapse — "Check these columns" wants the
     * form left open, not tucked behind an Edit Mapping button.
     */
    public function test_a_borrowed_layout_leaves_the_mapping_card_open(): void
    {
        $other = Account::factory()->for($this->user)->create(['name' => 'Rainy Day Savings']);
        $this->commit($other, $this->upload($other));

        $this->post("/accounts/{$this->account->id}/import/preview", [
            'file' => UploadedFile::fake()->createWithContent('bank.csv', $this->csv()),
        ])->assertOk()
            ->assertDontSee('Edit Mapping')
            ->assertSee('class="card-body collapse show" id="columnMappingBody"', false);
    }

    /**
     * Accepting a borrowed layout saves it as this account's own, so the next
     * import of the same file is a plain hit and the warning stops.
     */
    public function test_accepting_a_borrowed_layout_makes_it_this_accounts_own(): void
    {
        $other = Account::factory()->for($this->user)->create(['name' => 'Rainy Day Savings']);
        $this->commit($other, $this->upload($other));
        $this->commit($this->account, $this->upload($this->account));

        $this->post("/accounts/{$this->account->id}/import/preview", [
            'file' => UploadedFile::fake()->createWithContent('bank.csv', $this->csv()),
        ])->assertOk()
            ->assertSee('(using the column layout you saved)')
            ->assertDontSee('Check these columns');
    }

    /**
     * Two other accounts reading one header row differently is evidence the row
     * is ambiguous, which is exactly when a confident preselection would be
     * worst — so nothing is borrowed. CategoryMatcher::suggest() refuses a tie
     * for the same reason.
     */
    public function test_other_accounts_disagreeing_about_the_same_headings_borrow_nothing(): void
    {
        $one = Account::factory()->for($this->user)->create(['name' => 'One']);
        $two = Account::factory()->for($this->user)->create(['name' => 'Two']);
        $this->commit($one, $this->upload($one));
        $this->commit($two, $this->upload($two), ['mapping' => self::MAPPING + ['flip' => 1]]);

        $this->post("/accounts/{$this->account->id}/import/preview", [
            'file' => UploadedFile::fake()->createWithContent('bank.csv', $this->csv()),
        ])->assertOk()
            ->assertSee('Map at least a Date and Payee')
            ->assertDontSee('Check these columns');
    }

    /**
     * Several accounts arriving at the *same* answer is one answer reached more
     * than once, not a tie — the grouping is by mapping, not by row count.
     */
    public function test_other_accounts_agreeing_still_offer_the_layout(): void
    {
        $one = Account::factory()->for($this->user)->create(['name' => 'One']);
        $two = Account::factory()->for($this->user)->create(['name' => 'Two']);
        $this->commit($one, $this->upload($one));
        $this->commit($two, $this->upload($two));

        $this->post("/accounts/{$this->account->id}/import/preview", [
            'file' => UploadedFile::fake()->createWithContent('bank.csv', $this->csv()),
        ])->assertOk()->assertSee('Check these columns');
    }

    public function test_a_layout_never_reaches_another_user(): void
    {
        $stranger = User::factory()->create();
        $theirs = Account::factory()->for($stranger)->create(['name' => 'Not Yours']);
        ImportLayout::remember($theirs, ['Col1', 'Col2', 'Col3'], self::MAPPING);

        $this->post("/accounts/{$this->account->id}/import/preview", [
            'file' => UploadedFile::fake()->createWithContent('bank.csv', $this->csv()),
        ])->assertOk()
            ->assertSee('Map at least a Date and Payee')
            ->assertDontSee('Not Yours');
    }

    public function test_import_memory_lists_a_saved_layout_and_forgets_it(): void
    {
        $this->commit($this->account, $this->upload($this->account));
        $layout = ImportLayout::query()->sole();

        $this->get('/settings/import-mappings')
            ->assertOk()
            ->assertSee('Saved File Layouts')
            ->assertSee('Everyday Checking')
            ->assertSee('Col1, Col2, Col3');

        $this->delete("/import-layouts/{$layout->id}")
            ->assertRedirect('/settings/import-mappings')
            ->assertSessionHas('status', 'Forgot the import layout for Everyday Checking.');

        $this->assertSame(0, ImportLayout::query()->count());
    }

    public function test_another_users_layout_cannot_be_forgotten(): void
    {
        $stranger = User::factory()->create();
        $theirs = Account::factory()->for($stranger)->create();
        $layout = ImportLayout::remember($theirs, ['Col1', 'Col2', 'Col3'], self::MAPPING);

        $this->delete("/import-layouts/{$layout->id}")->assertNotFound();

        $this->assertSame(1, ImportLayout::query()->count());
    }

    /**
     * The accounts-off rule: the toggle is visibility only, so the card goes
     * away and the rows stay put.
     */
    public function test_the_card_is_hidden_while_accounts_are_off(): void
    {
        $this->commit($this->account, $this->upload($this->account));

        $this->user->settings()->create(['accounts_enabled' => false]);
        // The import above already resolved settings() through the
        // accounts-enabled middleware, and actingAs hands every later request
        // that same User instance — so without dropping the cached relation
        // CurrentUser still reads the withDefault() model. The same trap the
        // settings rule in docs/architecture.md records for a save.
        $this->user->refresh();

        $this->get('/settings/import-mappings')
            ->assertOk()
            ->assertDontSee('Saved File Layouts');

        $this->assertSame(1, ImportLayout::query()->count());
    }
}
