<?php

namespace Tests\Feature;

use App\Enums\CashFlow;
use App\Enums\TrackingSource;
use App\Models\Category;
use App\Models\CategoryAlias;
use App\Models\TrackingEntry;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class TrackingCsvTest extends TestCase
{
    use RefreshDatabase;

    private const HEADER = "Category,Jan,Feb,Mar,Apr,May,Jun,Jul,Aug,Sep,Oct,Nov,Dec\n";

    private User $user;

    private Category $groceries;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->user = $this->signIn();
        $this->groceries = Category::factory()->for($this->user)
            ->create(['name' => 'Groceries', 'cash_flow' => CashFlow::Expense]);
    }

    /** Uploads a file and returns the staging token. */
    private function uploadCsv(string $content): string
    {
        $this->post('/tracking/2026/import/preview', [
            'file' => UploadedFile::fake()->createWithContent('worksheet.csv', $content),
        ])->assertOk();

        $files = Storage::files('imports/'.$this->user->id.'/tracking');
        $this->assertCount(1, $files);

        return basename($files[0], '.csv');
    }

    public function test_export_downloads_the_grid_as_csv(): void
    {
        TrackingEntry::factory()->for($this->user)->for($this->groceries)
            ->create(['year' => 2026, 'month' => 3, 'amount' => 412.55]);

        $response = $this->get('/tracking/2026/export')->assertOk();

        $this->assertSame('text/csv; charset=UTF-8', $response->headers->get('Content-Type'));
        $this->assertStringContainsString('finuoso-tracking-2026.csv', $response->headers->get('Content-Disposition'));

        $body = $response->streamedContent();
        $this->assertStringContainsString('Category,Jan,Feb,Mar', $body);
        // fputcsv encloses any field containing a space, so the section heading quotes itself.
        $this->assertStringContainsString('"Cash Out",,,', $body);
        $this->assertStringContainsString('Groceries,,,412.55,', $body);
    }

    public function test_export_only_includes_the_signed_in_users_data(): void
    {
        $other = User::factory()->create();
        Category::factory()->for($other)->create(['name' => 'Someone Elses Category']);

        $body = $this->get('/tracking/2026/export')->assertOk()->streamedContent();

        $this->assertStringNotContainsString('Someone Elses Category', $body);
    }

    public function test_upload_shows_a_preview_of_what_will_change(): void
    {
        TrackingEntry::factory()->for($this->user)->for($this->groceries)
            ->create(['year' => 2026, 'month' => 1, 'amount' => 400]);

        $this->post('/tracking/2026/import/preview', [
            'file' => UploadedFile::fake()->createWithContent(
                'worksheet.csv', self::HEADER."Groceries,415,,380,,,,,,,,,\n",
            ),
        ])
            ->assertOk()
            ->assertSee('Importing into 2026')
            ->assertSee('Groceries')
            ->assertSee('1 new')
            ->assertSee('1 changed')
            // The preview mirrors the worksheet's twelve-month layout, so it takes the
            // worksheet's frozen column and its width — see the wide-grid rule. The
            // checkbox and the name are one cell because only the cell at left: 0 can
            // pin; a second one would slide under it. And its headings stay on screen
            // as the rows scroll past (the sticky-header rule).
            ->assertSee('container-fluid container-grid', false)
            ->assertSee('zoomable-grid sticky-head', false)
            ->assertSee('import-grid', false)
            ->assertSee('sticky-col', false)
            ->assertSee('data-grid-zoom', false);

        $this->assertSame('400.00', TrackingEntry::first()->amount, 'preview writes nothing');
    }

    public function test_commit_merges_the_file_and_leaves_blank_months_alone(): void
    {
        TrackingEntry::factory()->for($this->user)->for($this->groceries)
            ->create(['year' => 2026, 'month' => 2, 'amount' => 250]);

        $token = $this->uploadCsv(self::HEADER."Groceries,400,,380,,,,,,,,,\n");

        $this->post('/tracking/2026/import', ['token' => $token, 'rows' => [0 => ['import' => '1']]])
            ->assertRedirect('/tracking/2026')
            ->assertSessionHas('status', 'Imported 2 amounts into 2026.');

        $amounts = TrackingEntry::where('category_id', $this->groceries->id)
            ->pluck('amount', 'month')->all();

        $this->assertSame(['1' => '400.00', '2' => '250.00', '3' => '380.00'], collect($amounts)->mapWithKeys(
            fn ($amount, $month) => [(string) $month => $amount],
        )->all());

        Storage::assertMissing('imports/'.$this->user->id.'/tracking/'.$token.'.csv');
    }

    // --- The sign-convention rule, end to end. ---

    /** A file from a tool that signs income positive and expense negative. */
    private const INVERTED = self::HEADER."Groceries,-40.00,-25.00,-60.00,-30.00,,,,,,,,\n";

    public function test_an_inverted_file_is_flipped_at_the_preview_and_says_so(): void
    {
        $this->post('/tracking/2026/import/preview', [
            'file' => UploadedFile::fake()->createWithContent('worksheet.csv', self::INVERTED),
        ])
            ->assertOk()
            ->assertSee('flipped for you')
            ->assertSee('4 of 4 amounts under Cash Out and Transfers in this file are negative')
            // The grid shows what will be written, not what the file said.
            ->assertSee('40.00')
            ->assertDontSee('-40.00');
    }

    public function test_the_preview_puts_the_files_signs_back_without_a_re_upload(): void
    {
        $token = $this->uploadCsv(self::INVERTED);

        $this->post('/tracking/2026/import/preview', ['token' => $token, 'flip_signs' => '1', 'set_flip' => '0'])
            ->assertOk()
            // Still says what it sees, but has stopped deciding: the user answered.
            ->assertSee('still look inverted')
            ->assertSee('-40.00');
    }

    public function test_committing_after_an_auto_flip_writes_the_figures_the_preview_showed(): void
    {
        $token = $this->uploadCsv(self::INVERTED);

        $this->post('/tracking/2026/import', [
            'token' => $token,
            'flip_signs' => '1',
            'rows' => [0 => ['import' => '1']],
        ])
            ->assertRedirect('/tracking/2026')
            ->assertSessionHas('status', 'Imported 4 amounts into 2026. Signs were flipped under Cash Out and Transfers.');

        $this->assertSame(
            ['40.00', '25.00', '60.00', '30.00'],
            TrackingEntry::where('category_id', $this->groceries->id)->orderBy('month')->pluck('amount')->all(),
        );
    }

    public function test_flipping_a_worksheet_signed_file_warns_that_it_may_not_need_it(): void
    {
        $this->post('/tracking/2026/import/preview', [
            'file' => UploadedFile::fake()->createWithContent(
                'worksheet.csv', self::HEADER."Groceries,40.00,25.00,60.00,30.00,,,,,,,,\n",
            ),
            'flip_signs' => '1',
        ])
            ->assertOk()
            // A ticked box is an instruction and is never overridden — but it is
            // still worth saying that it turns four months of spending into four
            // credits.
            ->assertSee('may not need flipping')
            ->assertSee('-40.00');
    }

    public function test_an_inverted_income_section_auto_flips_independently_of_a_healthy_cash_out(): void
    {
        Category::factory()->for($this->user)->create(['name' => 'Salary', 'cash_flow' => CashFlow::Income]);

        $this->post('/tracking/2026/import/preview', [
            'file' => UploadedFile::fake()->createWithContent(
                'worksheet.csv',
                self::HEADER
                ."Groceries,40.00,25.00,60.00,30.00,,,,,,,,\n"
                ."Salary,-2500.00,-2500.00,-2500.00,-2500.00,,,,,,,,\n"
            ),
        ])
            ->assertOk()
            // Cash Out is fine and gets the neutral banner…
            ->assertSee('exactly as written')
            // …while the Income section is decisively inverted and auto-flips on
            // its own — the mirror of what an inverted Cash Out section already
            // did, now available to Cash In too.
            ->assertSee('flipped for you')
            ->assertSee('4 of 4 amounts under Cash In in this file are negative')
            ->assertSee('2,500.00')
            ->assertDontSee('-2,500.00');
    }

    public function test_an_inverted_income_section_auto_flips_alongside_an_inverted_cash_out(): void
    {
        Category::factory()->for($this->user)->create(['name' => 'Salary', 'cash_flow' => CashFlow::Income]);

        $this->post('/tracking/2026/import/preview', [
            'file' => UploadedFile::fake()->createWithContent(
                'worksheet.csv',
                self::HEADER
                ."Groceries,-40.00,-25.00,-60.00,-30.00,,,,,,,,\n"
                ."Salary,-2500.00,-2500.00,-2500.00,-2500.00,,,,,,,,\n"
            ),
        ])
            ->assertOk()
            // Both sections auto-flip independently — two distinct verdicts,
            // stated with their own counts.
            ->assertSee('4 of 4 amounts under Cash Out and Transfers in this file are negative')
            ->assertSee('4 of 4 amounts under Cash In in this file are negative')
            ->assertSee('40.00')
            ->assertSee('2,500.00')
            ->assertDontSee('-40.00')
            ->assertDontSee('-2,500.00');
    }

    public function test_committing_after_an_income_auto_flip_writes_the_figures_the_preview_showed(): void
    {
        $salary = Category::factory()->for($this->user)->create(['name' => 'Salary', 'cash_flow' => CashFlow::Income]);
        $token = $this->uploadCsv(self::HEADER."Salary,-2500.00,-2500.00,-2500.00,-2500.00,,,,,,,,\n");

        $this->post('/tracking/2026/import', [
            'token' => $token,
            'flip_income' => '1',
            'rows' => [0 => ['import' => '1']],
        ])
            ->assertRedirect('/tracking/2026')
            ->assertSessionHas('status', 'Imported 4 amounts into 2026. Signs were flipped under Cash In.');

        $this->assertSame(
            ['2500.00', '2500.00', '2500.00', '2500.00'],
            TrackingEntry::where('category_id', $salary->id)->orderBy('month')->pluck('amount')->all(),
        );
    }

    public function test_committing_after_both_sections_auto_flip_reports_both(): void
    {
        Category::factory()->for($this->user)->create(['name' => 'Salary', 'cash_flow' => CashFlow::Income]);
        $token = $this->uploadCsv(
            self::HEADER
            ."Groceries,-40.00,-25.00,-60.00,-30.00,,,,,,,,\n"
            ."Salary,-2500.00,-2500.00,-2500.00,-2500.00,,,,,,,,\n"
        );

        $this->post('/tracking/2026/import', [
            'token' => $token,
            'flip_signs' => '1',
            'flip_income' => '1',
            'rows' => [0 => ['import' => '1'], 1 => ['import' => '1']],
        ])
            ->assertRedirect('/tracking/2026')
            ->assertSessionHas(
                'status',
                'Imported 8 amounts into 2026. Signs were flipped under Cash Out and Transfers, and Cash In.',
            );
    }

    public function test_an_explicit_no_income_flip_is_never_overridden_by_the_census(): void
    {
        Category::factory()->for($this->user)->create(['name' => 'Salary', 'cash_flow' => CashFlow::Income]);
        $token = $this->uploadCsv(self::HEADER."Salary,-2500.00,-2500.00,-2500.00,-2500.00,,,,,,,,\n");

        $this->post('/tracking/2026/import/preview', ['token' => $token, 'flip_income' => '1', 'set_flip_income' => '0'])
            ->assertOk()
            // Still says what it sees, but has stopped deciding: the user answered.
            ->assertSee('still look inverted')
            ->assertSee('-2,500.00');
    }

    public function test_flipping_a_worksheet_signed_income_section_warns_that_it_may_not_need_it(): void
    {
        Category::factory()->for($this->user)->create(['name' => 'Salary', 'cash_flow' => CashFlow::Income]);

        $this->post('/tracking/2026/import/preview', [
            'file' => UploadedFile::fake()->createWithContent(
                'worksheet.csv', self::HEADER."Salary,2500.00,2500.00,2500.00,2500.00,,,,,,,,\n",
            ),
            'flip_income' => '1',
        ])
            ->assertOk()
            ->assertSee('may not need flipping')
            ->assertSee('-2,500.00');
    }

    public function test_the_flip_is_reachable_from_the_preview_of_an_ordinary_file(): void
    {
        $this->post('/tracking/2026/import/preview', [
            'file' => UploadedFile::fake()->createWithContent(
                'worksheet.csv', self::HEADER."Groceries,415,,380,,,,,,,,,\n",
            ),
        ])
            ->assertOk()
            ->assertSee('exactly as written')
            ->assertSee('name="set_flip" value="1"', false);
    }

    public function test_the_income_flip_is_reachable_from_the_preview_of_an_ordinary_file(): void
    {
        Category::factory()->for($this->user)->create(['name' => 'Salary', 'cash_flow' => CashFlow::Income]);

        $this->post('/tracking/2026/import/preview', [
            'file' => UploadedFile::fake()->createWithContent(
                'worksheet.csv', self::HEADER."Salary,2500,2500,2500,2500,,,,,,,,\n",
            ),
        ])
            ->assertOk()
            ->assertSee('name="set_flip_income" value="1"', false);
    }

    public function test_unknown_category_is_reported_and_never_written(): void
    {
        $token = $this->uploadCsv(self::HEADER."Nonexistent,100,,,,,,,,,,,\n");

        $this->post('/tracking/2026/import/preview', ['token' => $token])
            ->assertOk()
            ->assertSee('Names that need a category')
            ->assertSee('Nonexistent')
            ->assertSee('No match');

        $this->post('/tracking/2026/import', ['token' => $token, 'rows' => [0 => ['import' => '1']]])
            ->assertRedirect('/tracking/2026')
            ->assertSessionHas('status', 'Imported 0 amounts into 2026.');

        $this->assertSame(0, TrackingEntry::count());
    }

    public function test_preview_offers_a_picker_with_a_close_name_preselected(): void
    {
        $token = $this->uploadCsv(self::HEADER."Grocery,100,,,,,,,,,,,\n");

        $this->post('/tracking/2026/import/preview', ['token' => $token])
            ->assertOk()
            ->assertSee('Names that need a category')
            ->assertSee('Suggested')
            ->assertSee('name="mappings[grocery]"', false)
            ->assertSee('name="once[grocery]"', false)
            // The suggestion is pre-filled but the row stays un-importable, so
            // pressing Import without applying can never act on the guess.
            ->assertSee('Apply mappings');
    }

    public function test_applying_a_mapping_resolves_the_row_before_commit(): void
    {
        $token = $this->uploadCsv(self::HEADER."Grocery Stores,100,,,,,,,,,,,\n");

        $this->post('/tracking/2026/import/preview', [
            'token' => $token,
            'mappings' => ['grocerystores' => $this->groceries->id],
        ])
            ->assertOk()
            ->assertDontSee('Names that need a category')
            ->assertSee('1 new');

        $this->post('/tracking/2026/import', [
            'token' => $token,
            'mappings' => ['grocerystores' => $this->groceries->id],
            'rows' => [0 => ['import' => '1']],
        ])->assertSessionHas('status', 'Imported 1 amount into 2026.');

        $this->assertSame('100.00', TrackingEntry::first()->amount);
        $this->assertSame($this->groceries->id, TrackingEntry::first()->category_id);
    }

    public function test_a_mapping_stays_changeable_after_it_is_applied(): void
    {
        $token = $this->uploadCsv(self::HEADER."Grocery Stores,100,,,,,,,,,,,\n");
        $other = Category::factory()->for($this->user)
            ->create(['name' => 'Household', 'cash_flow' => CashFlow::Expense]);

        $response = $this->post('/tracking/2026/import/preview', [
            'token' => $token,
            'mappings' => ['grocerystores' => $this->groceries->id],
            'once' => ['grocerystores' => '1'],
        ])->assertOk()
            ->assertDontSee('Names that need a category')
            ->assertSee('Your mappings')
            ->assertSee('data-mapped-names', false)
            ->assertSee('Change a mapping you made on this import (1)');

        $html = $response->getContent();
        // A picker showing the choice already made, and its once box as left —
        // and exactly one field per key, so nothing posts the mapping twice.
        $this->assertSame(1, substr_count($html, 'name="mappings[grocerystores]"'));
        $this->assertMatchesRegularExpression('/<option value="'.$this->groceries->id.'"\s+selected/', $html);
        $this->assertSame(1, substr_count($html, 'name="once[grocerystores]"'));
        $this->assertMatchesRegularExpression('/name="once\[grocerystores\]"\s+checked/', $html);

        // Changing it is one more Apply, not Start Over.
        $this->post('/tracking/2026/import', [
            'token' => $token,
            'mappings' => ['grocerystores' => $other->id],
            'rows' => [0 => ['import' => '1']],
        ])->assertSessionHas('status', 'Imported 1 amount into 2026.');

        $this->assertSame($other->id, TrackingEntry::first()->category_id);
    }

    public function test_a_name_summed_into_a_merged_row_can_still_be_remapped(): void
    {
        $csv = self::HEADER."Grocery Stores,100,,,,,,,,,,,\nCorner Shop,25,,,,,,,,,,,\n";
        $token = $this->uploadCsv($csv);

        $this->post('/tracking/2026/import/preview', [
            'token' => $token,
            'mappings' => ['grocerystores' => $this->groceries->id, 'cornershop' => $this->groceries->id],
        ])->assertOk()
            ->assertSee('Change a mapping you made on this import (2)')
            ->assertSee('name="mappings[cornershop]"', false);
    }

    public function test_a_file_that_needed_no_mappings_offers_none_to_change(): void
    {
        $token = $this->uploadCsv(self::HEADER."Groceries,100,,,,,,,,,,,\n");

        $this->post('/tracking/2026/import/preview', ['token' => $token])
            ->assertOk()
            ->assertDontSee('Your mappings')
            ->assertDontSee('data-mapped-names', false);
    }

    public function test_two_names_mapped_to_one_category_are_summed_through_the_whole_flow(): void
    {
        $csv = self::HEADER."Grocery Stores,100,,,,,,,,,,,\nCorner Shop,25,,,,,,,,,,,\n";
        $token = $this->uploadCsv($csv);
        $mappings = ['grocerystores' => $this->groceries->id, 'cornershop' => $this->groceries->id];

        $this->post('/tracking/2026/import/preview', ['token' => $token, 'mappings' => $mappings])
            ->assertOk()
            ->assertSee('the amounts have been added together')
            ->assertSee('1 summed')
            // The subtotal row is the one that writes, and it carries the sum.
            ->assertSee('import-total-row')
            ->assertSee('Summed from 2 rows')
            ->assertSee('125.00');

        $this->post('/tracking/2026/import', [
            'token' => $token,
            'mappings' => $mappings,
            // The group's decision key is its first contributing row.
            'rows' => [0 => ['import' => '1']],
        ])->assertSessionHas('status', 'Imported 1 amount into 2026.');

        $this->assertSame(1, TrackingEntry::count());
        $this->assertSame('125.00', TrackingEntry::first()->amount);
        // Both names are remembered, not just the first.
        $this->assertSame(['Corner Shop', 'Grocery Stores'], CategoryAlias::pluck('alias')->sort()->values()->all());
    }

    public function test_the_same_name_twice_is_summed_and_warned_about(): void
    {
        $token = $this->uploadCsv(self::HEADER."Groceries,100,,,,,,,,,,,\nGroceries,25,,,,,,,,,,,\n");

        $this->post('/tracking/2026/import/preview', ['token' => $token])
            ->assertOk()
            ->assertSee('alert-warning', false)
            ->assertSee('more than once in the file')
            ->assertSee('Same name 2', false)
            ->assertSee('125.00');
    }

    public function test_a_blank_over_a_stored_value_shows_what_the_worksheet_keeps(): void
    {
        $rent = Category::factory()->for($this->user)->create(['name' => 'Rent', 'cash_flow' => CashFlow::Expense]);
        TrackingEntry::factory()->for($this->user)->for($this->groceries)
            ->create(['year' => 2026, 'month' => 2, 'amount' => 250]);

        // February is supplied on the Rent row, so the blank February on
        // Groceries is a month the file passed over rather than one outside it.
        $token = $this->uploadCsv(self::HEADER."Groceries,100,,,,,,,,,,,\nRent,900,900,,,,,,,,,,\n");

        $this->post('/tracking/2026/import/preview', ['token' => $token])
            ->assertOk()
            ->assertSee('1 kept')
            // Notable, so it is offered as a decision rather than merely reported.
            ->assertSee('zero-toggle', false)
            ->assertSee('name="rows[0][zero][]" value="2"', false)
            ->assertSee('click to write 0.00 here instead of keeping 250.00')
            ->assertSee('250.00');

        $this->assertNotNull($rent->fresh());
    }

    public function test_a_blank_the_file_fills_in_nowhere_else_is_reported_but_not_offered(): void
    {
        TrackingEntry::factory()->for($this->user)->for($this->groceries)
            ->create(['year' => 2026, 'month' => 2, 'amount' => 250]);

        // No row supplies February, so this is a month outside the file's range.
        // Nothing moved, so there is nothing here for the user to answer.
        $token = $this->uploadCsv(self::HEADER."Groceries,100,,,,,,,,,,,\n");

        $this->post('/tracking/2026/import/preview', ['token' => $token])
            ->assertOk()
            ->assertDontSee('1 kept')
            ->assertDontSee('zero-toggle', false)
            ->assertSee('the worksheet keeps 250.00');
    }

    public function test_a_vacated_cell_the_user_ticks_is_zeroed_and_said_out_loud(): void
    {
        Category::factory()->for($this->user)->create(['name' => 'Rent', 'cash_flow' => CashFlow::Expense]);
        TrackingEntry::factory()->for($this->user)->for($this->groceries)
            ->create(['year' => 2026, 'month' => 2, 'amount' => 250]);

        $token = $this->uploadCsv(self::HEADER."Groceries,100,,,,,,,,,,,\nRent,900,900,,,,,,,,,,\n");

        $this->post('/tracking/2026/import', [
            'token' => $token,
            'rows' => [0 => ['import' => '1', 'zero' => ['2']], 1 => ['import' => '1']],
        ])->assertSessionHas(
            'status',
            'Imported 4 amounts into 2026. 1 amount your file moved elsewhere was set to $0.00.',
        );

        $entry = TrackingEntry::where(['category_id' => $this->groceries->id, 'month' => 2])->first();

        // A stored 0, not a deleted row: an empty cell is where the ledger ghost
        // re-offers the figure this was getting rid of.
        $this->assertSame('0.00', $entry->amount);
        $this->assertSame(TrackingSource::Import, $entry->source);
    }

    public function test_a_ticked_vacated_cell_survives_a_round_trip_through_apply_mappings(): void
    {
        Category::factory()->for($this->user)->create(['name' => 'Rent', 'cash_flow' => CashFlow::Expense]);
        TrackingEntry::factory()->for($this->user)->for($this->groceries)
            ->create(['year' => 2026, 'month' => 2, 'amount' => 250]);

        $token = $this->uploadCsv(self::HEADER."Groceries,100,,,,,,,,,,,\nRent,900,900,,,,,,,,,,\n");

        // Apply mappings and the sign banner both re-post the whole form back
        // here; a checkbox the server does not read comes back unchecked.
        $this->post('/tracking/2026/import/preview', [
            'token' => $token,
            'rows' => [0 => ['import' => '1', 'zero' => ['2']]],
        ])->assertOk()->assertSee('name="rows[0][zero][]" value="2" checked', false);
    }

    public function test_a_remembered_mapping_resolves_the_next_import_with_no_input(): void
    {
        $csv = self::HEADER."Grocery Stores,100,,,,,,,,,,,\n";
        $token = $this->uploadCsv($csv);

        $this->post('/tracking/2026/import', [
            'token' => $token,
            'mappings' => ['grocerystores' => $this->groceries->id],
            'rows' => [0 => ['import' => '1']],
        ])->assertRedirect('/tracking/2026');

        // The payoff: same file, same name, no mapping supplied this time.
        $second = $this->uploadCsv($csv);

        $this->post('/tracking/2026/import/preview', ['token' => $second])
            ->assertOk()
            ->assertDontSee('Names that need a category')
            ->assertSee('resolved from')
            ->assertSee('Grocery Stores');
    }

    public function test_a_just_this_once_mapping_is_not_remembered(): void
    {
        $csv = self::HEADER."Grocery Stores,100,,,,,,,,,,,\n";

        $this->post('/tracking/2026/import', [
            'token' => $this->uploadCsv($csv),
            'mappings' => ['grocerystores' => $this->groceries->id],
            'once' => ['grocerystores' => '1'],
            'rows' => [0 => ['import' => '1']],
        ])->assertRedirect('/tracking/2026');

        $this->assertSame(0, CategoryAlias::count());

        $this->post('/tracking/2026/import/preview', ['token' => $this->uploadCsv($csv)])
            ->assertOk()
            ->assertSee('Names that need a category');
    }

    public function test_a_foreign_category_cannot_be_mapped_to(): void
    {
        $foreign = Category::factory()->for(User::factory()->create())->create(['name' => 'Theirs']);
        $token = $this->uploadCsv(self::HEADER."Grocery Stores,100,,,,,,,,,,,\n");

        $this->post('/tracking/2026/import', [
            'token' => $token,
            'mappings' => ['grocerystores' => $foreign->id],
            'rows' => [0 => ['import' => '1']],
        ])->assertSessionHasErrors('mappings.grocerystores');

        $this->assertSame(0, TrackingEntry::count());
    }

    public function test_import_mappings_settings_tab_shows_an_empty_state_with_no_aliases(): void
    {
        $this->get('/settings/import-mappings')->assertOk()
            ->assertSee('No remembered mappings yet')
            ->assertDontSee('<th scope="col">Source</th>', escape: false);
    }

    public function test_a_remembered_name_can_be_forgotten_from_the_import_mappings_settings_tab(): void
    {
        $alias = CategoryAlias::remember('Grocery Stores', $this->groceries->id, $this->user->id);

        $this->get('/settings/import-mappings')->assertOk()
            ->assertSee('Grocery Stores');

        $this->delete('/category-aliases/'.$alias->id)->assertRedirect('/settings/import-mappings');

        $this->assertSame(0, CategoryAlias::count());
    }

    public function test_another_users_alias_cannot_be_deleted(): void
    {
        $other = User::factory()->create();
        $theirCategory = Category::factory()->for($other)->create(['name' => 'Theirs']);
        $alias = CategoryAlias::remember('Whatever', $theirCategory->id, $other->id);

        $this->delete('/category-aliases/'.$alias->id)->assertNotFound();

        $this->assertSame(1, CategoryAlias::count());
    }

    public function test_another_users_token_cannot_be_previewed_or_committed(): void
    {
        $token = $this->uploadCsv(self::HEADER."Groceries,100,,,,,,,,,,,\n");

        $this->signIn(User::factory()->create());

        $this->post('/tracking/2026/import/preview', ['token' => $token])->assertNotFound();
        $this->post('/tracking/2026/import', ['token' => $token])->assertNotFound();
    }

    public function test_ledger_and_tracking_uploads_do_not_share_a_bucket(): void
    {
        $this->uploadCsv(self::HEADER."Groceries,100,,,,,,,,,,,\n");

        $this->assertSame([], Storage::files('imports/'.$this->user->id));
    }

    public function test_upload_requires_a_csv_file(): void
    {
        $this->post('/tracking/2026/import/preview', [
            'file' => UploadedFile::fake()->create('statement.pdf', 10, 'application/pdf'),
        ])->assertSessionHasErrors('file');
    }

    public function test_routes_clamp_an_out_of_range_year_to_the_current_one(): void
    {
        $current = now()->year;

        $this->get('/tracking/1200/export')->assertOk()
            ->assertDownload("finuoso-tracking-{$current}.csv");
        $this->get('/tracking/1200/import')->assertOk()
            ->assertSee("Import Tracking — {$current}");
    }
}
