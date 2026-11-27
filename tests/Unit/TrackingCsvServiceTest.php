<?php

namespace Tests\Unit;

use App\Enums\CashFlow;
use App\Enums\TrackingSource;
use App\Models\Category;
use App\Models\CategoryAlias;
use App\Models\TrackingEntry;
use App\Models\User;
use App\Services\TrackingCsvService;
use App\Support\CategoryMatcher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TrackingCsvServiceTest extends TestCase
{
    use RefreshDatabase;

    private const HEADER = "Category,Jan,Feb,Mar,Apr,May,Jun,Jul,Aug,Sep,Oct,Nov,Dec\n";

    private User $user;

    private TrackingCsvService $service;

    /** @var list<string> */
    private array $tempFiles = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = $this->signIn();
        $this->service = new TrackingCsvService;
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
        $path = tempnam(sys_get_temp_dir(), 'finuoso-tracking-');
        file_put_contents($path, $content);
        $this->tempFiles[] = $path;

        return $path;
    }

    private function category(string $name, CashFlow $flow = CashFlow::Expense): Category
    {
        return Category::factory()->for($this->user)->create(['name' => $name, 'cash_flow' => $flow]);
    }

    private function entry(Category $category, int $month, float $amount, int $year = 2026): TrackingEntry
    {
        return TrackingEntry::factory()->for($this->user)->for($category)->create([
            'year' => $year, 'month' => $month, 'amount' => $amount,
        ]);
    }

    /** All twelve month cells of the named row. */
    private function monthsOf(array $preview, string $name): array
    {
        $row = collect($preview['rows'])->firstWhere('category_name', $name);

        return array_map(fn ($cell) => $cell['state'], $row['months']);
    }

    public function test_export_writes_section_rows_and_leaves_untracked_months_blank(): void
    {
        $salary = $this->category('Salary', CashFlow::Income);
        $groceries = $this->category('Groceries');
        $this->entry($salary, 1, 4200);
        $this->entry($groceries, 3, 412.55);

        $export = $this->service->export(2026);

        $this->assertSame(['Category', 'Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'], $export['header']);
        $this->assertSame([
            ['Cash In', '', '', '', '', '', '', '', '', '', '', '', ''],
            ['Salary', '4200.00', '', '', '', '', '', '', '', '', '', '', ''],
            ['Cash Out', '', '', '', '', '', '', '', '', '', '', '', ''],
            ['Groceries', '', '', '412.55', '', '', '', '', '', '', '', '', ''],
        ], $export['rows']);
    }

    public function test_export_omits_sections_with_no_categories(): void
    {
        $this->category('Groceries');

        $rows = $this->service->export(2026)['rows'];

        $this->assertSame(['Cash Out', 'Groceries'], array_column($rows, 0));
    }

    public function test_preview_skips_rows_whose_months_are_all_blank(): void
    {
        $this->category('Groceries');
        $path = $this->csvFile(self::HEADER."Cash Out,,,,,,,,,,,,\nGroceries,,,,,,,,,,,,\n");

        $this->assertSame([], $this->service->preview(2026, $path)['rows']);
    }

    public function test_preview_classifies_new_changed_unchanged_and_blank_cells(): void
    {
        $groceries = $this->category('Groceries');
        $this->entry($groceries, 1, 400);
        $this->entry($groceries, 2, 250);

        $preview = $this->service->preview(2026, $this->csvFile(self::HEADER."Groceries,400.00,,380,,,,,,,,,\n"));

        $states = $this->monthsOf($preview, 'Groceries');
        $this->assertSame('unchanged', $states[1]);
        // Blank in the file over a stored 250: kept, not skipped. Not notable,
        // though — the file supplies no February on any row, so this is simply
        // outside its range rather than a month it passed over.
        $this->assertSame('kept', $states[2]);
        $this->assertSame('250.00', $preview['rows'][0]['months'][2]['current']);
        $this->assertFalse($preview['rows'][0]['months'][2]['notable']);
        $this->assertSame('new', $states[3]);
        $this->assertSame(
            ['new' => 1, 'changed' => 0, 'unchanged' => 1, 'errors' => 0, 'summed' => 0, 'kept' => 0],
            $preview['totals'],
        );
    }

    public function test_preview_marks_a_differing_cell_as_changed_and_reports_the_current_value(): void
    {
        $groceries = $this->category('Groceries');
        $this->entry($groceries, 1, 400);

        $preview = $this->service->preview(2026, $this->csvFile(self::HEADER."Groceries,375.10,,,,,,,,,,,\n"));
        $cell = $preview['rows'][0]['months'][1];

        $this->assertSame('changed', $cell['state']);
        $this->assertSame('400.00', $cell['current']);
        $this->assertSame(375.10, $cell['value']);
    }

    public function test_preview_matches_categories_case_insensitively(): void
    {
        $this->category('Groceries');

        $preview = $this->service->preview(2026, $this->csvFile(self::HEADER."  gRoCeRiEs ,100,,,,,,,,,,,\n"));

        $this->assertNull($preview['rows'][0]['error']);
        $this->assertNotNull($preview['rows'][0]['category_id']);
    }

    public function test_preview_flags_unknown_and_missing_category_names(): void
    {
        $this->category('Groceries');
        $path = $this->csvFile(self::HEADER."Nonexistent,100,,,,,,,,,,,\n,50,,,,,,,,,,,\nGroceries,10,,,,,,,,,,,\nGroceries,20,,,,,,,,,,,\n");

        $rows = $this->service->preview(2026, $path)['rows'];

        // Three rows out of four: the two Groceries lines are one destination
        // now, and their amounts add up rather than colliding.
        $this->assertSame(['No category named this', 'Missing category name', null], array_column($rows, 'error'));
        $this->assertSame(30.0, $rows[2]['months'][1]['value']);
    }

    public function test_preview_ignores_another_users_category(): void
    {
        Category::factory()->for(User::factory()->create())->create(['name' => 'Groceries']);

        $preview = $this->service->preview(2026, $this->csvFile(self::HEADER."Groceries,100,,,,,,,,,,,\n"));

        $this->assertSame('No category named this', $preview['rows'][0]['error']);
    }

    public function test_preview_flags_bad_cell_values(): void
    {
        $this->category('Groceries');
        $path = $this->csvFile(self::HEADER."Groceries,n/a,-9999999999,9999999999,0,,,,,,,,\n");

        $preview = $this->service->preview(2026, $path);
        $months = $preview['rows'][0]['months'];

        // The bound is symmetric — the same magnitude fails either way round.
        $this->assertSame(['Not a number', 'Too large', 'Too large'], [
            $months[1]['error'], $months[2]['error'], $months[3]['error'],
        ]);
        $this->assertSame('new', $months[4]['state'], 'an explicit 0 is a real value');
        $this->assertSame(0.0, $months[4]['value']);
        $this->assertSame(3, $preview['totals']['errors']);
    }

    public function test_negatives_are_kept_as_written_by_default(): void
    {
        $this->category('Groceries');
        $path = $this->csvFile(self::HEADER."Groceries,-40.00,(25.00),,,,,,,,,,\n");

        $months = $this->service->preview(2026, $path)['rows'][0]['months'];

        $this->assertSame([-40.0, -25.0], [$months[1]['value'], $months[2]['value']]);
        $this->assertSame(['new', 'new'], [$months[1]['state'], $months[2]['state']]);
    }

    public function test_the_flip_negates_cash_out_rows_when_income_flip_is_not_requested(): void
    {
        $this->category('Groceries', CashFlow::Expense);
        $this->category('Salary', CashFlow::Income);
        $path = $this->csvFile(
            self::HEADER
            ."Groceries,-40.00,(25.00),,,,,,,,,,\n"
            ."Salary,2500.00,-100.00,,,,,,,,,,\n"
        );

        $rows = $this->service->preview(2026, $path, flipSigns: true)['rows'];

        // A signed export puts the minus on money out, so those become amounts…
        $this->assertSame([40.0, 25.0], [$rows[0]['months'][1]['value'], $rows[0]['months'][2]['value']]);
        // …while income is left exactly as written, because $flipIncome was not
        // passed and defaults to false — it is not requested here, not
        // structurally excluded. The two flips are independent (see below).
        $this->assertSame([2500.0, -100.0], [$rows[1]['months'][1]['value'], $rows[1]['months'][2]['value']]);
    }

    public function test_the_flip_turns_a_positive_cash_out_cell_into_a_stored_credit(): void
    {
        $this->category('Groceries', CashFlow::Expense);
        $path = $this->csvFile(self::HEADER."Groceries,50.00,,,,,,,,,,,\n");

        $months = $this->service->preview(2026, $path, flipSigns: true)['rows'][0]['months'];

        // The case abs() could not express: inside a file that signs money out
        // as negative, a positive on an expense row is a refund.
        $this->assertSame(-50.0, $months[1]['value']);
    }

    public function test_the_income_flip_negates_income_rows_independently_of_cash_out(): void
    {
        $this->category('Groceries', CashFlow::Expense);
        $this->category('Salary', CashFlow::Income);
        $path = $this->csvFile(
            self::HEADER
            ."Groceries,-40.00,(25.00),,,,,,,,,,\n"
            ."Salary,-2500.00,-100.00,,,,,,,,,,\n"
        );

        // Income flipped, Cash Out not — the mirror image of the test above,
        // proving the two flips are genuinely independent controls.
        $rows = $this->service->preview(2026, $path, flipSigns: false, flipIncome: true)['rows'];

        $this->assertSame([-40.0, -25.0], [$rows[0]['months'][1]['value'], $rows[0]['months'][2]['value']]);
        $this->assertSame([2500.0, 100.0], [$rows[1]['months'][1]['value'], $rows[1]['months'][2]['value']]);
    }

    public function test_the_income_flip_turns_a_positive_income_cell_into_a_stored_clawback(): void
    {
        $this->category('Salary', CashFlow::Income);
        $path = $this->csvFile(self::HEADER."Salary,2500.00,,,,,,,,,,,\n");

        $months = $this->service->preview(2026, $path, flipSigns: false, flipIncome: true)['rows'][0]['months'];

        // Symmetric to the Cash Out case: inside a file that signs income the
        // other way, a cell running with the majority becomes a credit once
        // flipped — a clawback stored as negative, exactly as the credit rule
        // already requires for Cash Out.
        $this->assertSame(-2500.0, $months[1]['value']);
    }

    // --- The sign census: what the file says about its own convention. ---

    public function test_a_money_out_negative_file_flips_itself_when_asked_to_decide(): void
    {
        $this->category('Groceries', CashFlow::Expense);
        $path = $this->csvFile(self::HEADER."Groceries,-40.00,-25.00,-60.00,-30.00,,,,,,,,\n");

        $preview = $this->service->preview(2026, $path, flipSigns: null);

        $this->assertTrue($preview['flipSigns']);
        $this->assertSame(
            [40.0, 25.0, 60.0, 30.0],
            array_column(array_slice($preview['rows'][0]['months'], 0, 4, true), 'value'),
        );
    }

    public function test_an_explicit_no_flip_is_never_overridden_by_the_census(): void
    {
        $this->category('Groceries', CashFlow::Expense);
        $path = $this->csvFile(self::HEADER."Groceries,-40.00,-25.00,-60.00,-30.00,,,,,,,,\n");

        // The default is `false`, not `null`: only a caller that says so gets a
        // decision made for it, which is what keeps commit() writing the figures
        // its preview drew.
        $preview = $this->service->preview(2026, $path);

        $this->assertFalse($preview['flipSigns']);
        $this->assertSame(-40.0, $preview['rows'][0]['months'][1]['value']);
    }

    public function test_a_worksheet_signed_file_is_left_alone(): void
    {
        $this->category('Groceries', CashFlow::Expense);
        $path = $this->csvFile(self::HEADER."Groceries,40.00,25.00,60.00,30.00,,,,,,,,\n");

        $preview = $this->service->preview(2026, $path, flipSigns: null);

        $this->assertFalse($preview['flipSigns']);
        $this->assertTrue($preview['signCensus']->readsAsWorksheetSigned());
    }

    public function test_an_income_negative_file_flips_itself_when_asked_to_decide(): void
    {
        $this->category('Salary', CashFlow::Income);
        $path = $this->csvFile(self::HEADER."Salary,-2500.00,-2500.00,-2500.00,-2500.00,,,,,,,,\n");

        // The income mirror of test_a_money_out_negative_file_flips_itself…:
        // asking Cash In to decide for itself auto-flips it, same as Cash Out.
        $preview = $this->service->preview(2026, $path, flipSigns: false, flipIncome: null);

        $this->assertTrue($preview['flipIncome']);
        $this->assertSame(
            [2500.0, 2500.0, 2500.0, 2500.0],
            array_column(array_slice($preview['rows'][0]['months'], 0, 4, true), 'value'),
        );
    }

    public function test_an_income_worksheet_signed_file_is_left_alone(): void
    {
        $this->category('Salary', CashFlow::Income);
        $path = $this->csvFile(self::HEADER."Salary,2500.00,2500.00,2500.00,2500.00,,,,,,,,\n");

        $preview = $this->service->preview(2026, $path, flipSigns: false, flipIncome: null);

        $this->assertFalse($preview['flipIncome']);
        $this->assertTrue($preview['signCensus']->readsAsIncomeWorksheetSigned());
    }

    public function test_too_few_signed_cells_to_read_a_convention_flips_nothing(): void
    {
        $this->category('Groceries', CashFlow::Expense);
        // Three refunds in a short file is a real thing, not a convention.
        $path = $this->csvFile(self::HEADER."Groceries,-40.00,-25.00,-60.00,,,,,,,,,\n");

        $preview = $this->service->preview(2026, $path, flipSigns: null);

        $this->assertFalse($preview['flipSigns']);
        $this->assertFalse($preview['signCensus']->readsAsMoneyOutNegative());
        $this->assertFalse($preview['signCensus']->readsAsWorksheetSigned());
    }

    public function test_an_even_split_says_nothing_either_way(): void
    {
        $this->category('Groceries', CashFlow::Expense);
        $path = $this->csvFile(self::HEADER."Groceries,-40.00,-25.00,60.00,30.00,,,,,,,,\n");

        $census = $this->service->preview(2026, $path, flipSigns: null)['signCensus'];

        // Both verdicts are strict majorities, so a file that divides evenly has
        // stated no convention and the page stays quiet.
        $this->assertFalse($census->readsAsMoneyOutNegative());
        $this->assertFalse($census->readsAsWorksheetSigned());
    }

    public function test_zeros_are_not_counted_as_signs(): void
    {
        $this->category('Groceries', CashFlow::Expense);
        $path = $this->csvFile(self::HEADER."Groceries,-40.00,-25.00,-60.00,-30.00,0,0,0,0,0,0,0,0\n");

        $preview = $this->service->preview(2026, $path, flipSigns: null);

        // Counting the eight zeros would make the four negatives a minority and
        // this file would import as a year of refunds.
        $this->assertSame(4, $preview['signCensus']->outflowSigned);
        $this->assertTrue($preview['flipSigns']);
    }

    public function test_transfer_rows_are_counted_with_cash_out(): void
    {
        $this->category('To Savings', CashFlow::Transfer);
        $path = $this->csvFile(self::HEADER."To Savings,-40.00,-25.00,-60.00,-30.00,,,,,,,,\n");

        $preview = $this->service->preview(2026, $path, flipSigns: null);

        // The flip acts on Transfer, so the census has to judge on it too.
        $this->assertTrue($preview['flipSigns']);
        $this->assertSame(40.0, $preview['rows'][0]['months'][1]['value']);
    }

    public function test_income_signs_are_tallied_and_verdicted_independently_of_outflow(): void
    {
        $this->category('Groceries', CashFlow::Expense);
        $this->category('Salary', CashFlow::Income);
        $path = $this->csvFile(
            self::HEADER
            ."Groceries,-40.00,-25.00,-60.00,-30.00,,,,,,,,\n"
            ."Salary,-100.00,-200.00,-300.00,-400.00,,,,,,,,\n"
        );

        // Only the outflow flip is asked to decide here — flipIncome keeps its
        // default of `false`, so Income is not flipped even though its own
        // verdict (below) says it could be. The two are asked separately.
        $preview = $this->service->preview(2026, $path, flipSigns: null);
        $census = $preview['signCensus'];

        $this->assertSame([4, 4], [$census->outflowSigned, $census->outflowNegative]);
        $this->assertSame([4, 4], [$census->incomeSigned, $census->incomeNegative]);
        $this->assertTrue($preview['flipSigns']);
        $this->assertSame(40.0, $preview['rows'][0]['months'][1]['value']);
        $this->assertSame(-100.0, $preview['rows'][1]['months'][1]['value']);
        // Both sections are decisively inverted here, so the independent
        // Income verdict is also true, regardless of what the outflow one says.
        $this->assertTrue($census->readsAsIncomeNegative());
    }

    public function test_an_inverted_income_section_is_flagged_even_when_cash_out_is_fine(): void
    {
        $this->category('Groceries', CashFlow::Expense);
        $this->category('Salary', CashFlow::Income);
        $path = $this->csvFile(
            self::HEADER
            ."Groceries,40.00,25.00,60.00,30.00,,,,,,,,\n"
            ."Salary,-2500.00,-2500.00,-2500.00,-2500.00,,,,,,,,\n"
        );

        // flipIncome is left at its `false` default, so this shows the census's
        // own verdict without triggering the flip it would drive if asked to
        // decide — see test_an_income_negative_file_flips_itself_when_asked_to_decide.
        $preview = $this->service->preview(2026, $path, flipSigns: null);
        $census = $preview['signCensus'];

        // Cash Out reads as worksheet-signed (nothing to flip); Income alone is
        // decisively inverted, and gets its own signal independent of it.
        $this->assertFalse($preview['flipSigns']);
        $this->assertTrue($census->readsAsWorksheetSigned());
        $this->assertTrue($census->readsAsIncomeNegative());
        $this->assertSame(-2500.0, $preview['rows'][1]['months'][1]['value']);
    }

    public function test_income_read_needs_its_own_strict_majority_and_floor(): void
    {
        $this->category('Salary', CashFlow::Income);

        // Below MIN_SAMPLE: three negatives says nothing.
        $sparse = $this->csvFile(self::HEADER."Salary,-100.00,-100.00,-100.00,,,,,,,,,\n");
        $this->assertFalse(
            $this->service->preview(2026, $sparse, flipSigns: null)['signCensus']->readsAsIncomeNegative()
        );

        // Exactly half and half: strict majority answers neither.
        $even = $this->csvFile(self::HEADER."Salary,-100.00,-100.00,100.00,100.00,,,,,,,,\n");
        $this->assertFalse(
            $this->service->preview(2026, $even, flipSigns: null)['signCensus']->readsAsIncomeNegative()
        );

        // Majority positive: the file's Income section is fine.
        $positive = $this->csvFile(self::HEADER."Salary,100.00,100.00,100.00,-100.00,,,,,,,,\n");
        $this->assertFalse(
            $this->service->preview(2026, $positive, flipSigns: null)['signCensus']->readsAsIncomeNegative()
        );
    }

    public function test_an_unresolved_row_is_not_counted(): void
    {
        $this->category('Groceries', CashFlow::Expense);
        $path = $this->csvFile(
            self::HEADER
            ."Groceries,-40.00,-25.00,-60.00,,,,,,,,,\n"
            // No category of this name, so no cash flow to judge its signs by.
            ."Nothing Named This,-10.00,-20.00,-30.00,-40.00,,,,,,,,\n"
        );

        $preview = $this->service->preview(2026, $path, flipSigns: null);

        $this->assertSame(3, $preview['signCensus']->outflowSigned);
        $this->assertFalse($preview['flipSigns']);
    }

    public function test_an_export_reimports_unchanged(): void
    {
        $groceries = $this->category('Groceries');
        $this->entry($groceries, 1, 415);
        $this->entry($groceries, 2, -60);
        $this->entry($groceries, 3, 0);

        $export = $this->service->export(2026);
        $csv = implode(',', $export['header'])."\n";
        foreach ($export['rows'] as $row) {
            $csv .= implode(',', $row)."\n";
        }

        $preview = $this->service->preview(2026, $this->csvFile($csv));

        $this->assertSame(0, $preview['totals']['new']);
        $this->assertSame(0, $preview['totals']['changed']);
        $this->assertSame(0, $preview['totals']['errors']);
        $this->assertSame(
            0,
            $this->service->commit(2026, $this->csvFile($csv), false, false, [0 => ['import' => 1]])['written'],
            'a round trip through export writes nothing back',
        );
    }

    public function test_preview_reports_a_header_that_is_not_the_month_columns(): void
    {
        $this->category('Groceries');

        $this->assertNull($this->service->preview(2026, $this->csvFile(self::HEADER))['headerError']);
        $this->assertNotNull(
            $this->service->preview(2026, $this->csvFile("Category,January,March\nGroceries,1,,\n"))['headerError'],
        );
    }

    public function test_commit_writes_only_approved_rows_and_leaves_blank_months_alone(): void
    {
        $groceries = $this->category('Groceries');
        $dining = $this->category('Dining Out');
        $this->entry($groceries, 1, 400);
        $this->entry($groceries, 2, 250);
        $this->entry($dining, 1, 90);

        $path = $this->csvFile(self::HEADER."Groceries,415,,380,,,,,,,,,\nDining Out,120,,,,,,,,,,,\n");

        ['written' => $written] = $this->service->commit(2026, $path, false, false, [0 => ['import' => '1']]);

        $this->assertSame(2, $written);
        $this->assertSame('415.00', TrackingEntry::where(['category_id' => $groceries->id, 'month' => 1])->value('amount'));
        $this->assertSame('250.00', TrackingEntry::where(['category_id' => $groceries->id, 'month' => 2])->value('amount'), 'a blank cell leaves the stored amount alone');
        $this->assertSame('380.00', TrackingEntry::where(['category_id' => $groceries->id, 'month' => 3])->value('amount'));
        $this->assertSame('90.00', TrackingEntry::where(['category_id' => $dining->id, 'month' => 1])->value('amount'), 'an unchecked row is not imported');
    }

    public function test_commit_stores_an_explicit_zero_and_skips_unchanged_cells(): void
    {
        $groceries = $this->category('Groceries');
        $this->entry($groceries, 1, 400);

        $path = $this->csvFile(self::HEADER."Groceries,400.00,0,,,,,,,,,,\n");
        ['written' => $written] = $this->service->commit(2026, $path, false, false, [0 => ['import' => '1']]);

        $this->assertSame(1, $written, 'the unchanged January cell costs no write');
        $this->assertSame('0.00', TrackingEntry::where(['category_id' => $groceries->id, 'month' => 2])->value('amount'));
    }

    public function test_commit_never_writes_an_errored_row(): void
    {
        $this->category('Groceries');
        $path = $this->csvFile(self::HEADER."Nonexistent,100,,,,,,,,,,,\n");

        $this->assertSame(0, $this->service->commit(2026, $path, false, false, [0 => ['import' => '1']])['written']);
        $this->assertSame(0, TrackingEntry::count());
    }

    /** @return array<string, array{category_id:int, remember:bool}> */
    private function mapping(string $name, Category $category, bool $remember = true): array
    {
        return [CategoryMatcher::normalize($name) => ['category_id' => $category->id, 'remember' => $remember]];
    }

    public function test_preview_resolves_a_name_differing_only_in_punctuation(): void
    {
        $this->category('Dining Out');
        $path = $this->csvFile(self::HEADER."Dining-Out,100,,,,,,,,,,,\n");

        $row = $this->service->preview(2026, $path)['rows'][0];

        $this->assertNull($row['error']);
        $this->assertSame('normalized', $row['resolved_by']);
    }

    /** See CsvImportServiceTest: the formula guard runs before the cut to the column. */
    public function test_a_guarded_category_name_still_fits_its_column(): void
    {
        $path = $this->csvFile(self::HEADER.'='.str_repeat('C', 150).",100,,,,,,,,,,,\n");

        $name = $this->service->preview(2026, $path)['rows'][0]['category_name'];

        $this->assertSame(100, mb_strlen($name));
        $this->assertStringStartsWith("'=", $name);
    }

    public function test_preview_resolves_a_name_through_a_stored_alias(): void
    {
        $dining = $this->category('Dining Out');
        CategoryAlias::remember('Dining/Restaurants', $dining->id, $this->user->id);
        $path = $this->csvFile(self::HEADER."Dining/Restaurants,100,,,,,,,,,,,\n");

        $row = $this->service->preview(2026, $path)['rows'][0];

        $this->assertNull($row['error']);
        $this->assertSame('alias', $row['resolved_by']);
        $this->assertSame($dining->id, $row['category_id']);
    }

    public function test_preview_suggests_a_close_name_without_resolving_it(): void
    {
        $groceries = $this->category('Groceries');
        $path = $this->csvFile(self::HEADER."Grocery,100,,,,,,,,,,,\n");

        $row = $this->service->preview(2026, $path)['rows'][0];

        $this->assertSame('No category named this', $row['error'], 'a suggestion is not a match');
        $this->assertNull($row['category_id']);
        $this->assertSame($groceries->id, $row['suggested_id']);
    }

    public function test_preview_offers_no_suggestion_once_a_name_resolves(): void
    {
        $this->category('Groceries');
        $path = $this->csvFile(self::HEADER."Groceries,100,,,,,,,,,,,\n");

        $this->assertNull($this->service->preview(2026, $path)['rows'][0]['suggested_id']);
    }

    public function test_a_mapping_resolves_the_row_and_compares_against_the_mapped_category(): void
    {
        $groceries = $this->category('Groceries');
        $this->entry($groceries, 1, 400);
        $this->entry($groceries, 2, 250);
        $path = $this->csvFile(self::HEADER."Grocery,400.00,300,,,,,,,,,,\n");

        $preview = $this->service->preview(2026, $path, false, false, $this->mapping('Grocery', $groceries));
        $row = $preview['rows'][0];

        $this->assertNull($row['error']);
        $this->assertSame('mapping', $row['resolved_by']);
        // The load-bearing part: a mapped row must be compared against what the
        // mapped category already holds, not reported as all-new.
        $this->assertSame('unchanged', $row['months'][1]['state']);
        $this->assertSame('changed', $row['months'][2]['state']);
        $this->assertSame('250.00', $row['months'][2]['current']);
        $this->assertSame(
            ['new' => 0, 'changed' => 1, 'unchanged' => 1, 'errors' => 0, 'summed' => 0, 'kept' => 0],
            $preview['totals'],
        );
    }

    public function test_a_mapping_outranks_a_stored_alias(): void
    {
        $dining = $this->category('Dining Out');
        $takeout = $this->category('Takeout');
        CategoryAlias::remember('Restaurants', $dining->id, $this->user->id);
        $path = $this->csvFile(self::HEADER."Restaurants,100,,,,,,,,,,,\n");

        $row = $this->service->preview(2026, $path, false, false, $this->mapping('Restaurants', $takeout))['rows'][0];

        $this->assertSame($takeout->id, $row['category_id']);
        $this->assertSame('mapping', $row['resolved_by']);
    }

    public function test_two_names_mapped_to_one_category_are_summed_into_one_row(): void
    {
        $fuel = $this->category('Fuel');
        $path = $this->csvFile(self::HEADER."Gas,100,,,,,,,,,,,\nPetrol,200,,,,,,,,,,,\n");

        $mappings = $this->mapping('Gas', $fuel) + $this->mapping('Petrol', $fuel);
        $preview = $this->service->preview(2026, $path, false, false, $mappings);

        $this->assertCount(1, $preview['rows']);
        $row = $preview['rows'][0];

        $this->assertNull($row['error']);
        $this->assertSame($fuel->id, $row['category_id']);
        $this->assertSame(300.0, $row['months'][1]['value']);
        $this->assertSame(['Gas', 'Petrol'], array_column($row['sources'], 'name'));
        // Two names the user chose to point at one category: expected, so this
        // is the quiet variant of the mark.
        $this->assertFalse($row['duplicate_names']);
        $this->assertSame(1, $preview['totals']['summed']);
    }

    public function test_the_same_name_twice_is_summed_and_marked_as_a_repeat(): void
    {
        $this->category('Groceries');
        $path = $this->csvFile(self::HEADER."Groceries,100,,,,,,,,,,,\ngroceries,25,,,,,,,,,,,\n");

        $row = $this->service->preview(2026, $path)['rows'][0];

        $this->assertSame(125.0, $row['months'][1]['value']);
        // Nothing the user asked for — a repeated line, or an export writing a
        // subtotal above its own detail rows. Case differs; the match key does not.
        $this->assertTrue($row['duplicate_names']);
    }

    public function test_a_summed_row_keeps_the_first_rows_index_as_its_decision_key(): void
    {
        $fuel = $this->category('Fuel');
        $path = $this->csvFile(self::HEADER."Gas,100,,,,,,,,,,,\nPetrol,200,,,,,,,,,,,\n");

        $mappings = $this->mapping('Gas', $fuel) + $this->mapping('Petrol', $fuel);
        $row = $this->service->preview(2026, $path, false, false, $mappings)['rows'][0];

        $this->assertSame($row['sources'][0]['row'], $row['row']);
    }

    public function test_summing_takes_a_value_from_whichever_row_supplied_it(): void
    {
        $food = $this->category('Food');
        $path = $this->csvFile(self::HEADER."Groceries,100,200,,,,,,,,,,\nCoffee,20,,,,,,,,,,,\n");

        $mappings = $this->mapping('Groceries', $food) + $this->mapping('Coffee', $food);
        $months = $this->service->preview(2026, $path, false, false, $mappings)['rows'][0]['months'];

        $this->assertSame(120.0, $months[1]['value']);
        // Blank in Coffee, supplied by Groceries: a blank contributes nothing
        // rather than voiding the month.
        $this->assertSame(200.0, $months[2]['value']);
    }

    public function test_a_month_blank_in_every_summed_row_is_still_left_alone(): void
    {
        $food = $this->category('Food');
        $this->entry($food, 3, 999);
        $csv = self::HEADER."Groceries,100,,,,,,,,,,,\nCoffee,20,,,,,,,,,,,\n";

        $mappings = $this->mapping('Groceries', $food) + $this->mapping('Coffee', $food);
        $preview = $this->service->preview(2026, $this->csvFile($csv), false, false, $mappings);
        $row = $preview['rows'][0];

        // The merge semantics survive summing: no contributing row supplied
        // March, so March is not written.
        $this->assertSame('kept', $row['months'][3]['state']);

        ['written' => $written] = $this->service->commit(2026, $this->csvFile($csv), false, false, [$row['row'] => ['import' => 1]], $mappings);

        $this->assertSame(1, $written);
        $this->assertSame('999.00', TrackingEntry::where('month', 3)->first()->amount);
    }

    public function test_an_unreadable_cell_in_one_row_never_becomes_a_partial_sum(): void
    {
        $food = $this->category('Food');
        $path = $this->csvFile(self::HEADER."Groceries,100,,,,,,,,,,,\nCoffee,abc,,,,,,,,,,,\n");

        $mappings = $this->mapping('Groceries', $food) + $this->mapping('Coffee', $food);
        $cell = $this->service->preview(2026, $path, false, false, $mappings)['rows'][0]['months'][1];

        $this->assertSame('error', $cell['state']);
        $this->assertSame('Not a number', $cell['error']);
        $this->assertNull($cell['value']);
    }

    public function test_two_in_bounds_rows_summing_past_the_ceiling_are_rejected(): void
    {
        $food = $this->category('Food');
        $path = $this->csvFile(self::HEADER."Groceries,999999999,,,,,,,,,,,\nCoffee,1,,,,,,,,,,,\n");

        $mappings = $this->mapping('Groceries', $food) + $this->mapping('Coffee', $food);
        $cell = $this->service->preview(2026, $path, false, false, $mappings)['rows'][0]['months'][1];

        $this->assertSame('Too large', $cell['error']);
    }

    public function test_flipping_signs_negates_a_summed_expense_and_leaves_income_alone(): void
    {
        $food = $this->category('Food', CashFlow::Expense);
        $pay = $this->category('Salary', CashFlow::Income);
        $path = $this->csvFile(self::HEADER."Groceries,100,,,,,,,,,,,\nCoffee,20,,,,,,,,,,,\nSalary,5000,,,,,,,,,,,\n");

        $mappings = $this->mapping('Groceries', $food) + $this->mapping('Coffee', $food);
        $rows = $this->service->preview(2026, $path, true, false, $mappings)['rows'];

        $this->assertSame(-120.0, $rows[0]['months'][1]['value']);
        // The parts are flipped too, so what the preview prints adds up.
        $this->assertSame([-100.0, -20.0], array_map(fn ($s) => $s['months'][1]['value'], $rows[0]['sources']));
        $this->assertSame($pay->id, $rows[1]['category_id']);
        $this->assertSame(5000.0, $rows[1]['months'][1]['value']);
    }

    public function test_commit_writes_one_entry_holding_the_sum(): void
    {
        $food = $this->category('Food');
        $csv = self::HEADER."Groceries,100,,,,,,,,,,,\nRestaurants,30,,,,,,,,,,,\nCoffee,20,,,,,,,,,,,\n";

        $mappings = $this->mapping('Groceries', $food)
            + $this->mapping('Restaurants', $food)
            + $this->mapping('Coffee', $food);

        $row = $this->service->preview(2026, $this->csvFile($csv), false, false, $mappings)['rows'][0]['row'];
        ['written' => $written] = $this->service->commit(2026, $this->csvFile($csv), false, false, [$row => ['import' => 1]], $mappings);

        $this->assertSame(1, $written);
        $this->assertSame(1, TrackingEntry::count());
        $this->assertSame('150.00', TrackingEntry::first()->amount);
    }

    public function test_commit_remembers_an_alias_for_every_name_that_fed_the_sum(): void
    {
        $food = $this->category('Food');
        $csv = self::HEADER."Groceries,100,,,,,,,,,,,\nCoffee,20,,,,,,,,,,,\n";

        $mappings = $this->mapping('Groceries', $food) + $this->mapping('Coffee', $food);
        $row = $this->service->preview(2026, $this->csvFile($csv), false, false, $mappings)['rows'][0]['row'];
        $this->service->commit(2026, $this->csvFile($csv), false, false, [$row => ['import' => 1]], $mappings);

        // Remembering only the first would leave the rest to be re-answered on
        // the next import of the same file.
        $this->assertSame(['Coffee', 'Groceries'], CategoryAlias::pluck('alias')->sort()->values()->all());
    }

    public function test_a_blank_over_a_stored_value_is_notable_when_the_file_fills_that_month_elsewhere(): void
    {
        $groceries = $this->category('Groceries');
        $rent = $this->category('Rent');
        $this->entry($groceries, 2, 250);

        // The file supplies February on the Rent row, so the blank February on
        // Groceries is a month it passed over rather than one outside its range
        // — the shape an amount moved between rows leaves behind.
        $path = $this->csvFile(self::HEADER."Groceries,100,,,,,,,,,,,\nRent,900,900,,,,,,,,,,\n");
        $preview = $this->service->preview(2026, $path);

        $cell = $preview['rows'][0]['months'][2];
        $this->assertSame('kept', $cell['state']);
        $this->assertSame('250.00', $cell['current']);
        $this->assertTrue($cell['notable']);
        $this->assertSame(1, $preview['totals']['kept']);
    }

    public function test_a_kept_cell_is_never_written(): void
    {
        $groceries = $this->category('Groceries');
        $this->entry($groceries, 2, 250);
        $csv = self::HEADER."Groceries,100,,,,,,,,,,,\n";

        $row = $this->service->preview(2026, $this->csvFile($csv))['rows'][0]['row'];
        $this->service->commit(2026, $this->csvFile($csv), false, false, [$row => ['import' => 1]]);

        $this->assertSame('250.00', TrackingEntry::where('month', 2)->first()->amount);
    }

    public function test_a_vacated_cell_is_written_as_zero_when_the_user_asks(): void
    {
        $groceries = $this->category('Groceries');
        $rent = $this->category('Rent');
        $this->entry($groceries, 2, 250);

        // February moved off Groceries and onto Rent, which is what leaves the
        // stored 250 behind to be counted a second time.
        $csv = self::HEADER."Groceries,100,,,,,,,,,,,\nRent,900,900,,,,,,,,,,\n";
        $rows = $this->service->preview(2026, $this->csvFile($csv))['rows'];

        $result = $this->service->commit(2026, $this->csvFile($csv), false, false, [
            $rows[0]['row'] => ['import' => 1, 'zero' => ['2']],
            $rows[1]['row'] => ['import' => 1],
        ]);

        $entry = TrackingEntry::where(['category_id' => $groceries->id, 'month' => 2])->first();

        // A firm 0 rather than a deleted row: an empty cell is where the ledger
        // ghost re-offers the figure this is trying to get rid of.
        $this->assertSame('0.00', $entry->amount);
        $this->assertSame(TrackingSource::Import, $entry->source);
        $this->assertSame(['written' => 4, 'zeroed' => 1], $result);
        $this->assertSame('900.00', TrackingEntry::where(['category_id' => $rent->id, 'month' => 2])->value('amount'));
    }

    public function test_a_kept_cell_the_file_fills_in_nowhere_else_is_never_zeroed(): void
    {
        $groceries = $this->category('Groceries');
        $this->entry($groceries, 2, 250);

        // No row supplies February, so this is a month outside the file's range
        // rather than an amount that moved. Posting it anyway must do nothing —
        // the states are re-derived here, and that re-check is the only guard.
        $csv = self::HEADER."Groceries,100,,,,,,,,,,,\n";
        $row = $this->service->preview(2026, $this->csvFile($csv))['rows'][0]['row'];

        $result = $this->service->commit(2026, $this->csvFile($csv), false, false, [
            $row => ['import' => 1, 'zero' => [2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12]],
        ]);

        $this->assertSame('250.00', TrackingEntry::where('month', 2)->first()->amount);
        $this->assertSame(['written' => 1, 'zeroed' => 0], $result);
        $this->assertSame(2, TrackingEntry::count(), 'a file carrying one month cannot zero the other eleven');
    }

    public function test_a_vacated_cell_is_left_alone_when_its_row_is_not_imported(): void
    {
        $groceries = $this->category('Groceries');
        $this->category('Rent');
        $this->entry($groceries, 2, 250);

        $csv = self::HEADER."Groceries,100,,,,,,,,,,,\nRent,900,900,,,,,,,,,,\n";
        $row = $this->service->preview(2026, $this->csvFile($csv))['rows'][0]['row'];

        $result = $this->service->commit(2026, $this->csvFile($csv), false, false, [
            $row => ['zero' => [2]],
        ]);

        $this->assertSame('250.00', TrackingEntry::where('month', 2)->first()->amount);
        $this->assertSame(['written' => 0, 'zeroed' => 0], $result);
    }

    public function test_commit_remembers_a_mapping_as_an_alias(): void
    {
        $groceries = $this->category('Groceries');
        $path = $this->csvFile(self::HEADER."Grocery Stores,100,,,,,,,,,,,\n");

        ['written' => $written] = $this->service->commit(2026, $path, false, false, [0 => ['import' => '1']], $this->mapping('Grocery Stores', $groceries));

        $this->assertSame(1, $written);
        $this->assertDatabaseHas('category_aliases', [
            'user_id' => $this->user->id,
            'category_id' => $groceries->id,
            'alias' => 'Grocery Stores',
            'alias_key' => 'grocerystores',
        ]);

        // The payoff: the same file now needs no mapping at all.
        $row = $this->service->preview(2026, $path)['rows'][0];
        $this->assertNull($row['error']);
        $this->assertSame('alias', $row['resolved_by']);
    }

    public function test_commit_does_not_remember_a_just_this_once_mapping(): void
    {
        $groceries = $this->category('Groceries');
        $path = $this->csvFile(self::HEADER."Grocery Stores,100,,,,,,,,,,,\n");

        $this->service->commit(2026, $path, false, false, [0 => ['import' => '1']], $this->mapping('Grocery Stores', $groceries, remember: false));

        $this->assertSame(0, CategoryAlias::count());
        $this->assertSame('100.00', TrackingEntry::first()->amount, 'the amount still imports');
    }

    public function test_commit_does_not_remember_an_alias_that_would_be_redundant(): void
    {
        // What happens when a category is created inline *from* the unmatched
        // name: the name now matches outright, so an alias adds nothing.
        $widgets = $this->category('Widgets');
        $path = $this->csvFile(self::HEADER."Widgets,100,,,,,,,,,,,\n");

        $this->service->commit(2026, $path, false, false, [0 => ['import' => '1']], $this->mapping('Widgets', $widgets));

        $this->assertSame(0, CategoryAlias::count());
        $this->assertSame('100.00', TrackingEntry::first()->amount);
    }

    public function test_commit_does_not_remember_a_mapping_for_a_row_that_was_not_imported(): void
    {
        $groceries = $this->category('Groceries');
        $path = $this->csvFile(self::HEADER."Grocery Stores,100,,,,,,,,,,,\n");

        $this->service->commit(2026, $path, false, false, [], $this->mapping('Grocery Stores', $groceries));

        $this->assertSame(0, CategoryAlias::count());
        $this->assertSame(0, TrackingEntry::count());
    }

    public function test_export_round_trips_through_import_unchanged(): void
    {
        $salary = $this->category('Salary', CashFlow::Income);
        $groceries = $this->category('Groceries');
        $this->entry($salary, 1, 4200);
        $this->entry($groceries, 3, 412.55);

        $export = $this->service->export(2026);
        $csv = implode(',', $export['header'])."\n";
        foreach ($export['rows'] as $row) {
            $csv .= implode(',', $row)."\n";
        }

        $preview = $this->service->preview(2026, $this->csvFile($csv));

        $this->assertNull($preview['headerError']);
        $this->assertSame(
            ['new' => 0, 'changed' => 0, 'unchanged' => 2, 'errors' => 0, 'summed' => 0, 'kept' => 0],
            $preview['totals'],
        );
    }
}
