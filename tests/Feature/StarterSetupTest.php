<?php

namespace Tests\Feature;

use App\Enums\AccountType;
use App\Enums\BudgetAmountDisplay;
use App\Enums\CashFlow;
use App\Guidance\Rules\PlanNextYearRule;
use App\Http\Controllers\StarterSetupController;
use App\Models\Account;
use App\Models\Budget;
use App\Models\Category;
use App\Models\User;
use App\Models\UserSetting;
use App\Support\ViewPreference;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * The first-run setup: the sample categories to untick from, accounts and a
 * typical month per line, written in one go at Create. See the first-run
 * setup rule in docs/budget-planner-rules.md and docs/wizard-rules.md.
 */
class StarterSetupTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::create(2026, 3, 2));
        $this->user = $this->signIn();
    }

    /** Position of a sample category by name. */
    private function index(string $name): int
    {
        return collect(config('finuoso.sample_categories'))->search(fn (array $category) => $category['name'] === $name);
    }

    private function everyKept(array $except = []): array
    {
        return collect(config('finuoso.sample_categories'))
            ->map(fn (array $category) => in_array($category['name'], $except, true) ? '0' : '1')
            ->all();
    }

    public function test_the_intro_lists_three_screens_and_every_sample_category_starts_ticked(): void
    {
        $this->get(route('budget.setup.start'))
            ->assertOk()
            ->assertSee('Step 1 of 5')
            ->assertSee('Next: your categories');

        $this->post(route('budget.setup.step'), ['step' => 1])
            ->assertOk()
            ->assertSee('Your categories')
            ->assertSee('name="keep['.$this->index('Groceries').']" value="1"', false)
            ->assertSee('id="keep'.$this->index('Groceries').'" checked', false)
            ->assertSee('Next: your accounts');
    }

    /**
     * The persona test found no home for childcare, a self-employed tax
     * set-aside or a personal loan. Each is an ordinary sample row: ticked on
     * the categories screen, and written into its group by Create.
     */
    public function test_childcare_taxes_and_a_personal_loan_are_offered_and_grouped(): void
    {
        $step = $this->post(route('budget.setup.step'), ['step' => 1])->assertOk();
        foreach (['Childcare', 'Taxes', 'Personal Loan'] as $name) {
            $step->assertSee('id="keep'.$this->index($name).'" checked', false);
        }

        $this->post(route('budget.setup.save'), ['keep' => $this->everyKept()])
            ->assertRedirect(route('budget.index', 2026));

        $categories = Category::forUser()->get()->keyBy('name');
        $this->assertSame('Childcare', $categories['Childcare']->group_name);
        $this->assertSame('Taxes', $categories['Taxes']->group_name);
        $this->assertSame('Debt & Fees', $categories['Personal Loan']->group_name);
        foreach (['Childcare', 'Taxes', 'Personal Loan'] as $name) {
            $this->assertSame(CashFlow::Expense, $categories[$name]->cash_flow, $name);
        }
        // Authored order within the group: after Student Loans, before Bank Fees.
        $this->assertSame(
            ['Credit Cards', 'Student Loans', 'Personal Loan', 'Bank Fees'],
            Category::forUser()->where('group_name', 'Debt & Fees')->orderBy('sort_order')->pluck('name')->all(),
        );
    }

    public function test_create_writes_the_kept_categories_a_budget_for_each_and_the_accounts(): void
    {
        $this->post(route('budget.setup.save'), [
            'keep' => $this->everyKept(except: ['Car Payment', 'Student Loans']),
            'amounts' => [$this->index('Paycheck') => '5,000', $this->index('Groceries') => '650', $this->index('Fuel') => 'abc'],
            'accounts' => [
                ['name' => 'Everyday checking', 'type' => AccountType::Checking->value, 'balance' => '2400'],
                ['name' => 'Visa', 'type' => AccountType::CreditCard->value, 'balance' => '310.50'],
                ['name' => '', 'type' => 0, 'balance' => '99'],
            ],
        ])->assertRedirect(route('budget.index', 2026));

        $count = count(config('finuoso.sample_categories')) - 2;
        $this->assertSame($count, Category::forUser()->count());
        $this->assertFalse(Category::forUser()->where('name', 'Car Payment')->exists());

        $budgets = Budget::forUser()->where('year', 2026)->with('category')->get()->keyBy('category.name');
        $this->assertCount($count, $budgets);
        $this->assertEquals(60000, (float) $budgets['Paycheck']->amount);
        $this->assertEquals(7800, (float) $budgets['Groceries']->amount);
        // An unreadable figure reads as blank, and blank is $0.
        $this->assertEquals(0, (float) $budgets['Fuel']->amount);

        $accounts = Account::forUser()->get()->keyBy('name');
        $this->assertCount(2, $accounts);
        $this->assertEquals(2400, (float) $accounts['Everyday checking']->starting_balance);
        // What is owed on a card is entered positive and stored negative-means-owed.
        $this->assertEquals(-310.50, (float) $accounts['Visa']->starting_balance);
        $this->assertTrue($accounts['Visa']->started_on->isToday());
        $this->assertTrue($accounts['Visa']->balance_as_of->isToday());
    }

    /** The income-wording rule, on the screen where income is first entered. */
    public function test_the_budget_screen_says_what_income_to_enter(): void
    {
        $screen = fn (array $keep) => Str::squish(strip_tags(
            $this->post(route('budget.setup.step'), ['step' => 3, 'keep' => $keep])
                ->assertOk()->assertSee('A first budget for 2026')->getContent(),
        ));

        $page = $screen($this->everyKept());
        $this->assertSame(1, substr_count($page, 'Enter your pay as it lands in your bank account, counting every '
            .'paycheck in the month. If you pay your own income tax (self-employed or a side business), enter the '
            .'full amount you receive and record the tax you set aside under Taxes.'));
        $this->assertStringNotContainsStringIgnoringCase('take-home', $page);

        // With no income line kept there is nothing to explain.
        $income = collect(config('finuoso.sample_categories'))->where('cash_flow', CashFlow::Income)->pluck('name')->all();
        $this->assertStringNotContainsString('Enter your pay', $screen($this->everyKept(except: $income)));
    }

    public function test_the_review_shows_what_will_be_made_and_back_keeps_every_choice(): void
    {
        $state = [
            'keep' => $this->everyKept(except: ['Travel']),
            'amounts' => [$this->index('Paycheck') => '4000', $this->index('Rent/Mortgage') => '1500'],
            'accounts' => [['name' => 'Checking', 'type' => '0', 'balance' => '100']],
        ];

        $this->post(route('budget.setup.step'), $state + ['step' => 4])
            ->assertOk()
            ->assertSee((count(config('finuoso.sample_categories')) - 1).' categories')
            ->assertSee('2 with a monthly figure')
            ->assertSee('$2,500.00')
            ->assertSee('Checking (Checking)')
            ->assertSee('formaction="'.route('budget.setup.step').'"', false);

        // Back to the categories screen: Travel is still unticked, the rest carried.
        $this->post(route('budget.setup.step'), $state + ['step' => 1])
            ->assertOk()
            ->assertDontSee('id="keep'.$this->index('Travel').'" checked', false)
            ->assertSee('name="amounts['.$this->index('Paycheck').']" value="4000"', false)
            ->assertSee('name="accounts[0][name]" value="Checking"', false);
    }

    public function test_an_account_name_already_in_use_is_skipped_and_said_so(): void
    {
        Account::factory()->for($this->user)->create(['name' => 'Checking']);
        $state = ['keep' => $this->everyKept(), 'accounts' => [['name' => 'checking', 'type' => '0', 'balance' => '1'], ['name' => 'Savings', 'type' => '1', 'balance' => '']]];

        $this->post(route('budget.setup.step'), $state + ['step' => 4])
            ->assertOk()->assertSee('not created: you already have an account by this name');

        $this->post(route('budget.setup.save'), $state)->assertRedirect();
        $this->assertSame(['Checking', 'Savings'], Account::forUser()->orderBy('name')->pluck('name')->all());
    }

    /** The type selected in an account row's select, as the accounts screen renders it. */
    private function selectedType(string $html, int $row): ?AccountType
    {
        preg_match('/<select[^>]*id="account'.$row.'type".*?<\/select>/s', $html, $select);
        preg_match('/<option value="(\d+)"\s+selected/', $select[0] ?? '', $option);

        return isset($option[1]) ? AccountType::from((int) $option[1]) : null;
    }

    public function test_each_account_row_starts_on_the_type_its_placeholder_names(): void
    {
        $html = $this->post(route('budget.setup.step'), ['step' => 2])->assertOk()
            ->assertSeeInOrder(['placeholder="Everyday checking"', 'placeholder="Credit card"', 'placeholder="Savings"'], false)
            ->getContent();

        $this->assertSame(
            [AccountType::Checking, AccountType::CreditCard, AccountType::Savings],
            [$this->selectedType($html, 0), $this->selectedType($html, 1), $this->selectedType($html, 2)],
        );
    }

    public function test_a_named_row_with_no_type_posted_takes_its_own_rows_type(): void
    {
        // Row 2's "Visa" is a card, so what is owed is stored negative.
        $this->post(route('budget.setup.save'), ['keep' => $this->everyKept(), 'accounts' => [
            ['name' => 'Main', 'balance' => '100'],
            ['name' => 'Visa', 'type' => '', 'balance' => '250'],
            ['name' => 'Rainy day', 'type' => 'nonsense'],
        ]])->assertRedirect();

        $accounts = Account::forUser()->get()->keyBy('name');
        $this->assertSame(AccountType::Checking, $accounts['Main']->type);
        $this->assertSame(AccountType::CreditCard, $accounts['Visa']->type);
        $this->assertEquals(-250, (float) $accounts['Visa']->starting_balance);
        $this->assertSame(AccountType::Savings, $accounts['Rainy day']->type);
    }

    public function test_the_accounts_screen_names_bank_sync_only_while_it_is_on(): void
    {
        config()->set('finuoso.bank_sync.enabled', true);
        $this->post(route('budget.setup.step'), ['step' => 2])->assertOk()
            ->assertSee('Prefer your transactions to arrive on their own?')
            ->assertSee('Connect a bank from Accounts once you finish; it can make its own ledgers.');

        config()->set('finuoso.bank_sync.enabled', false);
        $this->post(route('budget.setup.step'), ['step' => 2])->assertOk()
            ->assertSee('Your accounts')
            ->assertDontSee('id="setupBankHint"', false);
    }

    public function test_the_accounts_screen_is_skipped_while_accounts_are_off(): void
    {
        UserSetting::query()->forceCreate(['user_id' => $this->user->id, 'accounts_enabled' => false]);

        $this->get(route('budget.setup.start'))->assertOk()->assertSee('Step 1 of 4');
        $this->post(route('budget.setup.step'), ['step' => 2])->assertOk()->assertSee('A first budget for 2026');

        $this->post(route('budget.setup.save'), ['keep' => $this->everyKept(), 'accounts' => [['name' => 'Sneaky', 'type' => '0']]])->assertRedirect();
        $this->assertSame(0, Account::query()->count());
    }

    public function test_nothing_kept_creates_nothing(): void
    {
        $this->post(route('budget.setup.save'), ['keep' => array_fill(0, count(config('finuoso.sample_categories')), '0')])
            ->assertRedirect(route('budget.setup.start'));

        $this->assertSame(0, Category::query()->count());
    }

    public function test_an_account_with_categories_is_sent_to_the_planner_and_nothing_is_written(): void
    {
        Category::factory()->for($this->user)->create();

        $this->get(route('budget.setup.start'))->assertRedirect(route('budget.index'));
        $this->post(route('budget.setup.save'), ['keep' => $this->everyKept()])->assertRedirect(route('budget.index'));

        $this->assertSame(1, Category::query()->count());
        $this->assertSame(0, Budget::query()->count());
    }

    public function test_the_setup_modal_offers_it_to_an_empty_account(): void
    {
        $this->get(route('budget.index'))->assertOk()
            ->assertSeeInOrder(['Set up step by step', 'Start with a sample set'])
            ->assertSee(route('budget.setup.start'), false);
    }

    /**
     * A new account lands on the setup, so its intro is the welcome. A sign-in
     * card over it offered the very setup already open, and one after finishing
     * would only repeat the arrival banner.
     */
    public function test_the_setup_is_the_welcome_and_no_sign_in_card_is_drawn_over_or_after_it(): void
    {
        config(['finuoso.prompts.enabled' => true]);
        $this->post('/logout');
        $fresh = User::factory()->create();
        $signIn = fn () => $this->post('/login', ['email' => $fresh->email, 'password' => 'password'])->assertRedirect();

        $signIn();
        $this->get(route('budget.setup.start'))->assertOk()
            ->assertSee('Welcome to Finuoso')
            ->assertDontSee('data-prompt=', false);

        $this->post(route('budget.setup.save'), ['keep' => $this->everyKept()])
            ->assertRedirect(route('budget.index', now()->year));
        $this->post('/logout');

        $signIn();
        $this->get(route('dashboard'))->assertOk()->assertDontSee('data-prompt=', false);
    }

    /** A new account as sign-up leaves it: no optional tool on (docs/module-rules.md). */
    private function signInCoreOnly(): User
    {
        return $this->user = $this->signIn(User::factory()->coreOnly()->create());
    }

    public function test_a_core_only_account_is_offered_every_tool_unticked_after_the_budget(): void
    {
        $this->signInCoreOnly();

        $this->get(route('budget.setup.start'))->assertOk()
            ->assertSee('Step 1 of 6')
            ->assertSee('Planning tools');

        $this->post(route('budget.setup.step'), ['step' => 3])->assertOk()
            ->assertSee('Next: your planning tools');

        $tools = $this->post(route('budget.setup.step'), ['step' => 4])->assertOk()
            ->assertSee('Your planning tools')
            ->assertSee('Life Insurance')->assertSee('Health Insurance')->assertSee('Giving')
            ->assertSee('name="tools[giving]" value="1"', false)
            ->assertSee('btn btn-primary">Review</button>', false);
        foreach (['life-insurance', 'health-insurance', 'giving'] as $key) {
            $tools->assertDontSee('id="tool-'.$key.'" checked', false);
        }
    }

    public function test_create_turns_on_only_the_ticked_tools(): void
    {
        $user = $this->signInCoreOnly();

        $this->post(route('budget.setup.save'), [
            'keep' => $this->everyKept(),
            'tools' => ['giving' => '1', 'life-insurance' => '0'],
        ])->assertRedirect(route('budget.index', 2026));

        $this->assertSame(['giving'], $user->fresh()->enabledModuleKeys());
        $this->get(route('budget.index', 2026))->assertSee(route('giving.index'), false);
    }

    public function test_no_tool_ticked_leaves_the_core_only(): void
    {
        $user = $this->signInCoreOnly();

        $this->post(route('budget.setup.save'), ['keep' => $this->everyKept()])->assertRedirect();

        $this->assertSame([], $user->fresh()->enabledModuleKeys());
    }

    public function test_a_tool_the_instance_does_not_offer_is_dropped_rather_than_refused(): void
    {
        config(['finuoso.modules.offered' => ['giving']]);
        $user = $this->signInCoreOnly();

        $this->post(route('budget.setup.step'), ['step' => 4])->assertOk()
            ->assertSee('Giving')->assertDontSee('Life Insurance');

        $this->post(route('budget.setup.save'), [
            'keep' => $this->everyKept(),
            'tools' => ['life-insurance' => '1', 'giving' => '1'],
        ])->assertRedirect(route('budget.index', 2026));

        $this->assertSame(['giving'], $user->fresh()->enabledModuleKeys());
    }

    public function test_the_tools_screen_is_skipped_when_there_is_nothing_to_offer(): void
    {
        config(['finuoso.modules.offered' => []]);
        $this->signInCoreOnly();

        $this->get(route('budget.setup.start'))->assertOk()
            ->assertSee('Step 1 of 5')
            ->assertDontSee('Planning tools');
    }

    public function test_a_tool_already_on_is_not_offered_again(): void
    {
        $user = $this->signInCoreOnly();
        $user->modules()->create(['module' => 'giving', 'enabled_at' => now()]);

        $this->post(route('budget.setup.step'), ['step' => 4])->assertOk()
            ->assertSee('Life Insurance')
            ->assertDontSee('name="tools[giving]"', false);
    }

    public function test_the_review_names_the_tools_and_back_keeps_them_ticked(): void
    {
        $this->signInCoreOnly();
        $state = ['keep' => $this->everyKept(), 'tools' => ['health-insurance' => '1']];

        $this->post(route('budget.setup.step'), $state + ['step' => 5])->assertOk()
            ->assertSee('Turn on Health Insurance')
            ->assertSee('name="tools[health-insurance]" value="1"', false);

        $this->post(route('budget.setup.step'), $state + ['step' => 4])->assertOk()
            ->assertSee('id="tool-health-insurance" checked', false)
            ->assertDontSee('id="tool-giving" checked', false);
    }

    public function test_another_users_categories_do_not_block_or_leak(): void
    {
        Category::factory()->for(User::factory()->create())->create(['name' => 'Theirs']);

        $this->get(route('budget.setup.start'))->assertOk();
        $this->post(route('budget.setup.save'), ['keep' => $this->everyKept()])->assertRedirect(route('budget.index', 2026));

        $this->assertFalse(Category::forUser()->where('name', 'Theirs')->exists());
        $this->assertSame(count(config('finuoso.sample_categories')), Category::forUser()->count());
    }

    // ------------------------------------------------- from November, two years

    /** A December save with two figures, every sample category kept. */
    private function createInDecember(): TestResponse
    {
        return $this->post(route('budget.setup.save'), [
            'keep' => $this->everyKept(),
            'amounts' => [$this->index('Paycheck') => '5000', $this->index('Groceries') => '650'],
        ]);
    }

    public function test_before_november_the_budget_is_written_into_this_year_alone(): void
    {
        $this->travelTo(Carbon::create(2026, 10, 31, 23, 59));

        $this->post(route('budget.setup.step'), ['step' => 3])
            ->assertOk()
            ->assertSee('A first budget for 2026')
            ->assertSee('twelve times that for the year')
            ->assertDontSee('2027');

        $this->post(route('budget.setup.save'), ['keep' => $this->everyKept()])
            ->assertRedirect(route('budget.index', 2026))
            ->assertSessionHas(StarterSetupController::ARRIVAL, fn (string $status) => ! str_contains($status, '2027'));

        $this->assertSame([2026], Budget::forUser()->distinct()->pluck('year')->all());
    }

    public function test_from_november_first_to_new_years_eve_it_is_written_into_this_year_and_the_next(): void
    {
        foreach ([Carbon::create(2026, 11, 1), Carbon::create(2026, 12, 31, 23, 59)] as $day) {
            $this->travelTo($day);
            $this->user = $this->signIn();

            // November lands on this year; December on the year being planned.
            $this->createInDecember()->assertRedirect(route('budget.index', $day->month === 12 ? 2027 : 2026));

            $byYear = Budget::forUser()->with('category')->get()->groupBy('year')
                ->map(fn ($rows) => $rows->mapWithKeys(fn (Budget $budget) => [$budget->category->name => (float) $budget->amount])->sortKeys()->all());

            $this->assertSame([2026, 2027], $byYear->keys()->sort()->values()->all(), $day->toDateString());
            $this->assertCount(count(config('finuoso.sample_categories')), $byYear[2027]);
            $this->assertSame($byYear[2026], $byYear[2027]);
            $this->assertEquals(60000, $byYear[2027]['Paycheck']);
            $this->assertEquals(7800, $byYear[2027]['Groceries']);
        }
    }

    public function test_the_budget_step_and_the_review_name_both_years_in_november(): void
    {
        $this->travelTo(Carbon::create(2026, 11, 20));

        $this->post(route('budget.setup.step'), ['step' => 3])
            ->assertOk()
            ->assertSee('A first budget for the rest of 2026 and for 2027')
            ->assertSee('twelve times that for each year');

        $this->post(route('budget.setup.step'), ['keep' => $this->everyKept(), 'step' => 4])
            ->assertOk()
            ->assertSee('Review')
            ->assertSee('A 2026 and a 2027 budget for each');
    }

    public function test_in_december_the_budget_step_and_the_review_name_next_year_first(): void
    {
        $this->travelTo(Carbon::create(2026, 12, 4));

        $this->post(route('budget.setup.step'), ['step' => 3])
            ->assertOk()
            ->assertSee('A first budget for 2027')
            ->assertSee('twelve times that for 2027, and the rest of 2026 gets the same figures')
            ->assertDontSee('A first budget for the rest of 2026');

        $this->post(route('budget.setup.step'), ['keep' => $this->everyKept(), 'step' => 4])
            ->assertOk()
            ->assertSee('A 2027 budget for each, and the same for the rest of 2026');
    }

    public function test_in_december_it_lands_on_next_years_planner(): void
    {
        $this->travelTo(Carbon::create(2026, 12, 4));

        $this->createInDecember()
            ->assertRedirect(route('budget.index', 2027))
            ->assertSessionHas(StarterSetupController::ARRIVAL, "You're set up. These are your categories and your 2027 budget; change anything here. The rest of 2026 has the same figures.");

        // Next year already has a budget, so the rule that would ask for one
        // two minutes into the account stays quiet.
        $this->assertNull(app(PlanNextYearRule::class)->evaluate($this->user));
    }

    public function test_in_november_it_lands_on_this_years_planner_and_says_next_year_is_ready(): void
    {
        $this->travelTo(Carbon::create(2026, 11, 20));

        $this->createInDecember()
            ->assertRedirect(route('budget.index', 2026))
            ->assertSessionHas(StarterSetupController::ARRIVAL, "You're set up. These are your categories and your 2026 budget; change anything here. Your 2027 budget is ready too, with the same figures.");

        // Next year already has a budget, so the rule that would ask for one
        // two minutes into the account stays quiet.
        $this->assertNull(app(PlanNextYearRule::class)->evaluate($this->user));
    }

    private function arrive(): TestResponse
    {
        $this->post(route('budget.setup.save'), [
            'keep' => $this->everyKept(),
            'amounts' => [$this->index('Paycheck') => '4000', $this->index('Rent/Mortgage') => '1500'],
        ])->assertRedirect(route('budget.index', 2026));

        return $this->get(route('budget.index', 2026))->assertOk();
    }

    public function test_the_arrival_opens_every_group_and_a_later_visit_does_not(): void
    {
        $html = $this->arrive()->getContent();
        $rows = preg_match_all('/<tr class="collapse[^"]*category-row/', $html);
        $this->assertSame(count(config('finuoso.sample_categories')), $rows);
        $this->assertSame($rows, preg_match_all('/<tr class="collapse show category-row/', $html));

        $html = $this->get(route('budget.index', 2026))->assertOk()->getContent();
        $this->assertSame(0, preg_match_all('/<tr class="collapse show category-row/', $html));
        $this->assertStringNotContainsString('id="setupArrival"', $html);
    }

    public function test_the_setup_saves_per_month_for_its_reader_alone(): void
    {
        $other = User::factory()->create();
        $this->arrive()->assertSee('<option value="monthly" selected', false);

        $this->assertSame(BudgetAmountDisplay::Monthly, $this->viewPreference($this->user, 'budget.amount_display'));
        $this->assertSame(BudgetAmountDisplay::Annual, $this->viewPreference($other, 'budget.amount_display'));
    }

    /**
     * The arrival no longer opens one month, so the setup leaves the
     * worksheet's view as it was: a year of history comes in on the full grid.
     */
    public function test_the_setup_leaves_the_worksheets_view_alone(): void
    {
        $this->arrive();

        $this->assertFalse($this->viewPreference($this->user, 'tracking.month_mode'));
    }

    /** The placeholder rule: setup's figures are guesses until the reader changes one. */
    public function test_every_row_the_setup_writes_is_a_placeholder_until_its_figure_changes(): void
    {
        $this->travelTo(Carbon::create(2026, 12, 4));
        $this->createInDecember();

        $this->assertSame(0, Budget::forUser()->where('placeholder', false)->count());
        $this->assertTrue(Budget::isPlaceholderYear(2027));

        $groceries = Budget::forUser()->where('year', 2027)
            ->whereHas('category', fn ($query) => $query->where('name', 'Groceries'))->firstOrFail();
        $groceries->update(['note' => 'Costco run']);
        $this->assertTrue($groceries->fresh()->placeholder, 'a note leaves the figure a guess');

        $groceries->update(['amount' => 8400]);
        $this->assertFalse($groceries->fresh()->placeholder);
        $this->assertFalse(Budget::isPlaceholderYear(2027));
        $this->assertTrue(Budget::isPlaceholderYear(2026), 'each year is judged on its own rows');
    }

    private function viewPreference(User $user, string $key): mixed
    {
        $this->actingAs($user->fresh());
        $value = ViewPreference::get($key);
        $this->actingAs($this->user);

        return $value;
    }

    public function test_the_arrival_is_a_banner_naming_what_was_made_and_last_years_spending(): void
    {
        config()->set('finuoso.bank_sync.enabled', false);

        // March: the year planned is this one, so last year is over and Add
        // Past Years is where it comes in.
        $this->arrive()
            ->assertSee('id="setupArrival"', false)
            ->assertSee('data-bs-dismiss="alert"', false)
            ->assertSee("You're set up. These are your categories and your 2026 budget; change anything here.")
            ->assertSee('<a href="'.route('backfill.index').'"', false)
            ->assertSee('Bring in your 2025 spending')
            ->assertDontSee('Record what you spent last month')
            ->assertDontSee('Connect a bank');
    }

    public function test_a_december_arrival_brings_in_this_years_spending_on_its_worksheet(): void
    {
        $this->travelTo(Carbon::create(2026, 12, 4));
        $this->createInDecember()->assertRedirect(route('budget.index', 2027));

        // The year planned is next year, so the history it reads is this one,
        // which Add Past Years does not list: its worksheet is the way in.
        $this->get(route('budget.index', 2027))
            ->assertOk()
            ->assertSee('<a href="'.route('tracking.index', ['year' => 2026]).'"', false)
            ->assertSee('Bring in your 2026 spending');
    }

    public function test_the_arrival_offers_a_bank_only_with_bank_sync_and_accounts_both_on(): void
    {
        config()->set('finuoso.bank_sync.enabled', true);
        $this->arrive()->assertSee('<a href="'.route('accounts.index').'" class="btn btn-sm btn-outline-success">Connect a bank</a>', false);

        Category::forUser()->delete();
        $this->user->settings->forceFill(['accounts_enabled' => false])->save();
        $this->arrive()->assertSee('id="setupArrival"', false)->assertDontSee('Connect a bank');
    }

    public function test_a_refused_write_from_november_writes_neither_year(): void
    {
        $this->travelTo(Carbon::create(2026, 12, 4));
        $this->get(route('budget.setup.start'))->assertOk();

        // A second tab made a category while this one was on the review.
        Category::factory()->for($this->user)->create();
        $this->createInDecember()->assertRedirect(route('budget.index'));

        // And with nothing kept.
        Category::forUser()->delete();
        $this->post(route('budget.setup.save'), ['keep' => array_fill(0, count(config('finuoso.sample_categories')), '0')])
            ->assertRedirect(route('budget.setup.start'));

        $this->assertSame(0, Budget::query()->count());
    }
}
