<?php

namespace Tests\Feature;

use App\Enums\CashFlow;
use App\Models\Account;
use App\Models\Category;
use App\Models\User;
use App\Models\UserSetting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * The shared <x-category-options> list: a <select> cannot nest optgroups, so the
 * cash-flow section and the category group share one label.
 */
class CategoryOptionsTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Account $account;

    private string $separator;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->user = $this->signIn();
        $this->account = Account::factory()->for($this->user)->create();
        $this->separator = config('finuoso.category_option_separator');
    }

    private function category(string $name, string $group, CashFlow $cashFlow = CashFlow::Expense): Category
    {
        return Category::factory()->for($this->user)->create([
            'name' => $name,
            'group_name' => $group,
            'cash_flow' => $cashFlow,
        ]);
    }

    private function label(string $heading, string $group): string
    {
        return '<optgroup label="'.$heading.$this->separator.$group.'">';
    }

    private function seedThreeGroups(): void
    {
        $this->category('Paycheck', 'Income', CashFlow::Income);
        $this->category('Mortgage', 'Housing');
        $this->category('Utilities', 'Housing');
        $this->category('Fuel', 'Transportation');
    }

    public function test_ledger_selects_label_each_group_under_its_cash_flow(): void
    {
        $this->seedThreeGroups();

        $response = $this->get("/accounts/{$this->account->id}/ledger")->assertOk();

        $response->assertSee($this->label('Cash In', 'Income'), false);
        $response->assertSee($this->label('Cash Out', 'Housing'), false);
        $response->assertSee($this->label('Cash Out', 'Transportation'), false);
        // The old cash-flow-only optgroup is gone, not merely supplemented.
        $response->assertDontSee('<optgroup label="Cash Out">', false);

        $response->assertSeeInOrder([
            $this->label('Cash In', 'Income'), 'Paycheck',
            $this->label('Cash Out', 'Housing'), 'Mortgage', 'Utilities',
            $this->label('Cash Out', 'Transportation'), 'Fuel',
        ], false);

        // Every select on the page: the inline filter bar, its collapsed copy in
        // #ledgerFilterModal, and the transaction modal. The filter's two are one
        // partial rendered twice — see the ledger filter rule.
        $this->assertSame(3, substr_count($response->getContent(), $this->label('Cash Out', 'Housing')));
    }

    public function test_ledger_filter_keeps_the_selected_category(): void
    {
        $this->seedThreeGroups();
        $fuel = Category::where('name', 'Fuel')->first();

        $this->get("/accounts/{$this->account->id}/ledger?category={$fuel->id}")
            ->assertOk()
            ->assertSee('value="'.$fuel->id.'" selected', false);
    }

    public function test_categories_follow_the_planner_order_within_a_group(): void
    {
        $this->category('Zebra Fund', 'Housing')->update(['sort_order' => 0]);
        $this->category('Apple Fund', 'Housing')->update(['sort_order' => 1]);

        $this->get("/accounts/{$this->account->id}/ledger")
            ->assertOk()
            ->assertSeeInOrder(['Zebra Fund', 'Apple Fund'], false);
    }

    public function test_group_names_are_escaped_in_the_label_attribute(): void
    {
        $this->category('Vacations', 'Travel & "Fun"');

        $response = $this->get("/accounts/{$this->account->id}/ledger")->assertOk();

        $response->assertSee('<optgroup label="Cash Out'.$this->separator.'Travel &amp; &quot;Fun&quot;">', false);
        $response->assertDontSee('label="Cash Out'.$this->separator.'Travel & "Fun"">', false);
    }

    public function test_import_preview_selects_use_the_same_grouping(): void
    {
        $this->seedThreeGroups();

        $response = $this->post("/accounts/{$this->account->id}/import/preview", [
            'file' => UploadedFile::fake()->createWithContent(
                'bank.csv',
                "Date,Description,Amount,Category\n2026-03-01,Coffee Shop,-4.50,Fuel\n",
            ),
        ])->assertOk();

        $response->assertSee($this->label('Cash Out', 'Housing'), false);
        $response->assertDontSee('<optgroup label="Cash Out">', false);
        // The distinct-name card's select, the row's select, and the
        // create-a-rule modal's "Resolves to" picker.
        $this->assertSame(3, substr_count($response->getContent(), $this->label('Cash Out', 'Transportation')));
    }

    // -------------------------------------------------------------- alphabetical

    private function chooseAlphabetical(): void
    {
        UserSetting::create(['category_sort' => 'alphabetical']);
    }

    /**
     * The sections stay apart — interleaving income and spending invites the
     * wrong pick — but the groups inside each fold into one list, by name.
     */
    public function test_alphabetical_sorts_by_name_within_each_section(): void
    {
        $this->chooseAlphabetical();
        $this->seedThreeGroups();
        $this->category('Groceries', 'Food');

        $response = $this->get("/accounts/{$this->account->id}/ledger")->assertOk();

        $response->assertDontSee($this->label('Cash Out', 'Housing'), false);
        $response->assertSeeInOrder([
            '<optgroup label="Cash In">', 'Paycheck',
            '<optgroup label="Cash Out">', '>Fuel<', '>Groceries<', '>Mortgage<', '>Utilities<',
        ], false);
        // Same three selects as the grouped case: the filter bar, its modal copy
        // and the transaction modal.
        $this->assertSame(3, substr_count($response->getContent(), '<optgroup label="Cash Out">'));
    }

    /** Natural order, as strnatcasecmp gives it: 2 before 10, case ignored. */
    public function test_alphabetical_order_is_natural_and_case_insensitive(): void
    {
        $this->chooseAlphabetical();
        $this->category('item 10', 'Misc');
        $this->category('Item 2', 'Misc');
        $this->category('apples', 'Food');

        $this->get("/accounts/{$this->account->id}/ledger")
            ->assertOk()
            ->assertSeeInOrder(['>apples<', '>Item 2<', '>item 10<'], false);
    }

    /**
     * Folding the groups together makes a name used in two of them read as two
     * identical options, so those — and only those — carry their group.
     *
     * categories_user_id_name_unique means the only repeat that can exist is a
     * case variant, and only under SQLite's case-sensitive comparison: MySQL's
     * default collation refuses this setup outright, so there is nothing to test.
     */
    public function test_alphabetical_names_the_group_only_on_a_repeated_name(): void
    {
        if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
            $this->markTestSkipped('MySQL collation refuses a case-variant category name, so no name can repeat.');
        }

        $this->chooseAlphabetical();
        $this->category('Insurance', 'Auto');
        $this->category('insurance', 'Home');
        $this->category('Fuel', 'Auto');

        $html = $this->get("/accounts/{$this->account->id}/ledger")->assertOk()->getContent();

        $this->assertStringContainsString('>Insurance (Auto)<', $html);
        $this->assertStringContainsString('>insurance (Home)<', $html);
        $this->assertStringContainsString('>Fuel<', $html);
        $this->assertStringNotContainsString('Fuel (Auto)', $html);
        // The client half re-runs this check on an inline create, off these.
        $this->assertStringContainsString('data-name="Insurance" data-group="Auto"', $html);
    }

    public function test_alphabetical_keeps_the_selected_category(): void
    {
        $this->chooseAlphabetical();
        $this->seedThreeGroups();
        $fuel = Category::where('name', 'Fuel')->first();

        $this->get("/accounts/{$this->account->id}/ledger?category={$fuel->id}")
            ->assertOk()
            ->assertSee('value="'.$fuel->id.'" data-name="Fuel" data-group="Transportation" selected', false);
    }

    /** Both previews hand the mode to import-preview.js, which inserts inline creations by it. */
    public function test_import_preview_carries_the_sort_to_the_client(): void
    {
        $this->chooseAlphabetical();
        $this->seedThreeGroups();

        $this->post("/accounts/{$this->account->id}/import/preview", [
            'file' => UploadedFile::fake()->createWithContent(
                'bank.csv',
                "Date,Description,Amount,Category\n2026-03-01,Coffee Shop,-4.50,Fuel\n",
            ),
        ])->assertOk()->assertSee('&quot;sort&quot;:&quot;alphabetical&quot;', false);
    }
}
