<?php

namespace App\BudgetPlanning;

use App\Enums\AccountType;
use App\Enums\BudgetAmountDisplay;
use App\Enums\CashFlow;
use App\Enums\SpendingStyle;
use App\Models\Account;
use App\Models\Budget;
use App\Models\Category;
use App\Models\User;
use App\Modules\Module;
use App\Modules\ModuleRegistry;
use App\Services\CategorySetInstaller;
use App\Support\BudgetRemaining;
use App\Support\CurrentUser;
use App\Support\NumericInput;
use App\Support\UserClock;
use App\Support\ViewPreference;
use App\Wizards\WizardSequence;
use Carbon\CarbonInterface;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * The first-run setup's content: which of the sample categories to start
 * with, the accounts the money is kept in, and a typical month for each line —
 * then one write that makes all three.
 *
 * It is the Set up categories modal's sample set with the two questions that
 * come straight after it asked in the same sitting, so the category-onboarding
 * rule still holds: a new account starts with nothing, and these categories
 * exist only once the reader has looked at them and pressed Create. Every
 * figure is one the reader typed (seed-never-invent, docs/help-rules.md); a
 * line left blank is budgeted at $0, as a blank year writes it.
 *
 * The categories are the sample set's entries, addressed by their position in
 * config('finuoso.sample_categories'), since nothing exists in the database to
 * point at until the end. The Accounts step is in the sequence only while
 * Accounts is on (the accounts-off rule).
 *
 * The Tools step offers the optional tools this instance offers, every box
 * unticked: a new account still starts with the core only (docs/module-rules.md),
 * and a tool is on only because the reader ticked it and pressed Create. The step
 * is out of the sequence when there is nothing to offer.
 *
 * From November the budget is written into next year as well (years()), with
 * no question asked: see NEXT_YEAR_FROM_MONTH. From December next year is the
 * one the setup names and lands on (planYear()): see PLAN_NEXT_YEAR_FROM_MONTH.
 * Every row it writes is a placeholder until the reader changes it, so the
 * next-year wizard can still plan the year from real history (the placeholder
 * rule in docs/budget-planner-rules.md).
 */
class StarterSetup
{
    /**
     * The account rows the Accounts screen offers, each with its placeholder and
     * the type it starts on, read from this one list by both so the two cannot
     * drift: a row suggesting "Credit card" and starting as Checking read a card's
     * balance backwards. More accounts are added on the Accounts page.
     *
     * @var list<array{placeholder: string, type: AccountType}>
     */
    public const ACCOUNT_ROWS = [
        ['placeholder' => 'Everyday checking', 'type' => AccountType::Checking],
        ['placeholder' => 'Credit card', 'type' => AccountType::CreditCard],
        ['placeholder' => 'Savings', 'type' => AccountType::Savings],
    ];

    /**
     * From this month on, the budget is written into next year too, the same
     * monthly figure twelve times over in each. The launch wave joins in December
     * and January: a budget for the current year alone has a few weeks left to
     * run, and on January 1 the dashboard and worksheet move to a year with no
     * budget. Next year alone would leave December's tracking with nothing to
     * compare against. The same month PlanNextYearRule starts asking about next
     * year, so a newcomer is never told to plan a year the setup could have
     * written.
     */
    public const NEXT_YEAR_FROM_MONTH = 11;

    /**
     * From this month on, next year is the one the setup asks about and lands
     * on, and this year's remaining weeks ride along with the same figures. A
     * December newcomer is planning the year about to start, not the one with a
     * few weeks left. November still names this year first: it has two months
     * to run.
     */
    public const PLAN_NEXT_YEAR_FROM_MONTH = 12;

    /** The largest monthly figure whose twelve-fold budgets.amount (DECIMAL(12,2)) holds. */
    private const MAX_MONTHLY = 833333333.33;

    /** @var array<int, array{name: string, group_name: string, cash_flow: CashFlow, show_as: SpendingStyle}> */
    public readonly array $categories;

    public readonly WizardSequence $steps;

    /** The calendar year: the planner the setup lands on, and the first year it budgets. */
    public readonly int $year;

    /** @var list<int> */
    private readonly array $years;

    /** The year the setup asks about, names first and lands on (PLAN_NEXT_YEAR_FROM_MONTH). */
    public readonly int $planYear;

    /**
     * The optional tools the Tools step offers: what this instance offers, less
     * any the reader has already turned on (from Settings → Tools, before
     * finishing setup), keyed by module key.
     *
     * @var array<string, Module>
     */
    public readonly array $modules;

    public function __construct(
        private CategorySetInstaller $installer,
        ModuleRegistry $registry,
        CarbonInterface $today,
    ) {
        $this->year = $today->year;
        $this->years = $today->month >= self::NEXT_YEAR_FROM_MONTH ? [$this->year, $this->year + 1] : [$this->year];
        $this->planYear = self::planYearOn($today);
        $this->categories = config('finuoso.sample_categories');
        $this->modules = array_diff_key($registry->offered(), $registry->enabledFor(CurrentUser::get()));
        $this->steps = WizardSequence::of(array_values(array_map(
            fn (StarterStep $step) => ['payload' => $step, 'label' => $step->label()],
            array_filter(StarterStep::cases(), fn (StarterStep $step) => match ($step) {
                StarterStep::Accounts => CurrentUser::accountsEnabled(),
                StarterStep::Tools => $this->modules !== [],
                default => true,
            }),
        )));
    }

    /**
     * The years the budget is written into: this one, and from November next
     * year too (NEXT_YEAR_FROM_MONTH).
     *
     * @return list<int>
     */
    public function years(): array
    {
        return $this->years;
    }

    /**
     * The year a setup on {today} plans: next year from December, otherwise
     * this one. Static so the arrival banner, drawn after the setup is gone,
     * reads the same answer.
     */
    public static function planYearOn(CarbonInterface $today): int
    {
        return $today->month >= self::PLAN_NEXT_YEAR_FROM_MONTH ? $today->year + 1 : $today->year;
    }

    /** Whether the setup names next year first (December). */
    public function startsOnNextYear(): bool
    {
        return $this->planYear !== $this->year;
    }

    /** Next year, when the setup budgets it too; null before November. */
    public function nextYear(): ?int
    {
        return $this->years[1] ?? null;
    }

    /**
     * What the reader has chosen so far, read tolerantly (docs/wizard-rules.md):
     * a category with no posted state is kept, a tool with none is not, a
     * missing or unknown account type reads as its row's own (ACCOUNT_ROWS), and
     * an unparseable figure reads as blank. A posted tool this step does not offer is dropped, not refused.
     *
     * @return array{keep: array<int, bool>, accounts: list<array{name: string, type: AccountType, balance: ?float}>, amounts: array<int, ?float>, tools: array<string, bool>}
     */
    public function state(?Request $request = null): array
    {
        $keep = (array) ($request?->input('keep') ?? []);
        $accounts = (array) ($request?->input('accounts') ?? []);
        $amounts = (array) ($request?->input('amounts') ?? []);
        $tools = (array) ($request?->input('tools') ?? []);

        return [
            'tools' => array_map(fn (Module $module) => ($tools[$module->key()] ?? '0') === '1', $this->modules),
            'keep' => array_map(fn (int $index) => ($keep[$index] ?? '1') !== '0', array_combine(array_keys($this->categories), array_keys($this->categories))),
            'accounts' => array_map(fn (int $row) => [
                'name' => trim((string) ($accounts[$row]['name'] ?? '')),
                'type' => $this->accountType($accounts[$row]['type'] ?? null) ?? self::ACCOUNT_ROWS[$row]['type'],
                'balance' => $this->number($accounts[$row]['balance'] ?? null),
            ], array_keys(self::ACCOUNT_ROWS)),
            'amounts' => array_map(fn (int $index) => $this->number($amounts[$index] ?? null), array_combine(array_keys($this->categories), array_keys($this->categories))),
        ];
    }

    /**
     * The kept categories, in the set's own order, keyed by position.
     *
     * @param  array{keep: array<int, bool>}  $state
     * @return array<int, array<string, mixed>>
     */
    public function kept(array $state): array
    {
        return array_filter($this->categories, fn (int $index) => $state['keep'][$index], ARRAY_FILTER_USE_KEY);
    }

    /**
     * The tools the reader ticked, in the registry's order, keyed by module key.
     *
     * @param  array{tools: array<string, bool>}  $state
     * @return array<string, Module>
     */
    public function tools(array $state): array
    {
        return array_filter($this->modules, fn (Module $module) => $state['tools'][$module->key()] ?? false);
    }

    /**
     * The account rows that will be created: named ones, less any whose name
     * the user already has or an earlier row used (account names are unique
     * per user). Each says why a skipped one is skipped.
     *
     * @return list<array{name: string, type: AccountType, balance: ?float, skipped: ?string}>
     */
    public function accounts(array $state): array
    {
        if (! CurrentUser::accountsEnabled()) {
            return [];
        }

        $taken = Account::forUser()->pluck('name')->map(fn (string $name) => mb_strtolower($name))->all();
        $rows = [];
        foreach ($state['accounts'] as $row) {
            if ($row['name'] === '') {
                continue;
            }
            $name = mb_strtolower($row['name']);
            $row['name'] = mb_substr($row['name'], 0, 60);
            $row['skipped'] = in_array($name, $taken, true) ? 'you already have an account by this name' : null;
            $taken[] = $name;
            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * Totals per cash flow and Budget Remaining, per month, for the review.
     *
     * @return array{flows: array<string, float>, remaining: float, tint: string, budgeted: int}
     */
    public function summary(array $state): array
    {
        $flows = array_fill_keys(array_map(fn (CashFlow $flow) => $flow->value, CashFlow::cases()), 0.0);
        $budgeted = 0;
        foreach ($this->kept($state) as $index => $category) {
            $amount = $this->monthly($state['amounts'][$index]);
            $flows[$category['cash_flow']->value] += $amount;
            $budgeted += $amount > 0 ? 1 : 0;
        }
        $flows = array_map(fn (float $total) => round($total, 2), $flows);
        // Tinted on the year, as the planner tints it: the near-zero band is
        // stated in annual terms.
        $annual = array_map(fn (float $total) => $total * 12, $flows);

        return [
            'flows' => $flows,
            'remaining' => BudgetRemaining::of($flows),
            'tint' => BudgetRemaining::tint(BudgetRemaining::of($annual), BudgetRemaining::budgeted($annual)),
            'budgeted' => $budgeted,
        ];
    }

    /** Whether there is anything to create. The one strict check, made at Create. */
    public function writable(array $state): bool
    {
        return $this->kept($state) !== [] && Category::forUser()->doesntExist();
    }

    /**
     * Create the categories, a budget row for each in every one of years() (a
     * typical month twelve times over, the planner's annual figure, the same in
     * each year), and the accounts, in one
     * transaction. False when it was refused: nothing kept, or categories
     * appeared since the setup began (a second tab).
     */
    public function write(User $user, array $state): bool
    {
        return DB::transaction(function () use ($user, $state) {
            if (! $this->writable($state)) {
                return false;
            }

            $kept = $this->kept($state);
            $this->installer->install($user, array_values($kept));

            $made = Category::forUser()->get()
                ->keyBy(fn (Category $category) => $category->cash_flow->value.'|'.$category->group_name.'|'.$category->name);

            foreach ($kept as $index => $category) {
                $model = $made->get($category['cash_flow']->value.'|'.$category['group_name'].'|'.$category['name']);
                foreach ($this->years as $year) {
                    Budget::query()->create([
                        'category_id' => $model->id,
                        'year' => $year,
                        'amount' => round($this->monthly($state['amounts'][$index]) * 12, 2),
                        'placeholder' => true,
                    ]);
                }
            }

            foreach ($this->accounts($state) as $row) {
                if ($row['skipped'] !== null) {
                    continue;
                }
                // A card's or loan's figure is what is owed, entered positive as the
                // Accounts page's modal takes it, and stored negative-means-owed
                // like every other balance.
                $balance = $row['balance'] ?? 0.0;

                Account::query()->create([
                    'name' => $row['name'],
                    'type' => $row['type'],
                    'starting_balance' => $row['type']->isLiability() ? -$balance : $balance,
                    'started_on' => UserClock::today(),
                    'balance_as_of' => UserClock::today(),
                    'active' => true,
                    'show_in_menu' => true,
                ]);
            }

            // Every figure was typed per month, so the planner opens per month;
            // the Amounts picker switches it back. Nobody else's default moves.
            ViewPreference::put($user, 'budget.amount_display', BudgetAmountDisplay::Monthly);

            // The ModuleController write, once per ticked tool. Its callers
            // also drop the guidance snapshot, since that filters on modules.
            foreach ($this->tools($state) as $key => $module) {
                $user->modules()->firstOrCreate(['module' => $key], ['enabled_at' => now()]);
            }
            $user->unsetRelation('modules');

            return true;
        });
    }

    /** A month's figure as written: blank is $0, and nothing below zero or past the column. */
    public function monthly(?float $amount): float
    {
        return min(max($amount ?? 0.0, 0.0), self::MAX_MONTHLY);
    }

    private function accountType(mixed $value): ?AccountType
    {
        // Not a bare (int) cast: a blank or missing type would read as 0, which
        // is Checking, rather than falling back to the row's own type.
        return is_scalar($value) && ctype_digit(trim((string) $value)) ? AccountType::tryFrom((int) $value) : null;
    }

    private function number(mixed $value): ?float
    {
        if (! is_scalar($value) || trim((string) $value) === '') {
            return null;
        }

        $clean = NumericInput::sanitize((string) $value);

        return is_numeric($clean) ? (float) $clean : null;
    }
}
