<?php

namespace Tests\Unit;

use App\Enums\AccountType;
use App\Enums\CashFlow;
use App\Enums\InsuranceLineItemKind;
use App\Enums\InsuranceLineItemLink;
use App\Models\Account;
use App\Models\Budget;
use App\Models\Category;
use App\Models\DebtAccount;
use App\Models\RetirementAccount;
use App\Models\RetirementPlan;
use App\Models\TrackingEntry;
use App\Models\User;
use App\Services\InsuranceNeedsStarter;
use App\Support\StarterLineItem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

/**
 * What the guided setup opens each step with.
 *
 * The invariant that matters most is the last test here: **no row carries a
 * figure that was not derived from the user's own records.** A needs analysis
 * pre-filled with a plausible national-average funeral cost reads as a fact about
 * this household, and the whole point of seeding from the user's data is that
 * every figure offered can be checked against something else on screen.
 */
class InsuranceNeedsStarterTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    public function test_only_the_open_debt_represents_its_linked_card(): void
    {
        $card = ['type' => AccountType::CreditCard, 'starting_balance' => -10000];
        $linked = Account::factory()->for($this->user)->create($card);
        $other = Account::factory()->for($this->user)->create($card);
        $debt = DebtAccount::factory()->for($this->user)->create([
            'account_id' => $linked->id, 'balance' => 10000,
        ]);

        $rows = collect($this->rows(InsuranceLineItemKind::Liability))->where('checked', true);
        $this->assertSame(20000.0, $rows->sum('amount'));
        $this->assertSame([$debt->id], $rows->whereStrict('link', InsuranceLineItemLink::DebtAccount)->pluck('linkId')->all());
        $this->assertSame([$other->id], $rows->whereStrict('link', InsuranceLineItemLink::Account)->pluck('linkId')->all());

        $debt->update(['closed_at' => now()]);
        $this->assertEqualsCanonicalizing([$linked->id, $other->id], collect($this->rows(InsuranceLineItemKind::Liability))
            ->whereStrict('link', InsuranceLineItemLink::Account)->pluck('linkId')->all());
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = User::factory()->create();
        Auth::setUser($this->user);
    }

    private function starter(): InsuranceNeedsStarter
    {
        return $this->app->make(InsuranceNeedsStarter::class);
    }

    /** @return list<StarterLineItem> */
    private function rows(InsuranceLineItemKind $kind): array
    {
        return $this->starter()->forKind($kind);
    }

    private function named(InsuranceLineItemKind $kind, string $name): ?StarterLineItem
    {
        foreach ($this->rows($kind) as $row) {
            if ($row->name === $name) {
                return $row;
            }
        }

        return null;
    }

    public function test_costs_at_death_are_offered_without_a_figure(): void
    {
        $rows = $this->rows(InsuranceLineItemKind::CostAtDeath);

        $this->assertNotEmpty($rows);

        foreach ($rows as $row) {
            $this->assertNull($row->amount, "[{$row->name}] arrived with an invented figure.");
            $this->assertNotNull($row->prompt, "[{$row->name}] has no figure and no prompt either.");
            $this->assertFalse($row->checked);
        }
    }

    /**
     * The wizard has no year fields, so a prompt that asks for a year window has
     * to say where it is set: the row's editor on the Needs Analysis tab. The
     * persona test found "Set a start and end year" with nowhere to set one.
     */
    public function test_prompts_that_ask_for_a_year_window_say_where_to_set_it(): void
    {
        $prompts = [];
        foreach (InsuranceLineItemKind::cases() as $kind) {
            foreach ($this->rows($kind) as $row) {
                if ($row->prompt !== null && preg_match('/\b(first|last|start|end) year\b/i', $row->prompt)) {
                    $prompts[$row->name] = $row->prompt;
                }
            }
        }

        $this->assertArrayHasKey('Childcare', $prompts);
        $this->assertArrayHasKey('Survivor benefits', $prompts);
        foreach ($prompts as $name => $prompt) {
            $this->assertStringContainsString('Needs Analysis tab', $prompt, "[{$name}]");
            $this->assertDoesNotMatchRegularExpression('/^Set |\. Set /', $prompt, "[{$name}]");
        }
    }

    public function test_a_debt_advisor_debt_becomes_a_linked_liability(): void
    {
        $debt = DebtAccount::factory()->create([
            'user_id' => $this->user->id, 'name' => 'Home Mortgage', 'balance' => 285000,
        ]);

        $row = $this->named(InsuranceLineItemKind::Liability, 'Home Mortgage');

        $this->assertNotNull($row);
        $this->assertSame(285000.0, $row->amount);
        $this->assertSame(InsuranceLineItemLink::DebtAccount, $row->link);
        $this->assertSame($debt->id, $row->linkId);
        $this->assertTrue($row->checked);
    }

    public function test_a_credit_card_becomes_a_liability_and_a_checking_account_does_not(): void
    {
        Account::factory()->create([
            'user_id' => $this->user->id, 'name' => 'Visa',
            'type' => AccountType::CreditCard, 'starting_balance' => -4120,
        ]);
        Account::factory()->create([
            'user_id' => $this->user->id, 'name' => 'Everyday Checking',
            'type' => AccountType::Checking, 'starting_balance' => 4200,
        ]);

        $visa = $this->named(InsuranceLineItemKind::Liability, 'Visa');

        $this->assertNotNull($visa);
        $this->assertSame(4120.0, $visa->amount, 'A liability reads what is *owed*, so the sign flips.');
        $this->assertSame(InsuranceLineItemLink::Account, $visa->link);

        $this->assertNull($this->named(InsuranceLineItemKind::Liability, 'Everyday Checking'));
    }

    public function test_a_card_owing_nothing_today_is_offered_unticked(): void
    {
        Account::factory()->create([
            'user_id' => $this->user->id, 'name' => 'Unused Card',
            'type' => AccountType::CreditCard, 'starting_balance' => 0,
        ]);

        $row = $this->named(InsuranceLineItemKind::Liability, 'Unused Card');

        $this->assertNotNull($row, 'Offered rather than dropped — the reader may know they will carry a balance.');
        $this->assertFalse($row->checked);
        $this->assertSame(0.0, $row->amount);
    }

    public function test_checking_and_savings_become_assets_but_a_credit_card_does_not(): void
    {
        Account::factory()->create([
            'user_id' => $this->user->id, 'name' => 'Everyday Checking',
            'type' => AccountType::Checking, 'starting_balance' => 4200,
        ]);
        Account::factory()->create([
            'user_id' => $this->user->id, 'name' => 'Visa',
            'type' => AccountType::CreditCard, 'starting_balance' => -4120,
        ]);

        $this->assertNotNull($this->named(InsuranceLineItemKind::Asset, 'Everyday Checking'));
        $this->assertNull($this->named(InsuranceLineItemKind::Asset, 'Visa'));
    }

    public function test_retirement_accounts_become_one_linked_asset(): void
    {
        RetirementAccount::factory()->create(['user_id' => $this->user->id, 'balance' => 90000]);
        RetirementAccount::factory()->create(['user_id' => $this->user->id, 'balance' => 45000]);

        $row = $this->named(InsuranceLineItemKind::Asset, 'Retirement savings');

        $this->assertNotNull($row);
        $this->assertSame(135000.0, $row->amount, 'One row for the pot, not one per account.');
        $this->assertSame(InsuranceLineItemLink::RetirementTotal, $row->link);
    }

    public function test_a_ledger_linked_to_a_retirement_account_is_not_offered_a_second_time(): void
    {
        $investment = fn (string $name, float $balance) => Account::factory()->create([
            'user_id' => $this->user->id, 'name' => $name,
            'type' => AccountType::Investment, 'starting_balance' => $balance,
        ]);
        $ira = $investment('Vanguard IRA', 60000);
        $investment('Schwab Brokerage', 25000);
        RetirementAccount::factory()->create([
            'user_id' => $this->user->id, 'name' => 'My IRA', 'balance' => 60000, 'account_id' => $ira->id,
        ]);

        $this->assertNull($this->named(InsuranceLineItemKind::Asset, 'Vanguard IRA'));
        $ticked = array_filter($this->rows(InsuranceLineItemKind::Asset), fn (StarterLineItem $row) => $row->checked);
        $this->assertSame(85000.0, array_sum(array_map(fn (StarterLineItem $row) => $row->amount, $ticked)));
    }

    public function test_no_retirement_accounts_means_no_retirement_asset(): void
    {
        $this->assertNull($this->named(InsuranceLineItemKind::Asset, 'Retirement savings'));
    }

    /**
     * The drawdown link reads as broken without a plan, so it must not be
     * offered without one — the projector has no retirement year to start from.
     */
    public function test_the_drawdown_row_needs_both_a_plan_and_accounts(): void
    {
        $this->assertNull($this->named(InsuranceLineItemKind::AlternateIncome, 'Retirement drawdown'));

        RetirementAccount::factory()->create(['user_id' => $this->user->id, 'balance' => 90000]);
        $this->assertNull($this->named(InsuranceLineItemKind::AlternateIncome, 'Retirement drawdown'));

        RetirementPlan::factory()->create(['user_id' => $this->user->id]);
        $row = $this->named(InsuranceLineItemKind::AlternateIncome, 'Retirement drawdown');

        $this->assertNotNull($row);
        $this->assertSame(InsuranceLineItemLink::RetirementIncome, $row->link);
    }

    public function test_household_expenses_are_seeded_from_the_budget_as_an_annual_figure(): void
    {
        $category = Category::factory()->create([
            'user_id' => $this->user->id,
            'cash_flow' => CashFlow::Expense,
            'group_name' => 'Housing',
        ]);
        Budget::factory()->create([
            'user_id' => $this->user->id,
            'category_id' => $category->id,
            'year' => now()->year,
            'amount' => 24000,
        ]);

        $row = $this->named(InsuranceLineItemKind::OngoingCost, 'Household living expenses');

        $this->assertNotNull($row);
        // The shared waterfall answers monthly; this question is annual, and a
        // factor-of-twelve error here would be invisible on screen.
        $this->assertSame(24000.0, $row->amount);
        $this->assertNotNull($row->source);
        $this->assertTrue($row->checked);
    }

    /**
     * Childcare is its own need, with its own last year, so its category is
     * taken out of the living-expenses figure and put on the Childcare row.
     * Matched by the category's name here, and by its group's name below.
     */
    public function test_budgeted_childcare_moves_from_living_expenses_to_its_own_row(): void
    {
        $housing = Category::factory()->create([
            'user_id' => $this->user->id, 'cash_flow' => CashFlow::Expense, 'group_name' => 'Housing', 'name' => 'Rent',
        ]);
        $daycare = Category::factory()->create([
            'user_id' => $this->user->id, 'cash_flow' => CashFlow::Expense, 'group_name' => 'Kids', 'name' => 'Daycare',
        ]);
        foreach ([[$housing, 24000], [$daycare, 9600]] as [$category, $amount]) {
            Budget::factory()->create([
                'user_id' => $this->user->id, 'category_id' => $category->id, 'year' => now()->year, 'amount' => $amount,
            ]);
        }

        $living = $this->named(InsuranceLineItemKind::OngoingCost, 'Household living expenses');
        $childcare = $this->named(InsuranceLineItemKind::OngoingCost, 'Childcare');

        $this->assertSame(24000.0, $living->amount);
        $this->assertStringContainsString('leaves out your childcare', $living->prompt);
        $this->assertSame(9600.0, $childcare->amount);
        $this->assertTrue($childcare->checked);
        $this->assertNotNull($childcare->source);
    }

    /**
     * Tracked, a group named for childcare counts whole, at the group's own
     * monthly rate: $1,200 over two months is $600 a month, $7,200 a year.
     */
    public function test_tracked_childcare_is_taken_at_the_rate_the_household_figure_uses(): void
    {
        // February has to be behind the reader, or in January its figures are in the future.
        $this->travelTo(now()->setDate(2026, 6, 15));

        $food = Category::factory()->create([
            'user_id' => $this->user->id, 'cash_flow' => CashFlow::Expense, 'group_name' => 'Food', 'name' => 'Groceries',
        ]);
        $sitter = Category::factory()->create([
            'user_id' => $this->user->id, 'cash_flow' => CashFlow::Expense, 'group_name' => 'Childcare', 'name' => 'Sitter',
        ]);
        foreach ([[$food, 1, 500], [$food, 2, 500], [$sitter, 1, 400], [$sitter, 2, 800]] as [$category, $month, $amount]) {
            TrackingEntry::factory()->create([
                'user_id' => $this->user->id, 'category_id' => $category->id,
                'year' => now()->year, 'month' => $month, 'amount' => $amount,
            ]);
        }

        $this->assertSame(6000.0, $this->named(InsuranceLineItemKind::OngoingCost, 'Household living expenses')->amount);
        $this->assertSame(7200.0, $this->named(InsuranceLineItemKind::OngoingCost, 'Childcare')->amount);
    }

    /** No childcare category: the household figure is whole and the row arrives blank, as before. */
    public function test_without_childcare_spending_nothing_moves(): void
    {
        $category = Category::factory()->create([
            'user_id' => $this->user->id, 'cash_flow' => CashFlow::Expense, 'group_name' => 'Housing',
        ]);
        Budget::factory()->create([
            'user_id' => $this->user->id, 'category_id' => $category->id, 'year' => now()->year, 'amount' => 24000,
        ]);

        $this->assertSame(24000.0, $this->named(InsuranceLineItemKind::OngoingCost, 'Household living expenses')->amount);
        $childcare = $this->named(InsuranceLineItemKind::OngoingCost, 'Childcare');
        $this->assertNull($childcare->amount);
        $this->assertFalse($childcare->checked);
    }

    public function test_household_expenses_arrive_blank_when_there_is_nothing_to_derive_from(): void
    {
        $row = $this->named(InsuranceLineItemKind::OngoingCost, 'Household living expenses');

        $this->assertNotNull($row);
        $this->assertNull($row->amount);
        $this->assertNull($row->source);
        $this->assertFalse($row->checked);
    }

    public function test_every_kind_is_served(): void
    {
        foreach (InsuranceLineItemKind::cases() as $kind) {
            $this->assertIsArray($this->rows($kind));
        }
    }

    /**
     * The rule the whole service runs on: a figure is either derived from the
     * user's own records — and says where from — or it is absent.
     */
    public function test_no_row_carries_a_figure_without_saying_where_it_came_from(): void
    {
        DebtAccount::factory()->create(['user_id' => $this->user->id]);
        RetirementAccount::factory()->create(['user_id' => $this->user->id, 'balance' => 90000]);
        Account::factory()->create(['user_id' => $this->user->id, 'type' => AccountType::Savings]);

        foreach (InsuranceLineItemKind::cases() as $kind) {
            foreach ($this->rows($kind) as $row) {
                if ($row->amount === null) {
                    continue;
                }

                $this->assertNotNull(
                    $row->source,
                    "[{$row->name}] carries a figure with no stated source — an invented default.",
                );
            }
        }
    }

    public function test_debts_are_asked_about_by_name_only_while_none_are_entered(): void
    {
        foreach (['Mortgage', 'Other loan'] as $name) {
            $row = $this->named(InsuranceLineItemKind::Liability, $name);
            $this->assertNull($row->amount);
            $this->assertFalse($row->checked);
            $this->assertNotNull($row->prompt);
        }

        DebtAccount::factory()->create(['user_id' => $this->user->id, 'name' => 'Car']);

        $this->assertNull($this->named(InsuranceLineItemKind::Liability, 'Mortgage'));
        $this->assertNull($this->named(InsuranceLineItemKind::Liability, 'Other loan'));
    }
}
