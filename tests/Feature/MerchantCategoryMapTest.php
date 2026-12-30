<?php

namespace Tests\Feature;

use App\Enums\AliasSource;
use App\Models\Account;
use App\Models\Category;
use App\Models\CategoryAlias;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Mapping a merchant label onto one of the user's categories.
 *
 * This used to be a standing card in Settings enumerating all seventeen labels.
 * It was retired in 2026-09: the concept tier answers most of them without any
 * mapping at all, and the ones left over are better asked about on the import
 * preview, where the label is visibly costing the user rows. That move is also
 * what makes committing an alias honest — an alias resolves silently ever
 * after, so the user has to have been shown the word they agreed to, which a
 * Settings card they never opened could not do.
 */
class MerchantCategoryMapTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Account $account;

    protected function setUp(): void
    {
        parent::setUp();
        // As in ImportRuleTest: never the real parked-uploads folder.
        Storage::fake('local');
        $this->user = User::factory()->create();
        $this->account = Account::factory()->for($this->user)->create();
        $this->actingAs($this->user);
    }

    /** PUBLIX is Groceries in the bundled table; "Food Shopping" is not. */
    private function previewOnePublixRow(): TestResponse
    {
        return $this->post(route('import.preview', $this->account), [
            'file' => UploadedFile::fake()->createWithContent(
                'bank.csv', "Date,Description,Amount\n2026-03-01,PUBLIX #3611,-84.20\n",
            ),
        ]);
    }

    public function test_the_preview_offers_a_picker_for_a_label_nothing_answers(): void
    {
        Category::factory()->for($this->user)->create(['name' => 'Rent']);

        $this->previewOnePublixRow()->assertOk()
            ->assertViewHas('unmappedLabels', fn ($labels) => $labels['Groceries']['count'] === 1)
            ->assertSee('Recognized, but not mapped to your categories')
            ->assertSee('labels[Groceries]', escape: false);
    }

    /**
     * Feature parity with "Categories Found in File": a New… button that opens
     * the same modal, and the row count is a popover naming the transactions
     * rather than a bare number.
     */
    public function test_the_label_card_offers_a_new_category_button_and_a_row_popover(): void
    {
        Category::factory()->for($this->user)->create(['name' => 'Rent']);

        $this->previewOnePublixRow()->assertOk()
            ->assertSee('data-cat-kind="label"', escape: false)
            ->assertSee('data-cat-key="Groceries"', escape: false)
            ->assertSee('data-bs-toggle="popover"', escape: false)
            ->assertSee('PUBLIX #3611', escape: false);
    }

    /**
     * The count is the point of the card rather than decoration: it is what
     * says which of several unmapped labels is worth a decision now.
     */
    public function test_the_card_counts_the_rows_each_label_claims(): void
    {
        Category::factory()->for($this->user)->create(['name' => 'Rent']);

        $this->post(route('import.preview', $this->account), [
            'file' => UploadedFile::fake()->createWithContent('bank.csv',
                "Date,Description,Amount\n"
                ."2026-03-01,PUBLIX #3611,-84.20\n"
                ."2026-03-02,PUBLIX #3611,-19.40\n"
            ),
        ])->assertOk()->assertViewHas('unmappedLabels', fn ($labels) => $labels['Groceries']['count'] === 2);
    }

    /**
     * The popover lists payees only, deduped — a repeat merchant (two charges
     * at the same PUBLIX) is most of why a row count runs high, and it is not
     * two lines of the same word. Asserted against the popover trigger's own
     * data-bs-content attribute rather than the page as a whole, since the
     * Rows table below legitimately repeats the payee (and shows the date and
     * amount) once per transaction.
     */
    public function test_the_row_popover_lists_each_payee_once_with_no_date_or_amount(): void
    {
        Category::factory()->for($this->user)->create(['name' => 'Rent']);

        $this->post(route('import.preview', $this->account), [
            'file' => UploadedFile::fake()->createWithContent('bank.csv',
                "Date,Description,Amount\n"
                ."2026-03-01,PUBLIX #3611,-84.20\n"
                ."2026-03-02,PUBLIX #3611,-19.40\n"
            ),
        ])->assertOk()
            // Exactly one line: a duplicate or a date/amount appended would
            // change this attribute's value.
            ->assertSee('data-bs-content="PUBLIX #3611"', escape: false);
    }

    /**
     * A label the concept tier can already place is not a gap, so it must not
     * be asked about. "Food Shopping" reads as the groceries concept, which is
     * exactly the work that shrank this card to nothing for most users.
     */
    public function test_a_label_the_concept_tier_places_is_not_asked_about(): void
    {
        Category::factory()->for($this->user)->create(['name' => 'Food Shopping']);

        $this->previewOnePublixRow()->assertOk()
            ->assertViewHas('unmappedLabels', [])
            ->assertDontSee('Recognized, but not mapped to your categories');
    }

    /**
     * A row can satisfy both cards' conditions at once — the file names a
     * category that resolves to nothing of the user's, *and* the payee is a
     * recognized merchant — but only "Categories Found in File" may claim it.
     * Without this, both cards' fan-outs would be able to write the same
     * row's select, and whichever picker was touched last would silently
     * overwrite the other.
     */
    public function test_a_row_with_its_own_unresolved_category_is_not_also_offered_as_a_recognized_merchant(): void
    {
        Category::factory()->for($this->user)->create(['name' => 'Rent']);

        $this->post(route('import.preview', $this->account), [
            'file' => UploadedFile::fake()->createWithContent('bank.csv',
                "Date,Description,Category,Amount\n2026-03-01,PUBLIX #3611,Xyzzy123,-84.20\n"
            ),
        ])->assertOk()
            ->assertViewHas('distinctCategories', fn ($cats) => array_key_exists('xyzzy123', $cats))
            ->assertViewHas('unmappedLabels', [])
            ->assertSee('Categories Found in File')
            ->assertDontSee('Recognized, but not mapped to your categories')
            ->assertDontSee('data-label="Groceries"', escape: false);
    }

    public function test_committing_remembers_the_chosen_label_mapping(): void
    {
        $rent = Category::factory()->for($this->user)->create(['name' => 'Rent']);
        $token = $this->previewOnePublixRow()->viewData('token');

        $this->post(route('import.commit', $this->account), [
            'token' => $token,
            'mapping' => ['date' => 0, 'payee' => 1, 'amount' => 2],
            'rows' => [['import' => 1, 'category_id' => $rent->id]],
            'labels' => ['Groceries' => $rent->id],
        ])->assertRedirect();

        $alias = CategoryAlias::where('user_id', $this->user->id)->where('alias', 'Groceries')->first();

        $this->assertNotNull($alias, 'the label the user was shown should be remembered');
        $this->assertSame($rent->id, $alias->category_id);
        $this->assertSame(AliasSource::Merchant, $alias->source);
    }

    /** A blank picker is "not now", not "clear it" — the card only shows gaps. */
    public function test_a_blank_label_picker_stores_nothing(): void
    {
        $rent = Category::factory()->for($this->user)->create(['name' => 'Rent']);
        $token = $this->previewOnePublixRow()->viewData('token');

        $this->post(route('import.commit', $this->account), [
            'token' => $token,
            'mapping' => ['date' => 0, 'payee' => 1, 'amount' => 2],
            'rows' => [['import' => 1, 'category_id' => $rent->id]],
            'labels' => ['Groceries' => ''],
        ])->assertRedirect();

        $this->assertDatabaseCount('category_aliases', 0);
    }

    public function test_it_refuses_a_category_belonging_to_someone_else(): void
    {
        $rent = Category::factory()->for($this->user)->create(['name' => 'Rent']);
        $theirs = Category::factory()->for(User::factory()->create())->create(['name' => 'Groceries']);
        $token = $this->previewOnePublixRow()->viewData('token');

        $this->post(route('import.commit', $this->account), [
            'token' => $token,
            'mapping' => ['date' => 0, 'payee' => 1, 'amount' => 2],
            'rows' => [['import' => 1, 'category_id' => $rent->id]],
            'labels' => ['Groceries' => $theirs->id],
        ])->assertSessionHasErrors('labels.Groceries');

        $this->assertDatabaseCount('category_aliases', 0);
    }

    /**
     * A stale preview posting a label that is no longer one of the seventeen is
     * dropped rather than rejected: the import itself is fine and refusing it
     * over a mapping would lose the rows.
     */
    public function test_an_unknown_label_is_ignored_rather_than_rejected(): void
    {
        $rent = Category::factory()->for($this->user)->create(['name' => 'Rent']);
        $token = $this->previewOnePublixRow()->viewData('token');

        $this->post(route('import.commit', $this->account), [
            'token' => $token,
            'mapping' => ['date' => 0, 'payee' => 1, 'amount' => 2],
            'rows' => [['import' => 1, 'category_id' => $rent->id]],
            'labels' => ['Sorcery' => $rent->id],
        ])->assertRedirect();

        $this->assertDatabaseCount('category_aliases', 0);
    }

    /**
     * Both kinds of mapping now live in one Settings list. Before this, a
     * merchant alias was filtered out of it and so could not be corrected or
     * forgotten anywhere once the card that wrote it was gone.
     */
    public function test_settings_lists_both_kinds_of_mapping(): void
    {
        $groceries = Category::factory()->for($this->user)->create(['name' => 'Groceries']);
        CategoryAlias::remember('Food Shopping', $groceries->id, $this->user->id, AliasSource::File);
        CategoryAlias::remember('Restaurants', $groceries->id, $this->user->id, AliasSource::Merchant);

        $this->get(route('settings.import-mappings'))->assertOk()
            ->assertSee('Remembered Mappings')
            ->assertSee('Food Shopping')
            ->assertSee('Restaurants')
            ->assertSee('From a file')
            ->assertSee('Merchant category');
    }

    /** The retired card leaves no route behind. */
    public function test_the_standing_merchant_card_is_gone(): void
    {
        Category::factory()->for($this->user)->create(['name' => 'Groceries']);

        $this->get(route('settings.import-mappings'))->assertOk()
            ->assertDontSee('Merchant Categories')
            ->assertDontSee('labels[', escape: false);

        $this->assertFalse(app('router')->has('category-aliases.merchant'));
    }
}
