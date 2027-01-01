<?php

namespace Database\Seeders;

use App\Enums\AccountType;
use App\Enums\AssetKind;
use App\Enums\BalanceReadingKind;
use App\Enums\BillDateStatus;
use App\Enums\BillFrequency;
use App\Enums\CashFlow;
use App\Enums\CostShareRule;
use App\Enums\FsaKind;
use App\Enums\GivingAllocationMode;
use App\Enums\GivingCadence;
use App\Enums\GivingCauseKind;
use App\Enums\GivingLineSource;
use App\Enums\GivingPoolSource;
use App\Enums\GoalTargetSource;
use App\Enums\HealthPlanType;
use App\Enums\HealthService;
use App\Enums\InsuranceLineItemKind;
use App\Enums\InsuranceLineItemLink;
use App\Enums\InsurancePolicyType;
use App\Enums\MilestoneAnchor;
use App\Enums\PayFrequency;
use App\Enums\PayoffStrategy;
use App\Enums\RiskProfile;
use App\Enums\RuleMatchField;
use App\Enums\SpendingStyle;
use App\Enums\TransactionStatus;
use App\Models\Account;
use App\Models\Asset;
use App\Models\Bill;
use App\Models\Budget;
use App\Models\Category;
use App\Models\CategoryAlias;
use App\Models\CategoryRule;
use App\Models\DashboardWidget;
use App\Models\DebtAccount;
use App\Models\DebtBalanceReading;
use App\Models\DebtPlan;
use App\Models\DebtPlanAction;
use App\Models\DebtPlanSetting;
use App\Models\GivingAllocation;
use App\Models\GivingCause;
use App\Models\GivingPlan;
use App\Models\GivingPlanLine;
use App\Models\HealthCareNeed;
use App\Models\HealthComparison;
use App\Models\HealthCoverageAssignment;
use App\Models\HealthCoverageOption;
use App\Models\HealthMember;
use App\Models\HealthNeedPrice;
use App\Models\HealthPlan;
use App\Models\HealthScenario;
use App\Models\InsuranceLineItem;
use App\Models\InsurancePolicy;
use App\Models\InsurancePolicyPlan;
use App\Models\InsuranceScenario;
use App\Models\InsuredPerson;
use App\Models\RetirementAccount;
use App\Models\RetirementMilestone;
use App\Models\RetirementPlan;
use App\Models\RetirementStrategy;
use App\Models\SavingsGoal;
use App\Models\Situation;
use App\Models\TrackingEntry;
use App\Models\Transaction;
use App\Models\User;
use App\Models\UserSetting;
use App\Modules\ModuleRegistry;
use App\Services\TransferService;
use App\Support\GoalTargetDerivation;
use App\Support\HealthBenefits;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;

/**
 * Realistic sample data for manual QA: php artisan db:seed --class=DemoSeeder
 */
class DemoSeeder extends Seeder
{
    /** What the Visa owes, as a debt and as the card behind it. */
    private const VISA_OWED = 4200;

    public function run(): void
    {
        // Sample data never belongs in a real install: it would mint an
        // administrator (owner@finuoso.local) beside the real one. The demo
        // build is the one production-env run allowed, and it says so with
        // its own flag, which no real install sets.
        if (app()->isProduction() && ! config('finuoso.demo.snapshot')) {
            throw new \RuntimeException('DemoSeeder refuses to run in production (set FINUOSO_DEMO_SNAPSHOT only for the demo build).');
        }

        // A demo-mode snapshot is rebuilt from this regularly; a fixed seed
        // makes two builds differ only by the date.
        if (config('finuoso.demo.snapshot')) {
            fake()->seed(2026);
        }

        // Not firstOrCreate: email is not fillable (DatabaseSeeder's note).
        $user = User::query()->firstWhere('email', 'owner@finuoso.local')
            ?? User::query()->forceCreate([
                'name' => 'Owner',
                'email' => 'owner@finuoso.local',
                'password' => bcrypt(str()->random(32)),
            ]);
        $user->forceFill(['is_admin' => true])->save();

        // Every optional tool on, so the sample household shows all of them;
        // a real new account starts with none (docs/module-rules.md).
        foreach (app(ModuleRegistry::class)->keys() as $module) {
            $user->modules()->firstOrCreate(['module' => $module], ['enabled_at' => now()]);
        }
        $year = (int) now()->year;

        // Each line's history is a model rather than one rule for everything,
        // because the reports compare lines with one another across years and a
        // flat rule makes every line tell the same story. Fixed lines are exact
        // and move only at an event (a raise, an escrow change, a new car);
        // variable ones inflate at their own rate, carry a seasonal shape and
        // wobble. A model's `level` is keyed by years back from now (-1 is next
        // year's plan, 0 is this year). This year's figures are the ones the
        // debt advisor, retirement and payment axes are built on, so the history
        // is grown *into* them and they do not move.
        $steps = fn (array $byBack) => fn (int $back): float => $byBack[$back];
        // $rates[i] is the growth into year (now - i) from the year before it.
        $grows = fn (float $now, float $next, array $rates) => function (int $back) use ($now, $next, $rates): float {
            if ($back < 0) {
                return $now * (1 + $next);
            }
            $level = $now;
            foreach (array_slice($rates, 0, $back) as $rate) {
                $level /= 1 + $rate;
            }

            return $level;
        };
        // Month multipliers, scaled to average 1 so a year's total is 12 × level.
        $season = fn (array $shape) => array_map(fn (float $v) => $v / (array_sum($shape) / 12), $shape);

        // The car story, dated from today so it stays true on every rebuild: an
        // old $289 loan's last payment, thirteen months with no car payment at
        // all, then a new car two years ago at $425 (36 payments left, which is
        // the Car Loan debt below: 13,500 at 5.9%).
        $newCar = now()->startOfMonth()->subMonths(24);
        $oldCarLast = $newCar->copy()->subMonths(14);
        $carPayment = function (int $back, int $month) use ($year, $newCar, $oldCarLast): ?float {
            $date = now()->setDate($year - $back, $month, 1)->startOfDay();

            return match (true) {
                $date->gte($newCar) => 425.0,
                $date->lte($oldCarLast) => 289.0,
                default => null,
            };
        };

        // [name, group, flow, style, budget bias, model]. The bias is how far
        // the budget sits from what the line really runs at, held across every
        // year so Plan Accuracy has lines missed the same way each year to name:
        // Restaurants always runs over, Utilities always comes in under.
        $categories = collect([
            // A raise every January.
            ['Paycheck', 'Income', CashFlow::Income, SpendingStyle::Fixed, 1.0, [
                'level' => $steps([-1 => 6620, 6400, 6180, 5975, 5760, 5560]),
            ]],
            // Started in July two years ago, and growing; nobody budgeted for it
            // the year it began.
            ['Side Business', 'Income', CashFlow::Income, SpendingStyle::Variable, 1.0, [
                'level' => $steps([-1 => 450, 400, 300, 200, 0, 0]),
                'month' => fn (int $back, int $month) => $back > 2 || ($back === 2 && $month < 7) ? null : [-1 => 450, 400, 300, 200][$back],
                'budget' => fn (int $back) => $back >= 2 ? 0.0 : [-1 => 450, 400, 300][$back] * 12,
            ]],
            // Flat all year; the escrow (taxes and insurance) resets each January.
            ['Rent/Mortgage', 'Housing & Utilities', CashFlow::Expense, SpendingStyle::Fixed, 1.0, [
                'level' => $steps([-1 => 1887, 1850, 1815, 1786, 1752, 1724]),
            ]],
            ['Utilities', 'Housing & Utilities', CashFlow::Expense, SpendingStyle::Variable, 1.2, [
                'level' => $grows(320, 0.04, [0.04, 0.035, 0.06, 0.05]),
                'season' => $season([1.35, 1.30, 1.10, 0.85, 0.80, 0.95, 1.20, 1.25, 0.95, 0.80, 0.90, 1.25]),
            ]],
            ['Groceries', 'Food', CashFlow::Expense, SpendingStyle::Variable, 1.0, [
                'level' => $grows(700, 0.03, [0.025, 0.03, 0.05, 0.07]),
                'season' => $season([0.95, 0.92, 0.97, 0.98, 1.0, 1.0, 1.02, 1.0, 0.97, 1.0, 1.12, 1.20]),
            ]],
            // Lifestyle creep: eating out grows well past inflation.
            ['Restaurants', 'Food', CashFlow::Expense, SpendingStyle::Discretionary, 0.8, [
                'level' => $grows(250, 0.05, [0.08, 0.09, 0.07, 0.08]),
                'season' => $season([0.85, 1.05, 0.95, 0.95, 1.05, 1.05, 1.10, 1.05, 0.90, 0.95, 1.0, 1.40]),
            ]],
            ['Car Payment', 'Transportation', CashFlow::Expense, SpendingStyle::Fixed, 1.0, [
                'level' => fn (int $back) => 425.0,
                'month' => $carPayment,
                // What was scheduled on January 1: the new car's year was not.
                'budget' => fn (int $back) => array_sum(array_map(
                    fn (int $m) => now()->setDate($year - $back, $m, 1)->startOfDay()->gte($newCar)
                        && $newCar->year >= $year - $back ? 0.0 : (float) ($carPayment($back, $m) ?? 0),
                    range(1, 12),
                )),
            ]],
            // Prices fall some years as well as rise.
            ['Fuel', 'Transportation', CashFlow::Expense, SpendingStyle::Variable, 1.05, [
                'level' => $grows(180, 0.02, [-0.03, 0.04, -0.06, 0.12]),
                'season' => $season([0.90, 0.88, 0.95, 1.0, 1.05, 1.15, 1.20, 1.15, 1.0, 0.95, 0.90, 0.95]),
            ]],
            // The Health group, so the health-insurance planner's reality check
            // has a tracked history to set its estimate against. One month a
            // year carries a big dental or medical bill (see below).
            ['Medical & Dental', 'Health', CashFlow::Expense, SpendingStyle::Variable, 1.0, [
                'level' => $grows(140, 0.04, [0.035, 0.04, 0.03, 0.04]),
            ]],
            ['Pharmacy', 'Health', CashFlow::Expense, SpendingStyle::Variable, 1.0, [
                'level' => $grows(85, 0.03, [0.03, 0.03, 0.04, 0.03]),
            ]],
            // The line the giving tool's plan is linked to, with a tracked history
            // so its "what you gave last year" reference has something to read.
            ['Charitable Giving', 'Giving', CashFlow::Expense, SpendingStyle::Fixed, 1.0, [
                'level' => $steps([-1 => 120, 120, 105, 105, 90, 90]),
            ]],
            // The giving plan's second line, so its Overview shows a plan split
            // across two (the lines rule in docs/giving-rules.md).
            ['Community Giving', 'Giving', CashFlow::Expense, SpendingStyle::Fixed, 1.0, [
                'level' => $steps([-1 => 80, 80, 70, 70, 60, 60]),
            ]],
            // The budget line the two cards are paid from, so the debt advisor's
            // payment axis has a debt budget to draw above the minimums. Raised
            // the year the balance transfer opened.
            ['Credit Card Payments', 'Debt', CashFlow::Expense, SpendingStyle::Fixed, 1.0, [
                'level' => $steps([-1 => 1000, 1000, 1000, 750, 750, 750]),
            ]],
            ['Transfer to Savings', 'Transfers', CashFlow::Transfer, SpendingStyle::Fixed, 1.0, [
                'level' => $steps([-1 => 850, 800, 750, 700, 650, 600]),
            ]],
            // Funds the Roth IRA, which lights the retirement slider's Budgeted band.
            ['To Retirement', 'Transfers', CashFlow::Transfer, SpendingStyle::Fixed, 1.0, [
                'level' => $steps([-1 => 300, 300, 250, 250, 200, 200]),
            ]],
        ]);

        // A few notes on this year's planner rows and worksheet cells, so the
        // note icons and their popovers have something to show. Each explains a
        // figure the models above already make stand out: the January escrow
        // step, the utilities rate, the holiday months, a cold or busy month.
        // Notes on a month not yet tracked are skipped, never moved.
        $budgetNotes = [
            'Rent/Mortgage' => 'Escrow went up $35 a month in January with the new tax assessment.',
            'Utilities' => 'Allows for the 4% electric rate increase.',
            'Groceries' => 'Hosting the holidays: November and December run about 15% higher.',
        ];
        $cellNotes = [
            'Utilities' => [1 => 'Cold snap: the furnace ran most of the month.'],
            'Restaurants' => [5 => 'Birthday dinner out for the whole family.'],
            'Fuel' => [7 => 'Road trip to the lake.'],
        ];

        $categories = $categories->map(function (array $row) use ($user, $year, $budgetNotes, $cellNotes) {
            [$name, $group, $flow, $style, $bias, $model] = $row;

            $category = Category::query()->firstOrCreate(
                ['user_id' => $user->id, 'name' => $name],
                ['group_name' => $group, 'cash_flow' => $flow, 'show_as' => $style],
            );

            // A big bill in one month of each year, on the medical line only.
            $spikes = $name === 'Medical & Dental'
                ? array_map(fn () => fake()->numberBetween(1, 12), range(0, 4))
                : [];

            // Five tracked years (the reports read up to five), the current one
            // through last month, and next year's budget so its column renders.
            foreach (range(-1, 4) as $back) {
                $budget = isset($model['budget'])
                    ? ($model['budget'])($back)
                    : $model['level']($back) * 12 * $bias;
                if ($budget > 0) {
                    // updateOrCreate on this year: the payment axes' bands are
                    // arithmetic on these amounts, so a database seeded before
                    // they changed is brought along.
                    Budget::query()->{$back === 0 ? 'updateOrCreate' : 'firstOrCreate'}(
                        ['category_id' => $category->id, 'year' => $year - $back],
                        ['user_id' => $user->id, 'amount' => round($budget, 2)]
                            + ($back === 0 && isset($budgetNotes[$name]) ? ['note' => $budgetNotes[$name]] : []),
                    );
                }

                if ($back < 0) {
                    continue;
                }

                foreach (range(1, $back === 0 ? max(1, now()->month - 1) : 12) as $month) {
                    $amount = isset($model['month']) ? ($model['month'])($back, $month) : $model['level']($back);
                    if ($amount === null) {
                        continue;
                    }
                    if ($style !== SpendingStyle::Fixed) {
                        $amount *= ($model['season'][$month - 1] ?? 1.0) * fake()->randomFloat(3, 0.92, 1.10);
                        if (($spikes[$back] ?? null) === $month) {
                            $amount *= 3.5;
                        }
                    }

                    $note = ($spikes[$back] ?? null) === $month
                        ? 'Crown and a root canal: the big dental bill of the year.'
                        : ($back === 0 ? $cellNotes[$name][$month] ?? null : null);

                    TrackingEntry::query()->firstOrCreate(
                        ['category_id' => $category->id, 'year' => $year - $back, 'month' => $month],
                        ['user_id' => $user->id, 'amount' => round($amount, 2), 'note' => $note],
                    );
                }
            }

            return $category;
        });

        // What /guidance lists is chosen, not left over: at most five suggestions,
        // one from each part of the app, led by one that carries its own action
        // button (DemoSeederTest). So the figures below also keep every other
        // rule quiet, and a change that wakes one is a sixth on that page.
        //
        // Three months of expenses, with the starter cushion chosen, so the
        // savings suggestion can say what is past it.
        SavingsGoal::query()->firstOrCreate(
            ['user_id' => $user->id, 'name' => 'Emergency Fund'],
            [
                'target_amount' => 15000, 'current_amount' => 9800,
                'target_source' => GoalTargetSource::MonthsOfExpenses,
                'target_derivation' => GoalTargetDerivation::make(
                    GoalTargetSource::MonthsOfExpenses, ['months' => 3, 'cushion' => 2500], 5000, now()->toDateString(),
                )->toArray(),
                'started_on' => now()->subMonths(14)->toDateString(),
                'target_date' => now()->addMonths(10)->toDateString(),
            ],
        );
        SavingsGoal::query()->firstOrCreate(
            ['user_id' => $user->id, 'name' => 'Vacation'],
            [
                'target_amount' => 4000, 'current_amount' => 1900,
                'started_on' => now()->subMonths(4)->toDateString(),
                'target_date' => now()->addMonths(5)->toDateString(),
            ],
        );

        // Ongoing and past its target, so manual QA meets both new states without
        // hand-editing rows: the split bar (6350/5000 = 127%, drawn 78.7% green
        // and 21.3% teal) and the Fully funded badge.
        SavingsGoal::query()->firstOrCreate(
            ['user_id' => $user->id, 'name' => 'Home Maintenance Fund'],
            [
                'target_amount' => 5000, 'current_amount' => 6350,
                'started_on' => now()->subMonths(26)->toDateString(),
                'target_date' => null,
            ],
        );

        // Well past its target, so the money beyond it is a real pool: the
        // payment axes on the debt advisor and the retirement Overview each
        // draw a "past every goal's target" band only when that pool can fund
        // a step of the axis for the whole horizon.
        SavingsGoal::query()->firstOrCreate(
            ['user_id' => $user->id, 'name' => 'Rainy Day Reserve'],
            [
                'target_amount' => 10000, 'current_amount' => 40000,
                'started_on' => now()->subMonths(40)->toDateString(),
                'target_date' => null,
            ],
        );

        // The household the insurance scenarios below are about.
        Situation::query()->firstOrCreate(
            ['user_id' => $user->id],
            [
                'birth_date' => '1988-03-14', 'has_partner' => true,
                'child_birth_years' => [now()->year - 13, now()->year - 10],
                'employment' => 'employed', 'income_pattern' => 'steady',
                'filing_status' => 'married_joint', 'federal_rate_pct' => 24, 'state_rate_pct' => 4.63,
            ],
        );
        RetirementPlan::query()->firstOrCreate(
            ['user_id' => $user->id],
            // No target: the demo user's is worked out from the spend figure
            // below, which is the shape a real user is in. A spend is seeded
            // because the whole retirement half of the app — the drawdown, the
            // health score, the deficit line — is dormant without one, and a
            // demo dataset that shows none of it demos nothing.
            [
                'birth_date' => '1988-03-14',
                'target_retirement_age' => 65,
                'target_amount' => null,
                'retirement_spend_monthly' => 5200,
            ],
        );
        // One account states its mix and lets the rate follow; the other carries
        // a typed rate and no mix. That is deliberately the *mixed* state, since
        // it is what every existing user's portfolio looks like the day the
        // allocation feature lands, and it is the state the accounts table has
        // to render legibly.
        RetirementAccount::query()->firstOrCreate(
            ['user_id' => $user->id, 'name' => '401(k)'],
            [
                'balance' => 145000, 'monthly_contribution' => 850, 'employer_match_monthly' => 425,
                'expected_return_pct' => null,
                'allocation' => ['stocks' => 80, 'bonds' => 15, 'cash' => 5],
            ],
        );
        // Funded by the To Retirement budget line, so the contribution slider
        // draws its Budgeted band. The 401(k) stays unlinked: a pre-tax payroll
        // deduction never reaches the income a budget can see.
        $roth = RetirementAccount::query()->firstOrCreate(
            ['user_id' => $user->id, 'name' => 'Roth IRA'],
            [
                'balance' => 38000, 'monthly_contribution' => 300, 'employer_match_monthly' => 0, 'expected_return_pct' => 7.5,
                'category_id' => $categories->firstWhere('name', 'To Retirement')->id,
            ],
        );
        $this->seedRetirementStrategies($user, $roth);

        $this->seedLedger($user, $categories->keyBy('name'));

        // The Emergency Fund goal tracks the Emergency Savings ledger account's balance.
        SavingsGoal::query()
            ->where('user_id', $user->id)->where('name', 'Emergency Fund')->first()
            ?->accounts()->syncWithoutDetaching(Account::query()
            ->where('user_id', $user->id)->where('name', 'Emergency Savings')->pluck('id'));

        // Each debt names the budget line that pays it, so the payment axis
        // reads a debt budget rather than counting the same minimums twice
        // (once as a budget line, once as a minimum nothing claims).
        $byName = $categories->keyBy('name');
        //
        // The Visa is also a card in the ledger, still being charged, with no
        // charges entered on the debt: the suggestion that leads the demo.
        $visa = DebtAccount::query()->updateOrCreate(
            ['user_id' => $user->id, 'name' => 'Visa'],
            [
                'balance' => self::VISA_OWED, 'apr_pct' => 21.99, 'minimum_payment' => 120,
                'category_id' => $byName['Credit Card Payments']->id,
                'account_id' => Account::query()->where('user_id', $user->id)->where('name', 'Visa')->value('id'),
            ],
        );
        // The car itself, so net worth counts what the loan bought.
        $car = Asset::query()->firstOrCreate(
            ['user_id' => $user->id, 'name' => 'Family Car'],
            ['kind' => AssetKind::Vehicle, 'value' => 19500],
        );
        DebtAccount::query()->updateOrCreate(
            ['user_id' => $user->id, 'name' => 'Car Loan'],
            ['balance' => 13500, 'apr_pct' => 5.9, 'minimum_payment' => 425, 'category_id' => $byName['Car Payment']->id, 'asset_id' => $car->id,
                // Paid on schedule: the demo's one debt that gets no extra.
                'regular_payment_only' => true],
        );
        DebtAccount::query()->updateOrCreate(
            ['user_id' => $user->id, 'name' => 'Balance Transfer Card'],
            [
                'balance' => 6000, 'apr_pct' => 26.99, 'minimum_payment' => 60,
                'promo_apr_pct' => 0, 'promo_ends_on' => now()->addMonths(9)->toDateString(),
                'pay_by_date' => now()->addMonths(9)->toDateString(),
                'category_id' => $byName['Credit Card Payments']->id,
            ],
        );

        $this->seedLifeInsurance($user, $year);
        $this->seedDebtPlans($user, $visa);
        $this->seedImportMemory($user, $byName);
        $this->seedDashboard($user, $byName['Groceries']);
        $this->seedHealthInsurance($user, $year);
        $this->seedGiving($user, $year, $byName['Charitable Giving'], $byName['Community Giving']);
        $this->seedBills($user, $byName);
    }

    /**
     * A plan that is a share of the budgeted income, split across two budget
     * lines, and three causes that run a little past it, so the Overview shows
     * the lines table, the over-plan state and both of its moves
     * (docs/giving-rules.md).
     */
    private function seedGiving(User $user, int $year, Category $line, Category $community): void
    {
        $plan = GivingPlan::query()->firstOrCreate(
            ['user_id' => $user->id, 'year' => $year],
            ['pool_amount' => 0, 'pool_source' => GivingPoolSource::IncomeShare,
                'pool_derivation' => ['pct' => 3, 'base' => 'budget']],
        );
        // 3% of the year's budgeted income, worked out here rather than through
        // GivingPoolAdvisor, which reads through the signed-in user a seeder lacks.
        $income = (float) Budget::query()->where('budgets.user_id', $user->id)->where('year', $year)
            ->join('categories', 'categories.id', '=', 'budgets.category_id')
            ->where('categories.cash_flow', CashFlow::Income->value)->sum('budgets.amount');
        $plan->update(['pool_amount' => $income > 0 ? round($income * 0.03, 2) : 1500]);

        GivingPlanLine::query()->firstOrCreate(
            ['giving_plan_id' => $plan->id, 'category_id' => $line->id],
            ['user_id' => $user->id, 'source' => GivingLineSource::Rest],
        );
        GivingPlanLine::query()->firstOrCreate(
            ['giving_plan_id' => $plan->id, 'category_id' => $community->id],
            ['user_id' => $user->id, 'source' => GivingLineSource::PlanShare, 'pct' => 40],
        );

        $causes = [
            ['Neighborhood Food Bank', GivingCauseKind::Charity, GivingAllocationMode::Amount, 50, GivingCadence::Monthly, $line->id],
            ['Community Fund', GivingCauseKind::Charity, GivingAllocationMode::Percent, 40, GivingCadence::Annual, $community->id],
            ['Library Building Fund', GivingCauseKind::Cause, GivingAllocationMode::Amount, 750, GivingCadence::Once, $line->id],
        ];
        foreach ($causes as $i => [$name, $kind, $mode, $value, $cadence, $lineId]) {
            $cause = GivingCause::query()->firstOrCreate(
                ['user_id' => $user->id, 'name' => $name],
                ['kind' => $kind, 'sort_order' => $i],
            );
            GivingAllocation::query()->firstOrCreate(
                ['giving_cause_id' => $cause->id, 'year' => $year],
                ['user_id' => $user->id, 'mode' => $mode, 'value' => $value, 'cadence' => $cadence, 'category_id' => $lineId],
            );
        }
    }

    /**
     * Three strategies beside the current course, and the milestones every
     * course counts, so the Overview's comparison table, its strategy series
     * and its milestone ticks all have something to draw.
     */
    /**
     * Bills on the household's own budget lines, one of nearly every frequency,
     * with the last date of each marked paid so none is waiting on an answer.
     * No random amounts: drawing one here would shift every figure seeded later.
     */
    private function seedBills(User $user, $categoriesByName): void
    {
        $bills = [
            // [name, category, amount, varies, frequency, days until the next one, note]
            ['Mortgage', 'Rent/Mortgage', 1850, false, BillFrequency::Monthly, 4, null],
            ['Electric and gas', 'Utilities', 185, true, BillFrequency::Monthly, 11, null],
            ['Internet', 'Utilities', 70, false, BillFrequency::Monthly, 16, 'Goes up to $85 when the two-year rate runs out.'],
            ['Water', 'Utilities', 65, true, BillFrequency::Bimonthly, 23, null],
            ['Car loan', 'Car Payment', 425, false, BillFrequency::Monthly, 8, null],
            ['Contact lenses', 'Medical & Dental', 120, false, BillFrequency::Quarterly, 41, null],
            ['Warehouse club', 'Groceries', 65, false, BillFrequency::Annual, 130, null],
            ['Meal kit', 'Groceries', 72, false, BillFrequency::Weekly, 3, null],
        ];

        foreach ($bills as [$name, $category, $amount, $varies, $frequency, $days, $note]) {
            $next = now()->startOfDay()->addDays($days);
            $last = $frequency->after($next, -1);

            $bill = Bill::query()->where('user_id', $user->id)->firstWhere('name', $name);
            if ($bill !== null) {
                continue;
            }

            $bill = new Bill([
                'name' => $name, 'amount' => $amount, 'amount_varies' => $varies, 'frequency' => $frequency,
                'category_id' => $categoriesByName[$category]->id, 'note' => $note,
            ]);
            $bill->forceFill([
                'user_id' => $user->id,
                'anchor_on' => $last,
                'paused_at' => $name === 'Meal kit' ? now()->subDays(20) : null,
            ])->save();

            if (! $bill->isPaused()) {
                $bill->dates()->make([
                    'due_on' => $last, 'status' => BillDateStatus::Paid, 'amount' => $amount, 'paid_on' => $last,
                ])->forceFill(['user_id' => $user->id])->save();
            }
        }
    }

    private function seedRetirementStrategies(User $user, RetirementAccount $roth): void
    {
        $k401 = RetirementAccount::query()->where('user_id', $user->id)->where('name', '401(k)')->first();

        RetirementStrategy::query()->firstOrCreate(
            ['user_id' => $user->id, 'name' => 'Steady and moderate'],
            ['risk_profile' => RiskProfile::Moderate, 'note' => 'The middle preset, at today\'s contributions.'],
        );
        $glide = RetirementStrategy::query()->firstOrCreate(
            ['user_id' => $user->id, 'name' => 'Save more, glide to bonds'],
            [
                'risk_profile' => RiskProfile::Custom,
                'allocation' => ['stocks' => 75, 'bonds' => 20, 'cash' => 5],
                'post_retirement_allocation' => ['stocks' => 40, 'bonds' => 50, 'cash' => 10],
                'monthly_contribution' => 1450,
                'note' => 'Put the budget\'s spare room into the Roth, and move to bonds near the end.',
            ],
        );
        RetirementStrategy::query()->firstOrCreate(
            ['user_id' => $user->id, 'name' => 'Retire at 62'],
            [
                'risk_profile' => RiskProfile::Aggressive, 'retirement_age' => 62, 'monthly_contribution' => 1900,
                'note' => 'What retiring three years early would take.',
            ],
        );

        // [strategy, type, anchor, offset, params, note]
        $milestones = [
            [null, 'income_stream', MilestoneAnchor::Age, 67, ['monthly_amount' => 2600, 'growth_pct' => 2], 'Social Security at full retirement age.'],
            [null, 'spend_change', MilestoneAnchor::Age, 78, ['mode' => 'share', 'share_pct' => 85], 'Travel winds down.'],
            [$glide->id, 'allocation_shift', MilestoneAnchor::Age, 60, [
                'from_account_id' => $k401->id, 'to_name' => 'Bond fund', 'to_return_pct' => 4, 'percent' => 30,
            ], 'Take some risk off the table five years out.'],
        ];
        foreach ($milestones as $sort => [$strategy, $type, $anchor, $offset, $params, $note]) {
            RetirementMilestone::query()->firstOrCreate(
                ['user_id' => $user->id, 'strategy_id' => $strategy, 'type' => $type],
                ['anchor' => $anchor, 'anchor_offset' => $offset, 'params' => $params, 'note' => $note, 'sort_order' => $sort],
            );
        }
    }

    /**
     * The current course spending the whole debt budget, two plans to compare
     * it with (shown on the payment axis too), and two balance readings per debt
     * so the Debts tab can say how far each has come. Both plans are trade-offs
     * rather than wins: one that beat the course by a tenth would be suggested.
     */
    private function seedDebtPlans(User $user, DebtAccount $visa): void
    {
        DebtPlanSetting::query()->updateOrCreate(
            ['user_id' => $user->id],
            ['strategy' => PayoffStrategy::Avalanche, 'monthly_pool' => 1000],
        );

        DebtPlan::query()->updateOrCreate(
            ['user_id' => $user->id, 'name' => 'Snowball, and $200 a month back'],
            ['strategy' => PayoffStrategy::Snowball, 'monthly_pool' => 800, 'note' => 'What easing off would cost.'],
        );
        $transfer = DebtPlan::query()->updateOrCreate(
            ['user_id' => $user->id, 'name' => 'Move the Visa to a 11.99% card'],
            ['strategy' => PayoffStrategy::Avalanche, 'monthly_pool' => 1000, 'note' => 'The fee eats most of what the lower rate saves.'],
        );
        DebtPlanAction::query()->firstOrCreate(
            ['plan_id' => $transfer->id, 'type' => 'balance_transfer'],
            [
                'user_id' => $user->id, 'sort_order' => 0,
                'params' => [
                    'from_debt_id' => $visa->id, 'name' => 'New 11.99% card', 'fee_pct' => 5,
                    'promo_months' => 12, 'promo_apr_pct' => 11.99, 'goto_apr_pct' => 24.99,
                ],
            ],
        );

        // What each debt owed six months ago: from the card's own ledger where
        // it has one, and otherwise today's balance with the payments since put
        // back, less the car loan's interest.
        $before = ['Balance Transfer Card' => 10080, 'Car Loan' => 15630];
        foreach (DebtAccount::query()->where('user_id', $user->id)->get() as $debt) {
            if ($debt->balanceReadings()->exists()) {
                continue;
            }
            $readOn = self::ledgerStart();
            (new DebtBalanceReading(['debt_account_id' => $debt->id]))->forceFill([
                'user_id' => $user->id, 'read_on' => $readOn->toDateString(),
                'balance' => $debt->account
                    ? round(-(float) $debt->account->starting_balance, 2)
                    : $before[$debt->name] ?? $debt->balance,
                'kind' => BalanceReadingKind::Baseline,
            ])->save();
            DebtBalanceReading::record($debt, BalanceReadingKind::Reported);
        }

        // The plan series ship with the page: a static demo cannot fetch them
        // when the toggle is flipped.
        $settings = UserSetting::query()->firstOrCreate(['user_id' => $user->id]);
        $settings->forceFill([
            'view_preferences' => ['debt.axis_plans' => true] + (array) $settings->view_preferences,
        ])->save();
    }

    /**
     * One payee rule and one remembered file name, so Settings → Import Memory
     * lists both and an import preview shows each tier resolving a row.
     */
    private function seedImportMemory(User $user, $categoriesByName): void
    {
        CategoryRule::query()->firstOrCreate(
            ['user_id' => $user->id, 'pattern' => 'Acme Corp'],
            ['category_id' => $categoriesByName['Paycheck']->id, 'match_field' => RuleMatchField::Payee, 'sort_order' => 0],
        );
        CategoryAlias::remember('Gas & Fuel', $categoriesByName['Fuel']->id, $user->id);
    }

    /**
     * Every widget type, so the dashboard shows the whole range rather than
     * the five defaults. Marked seeded so the first visit leaves it alone.
     */
    private function seedDashboard(User $user, Category $groceries): void
    {
        $settings = UserSetting::query()->firstOrCreate(['user_id' => $user->id]);
        if ($settings->dashboard_seeded_at !== null) {
            return;
        }

        $spotlights = [
            'account-spotlight' => ['account_id' => Account::query()->where('user_id', $user->id)->where('name', 'Everyday Checking')->value('id')],
            'savings-goal-spotlight' => ['savings_goal_id' => SavingsGoal::query()->where('user_id', $user->id)->where('name', 'Vacation')->value('id')],
            'category-spotlight' => ['category_id' => $groceries->id],
        ];
        $order = [
            'next-steps', 'budget-tracking', 'monthly-cash-flow', 'net-worth', 'savings-goals', 'debt-payoff',
            'retirement-health', 'life-insurance', 'account-spotlight', 'savings-goal-spotlight', 'category-spotlight',
        ];
        foreach ($order as $i => $type) {
            (new DashboardWidget(['type' => $type, 'settings' => $spotlights[$type] ?? null, 'sort_order' => $i]))
                ->forceFill(['user_id' => $user->id])->save();
        }

        $settings->forceFill(['dashboard_seeded_at' => now()])->save();
    }

    /**
     * Next year's open enrollment, rebuilt from the household spreadsheet the
     * health-insurance planner replaced (HIC2023): a PPO and an HSA-eligible
     * HDHP, four people, and the care the sheet estimated at its three levels.
     * Generic names rather than the sheet's own; each plan's terms entered once.
     * Beside them, a plan from the partner's employer and one coverage option
     * splitting the household across the two employers, so the coverage-option
     * and tier rules have something to show.
     *
     * Seeded whole on first run and left alone after, so a re-seed never
     * duplicates people or care rows a tester has since edited.
     */
    private function seedHealthInsurance(User $user, int $year): void
    {
        $comparison = HealthComparison::query()->firstOrCreate(
            ['user_id' => $user->id, 'name' => ($year + 1).' Open Enrollment (sample)'],
            [
                'plan_year' => $year + 1, 'federal_rate_pct' => 24, 'state_rate_pct' => 4.63,
                'fica_applies' => true, 'pay_periods' => PayFrequency::SemiMonthly,
                // Invested, so the multi-year chart grows the HSA at a stated mix.
                'hsa_allocation' => ['stocks' => 70, 'bonds' => 25, 'cash' => 5],
                'note' => 'Rebuilt from the household health-insurance spreadsheet.',
            ],
        );

        if (! $comparison->wasRecentlyCreated) {
            return;
        }

        $copay = fn (float $amount) => ['rule' => CostShareRule::Copay->value, 'copay' => $amount, 'coinsurance_pct' => null];
        $deductibleCopay = fn (float $amount) => ['rule' => CostShareRule::DeductibleThenCopay->value, 'copay' => $amount, 'coinsurance_pct' => null];

        $members = collect([['Owner', 'adult'], ['Partner', 'adult'], ['Child 1', 'child'], ['Child 2', 'child']])
            ->mapWithKeys(fn (array $person, int $i) => [
                $person[0] => HealthMember::query()->create([
                    'user_id' => $user->id, 'comparison_id' => $comparison->id, 'name' => $person[0], 'role' => $person[1], 'sort_order' => $i,
                ]),
            ]);

        // The sheet's premiums are the family tier; the other tiers are this
        // sample's own, so a split across employers has something to weigh.
        $ppo = HealthPlan::query()->create([
            'user_id' => $user->id, 'comparison_id' => $comparison->id, 'name' => 'PPO', 'plan_type' => HealthPlanType::Ppo,
            'sponsor_member_id' => $members['Owner']->id,
            'premium_per_period' => 150, 'premium_employee_spouse' => 310, 'premium_employee_children' => 285,
            'premium_family' => 405, 'spousal_surcharge_per_period' => 50, 'premium_pre_tax' => true, 'hsa_eligible' => false,
            'deductible_individual' => 500, 'deductible_family' => 1000, 'deductible_embedded' => true,
            'oop_max_individual' => 3500, 'oop_max_family' => 7000, 'coinsurance_pct' => 20,
            'oon_deductible_individual' => 5000, 'oon_deductible_family' => 10000,
            'oon_oop_max_individual' => 10000, 'oon_oop_max_family' => 20000, 'oon_coinsurance_pct' => 40,
            'fsa_kind' => FsaKind::General, 'fsa_election' => 500, 'sort_order' => 1,
            'note' => 'FSA carryover: check the plan document; none assumed.',
            'benefits' => HealthBenefits::fromArray([
                'primary_care' => $copay(20), 'specialist' => $copay(40), 'urgent_care' => $copay(75),
                'emergency_room' => $copay(250), 'mental_outpatient' => $copay(20),
                'rx_tier1_retail' => $copay(15), 'rx_tier2_retail' => $copay(45), 'rx_tier3_retail' => $copay(85),
                'rx_tier1_mail' => $copay(38), 'rx_tier2_mail' => $copay(113), 'rx_tier3_mail' => $copay(213),
            ])->toArray(),
        ]);

        HealthPlan::query()->create([
            'user_id' => $user->id, 'comparison_id' => $comparison->id, 'name' => 'HDHP', 'plan_type' => HealthPlanType::Hdhp,
            'sponsor_member_id' => $members['Owner']->id,
            'premium_per_period' => 120, 'premium_family' => 338, 'premium_pre_tax' => true, 'hsa_eligible' => true,
            'deductible_individual' => 3000, 'deductible_family' => 5600, 'deductible_embedded' => true,
            'oop_max_individual' => 3500, 'oop_max_family' => 7000, 'coinsurance_pct' => 0,
            'oon_deductible_individual' => 5000, 'oon_deductible_family' => 10000,
            'oon_oop_max_individual' => 10000, 'oon_oop_max_family' => 20000, 'oon_coinsurance_pct' => 20,
            'hsa_employee' => 6750, 'hsa_employer' => 1000, 'hsa_via_payroll' => true, 'sort_order' => 2,
            'benefits' => HealthBenefits::fromArray([
                'rx_tier1_retail' => $deductibleCopay(10), 'rx_tier2_retail' => $deductibleCopay(35), 'rx_tier3_retail' => $deductibleCopay(60),
                'rx_tier1_mail' => $deductibleCopay(25), 'rx_tier2_mail' => $deductibleCopay(88), 'rx_tier3_mail' => $deductibleCopay(150),
            ])->toArray(),
        ]);

        $partners = HealthPlan::query()->create([
            'user_id' => $user->id, 'comparison_id' => $comparison->id, 'name' => 'Partner\'s PPO', 'plan_type' => HealthPlanType::Ppo,
            'sponsor_member_id' => $members['Partner']->id,
            'premium_per_period' => 95, 'premium_employee_spouse' => 290, 'premium_employee_children' => 230,
            'premium_family' => 395, 'premium_pre_tax' => true, 'hsa_eligible' => false,
            'deductible_individual' => 750, 'deductible_family' => 1500, 'deductible_embedded' => true,
            'oop_max_individual' => 4000, 'oop_max_family' => 8000, 'coinsurance_pct' => 20, 'sort_order' => 3,
            'benefits' => HealthBenefits::fromArray([
                'primary_care' => $copay(25), 'specialist' => $copay(50), 'urgent_care' => $copay(75),
                'emergency_room' => $copay(300), 'mental_outpatient' => $copay(25),
                'rx_tier1_retail' => $copay(10), 'rx_tier2_retail' => $copay(40), 'rx_tier3_retail' => $copay(75),
            ])->toArray(),
        ]);

        $split = HealthCoverageOption::query()->create([
            'user_id' => $user->id, 'comparison_id' => $comparison->id, 'name' => 'Each on our own employer\'s plan', 'sort_order' => 0,
            'note' => 'The owner alone on the PPO; the partner and both children on the partner\'s plan.',
        ]);
        foreach (['Owner' => $ppo, 'Partner' => $partners, 'Child 1' => $partners, 'Child 2' => $partners] as $who => $plan) {
            HealthCoverageAssignment::query()->create([
                'user_id' => $user->id, 'option_id' => $split->id, 'member_id' => $members[$who]->id, 'plan_id' => $plan->id,
            ]);
        }

        // [who, name, service, billed each, low, medium, high, note]
        $needs = [
            ['Partner', 'Monthly prescription', HealthService::RxTier1Retail, 67.99, 12, 12, 12, null],
            ['Partner', 'Quarterly prescription', HealthService::RxTier2Retail, 58.59, 4, 4, 4, null],
            ['Partner', 'Lab tests', HealthService::DiagnosticTest, 400, 0, 1, 1, null],
            ['Partner', 'Imaging', HealthService::Imaging, 1500, 0, 0, 1, null],
            ['Partner', 'Office visits', HealthService::Specialist, 215, 0, 1, 2, null],
            ['Child 1', 'Office visits', HealthService::Specialist, 215, 0, 2, 2, null],
            ['Child 2', 'Office visits', HealthService::Specialist, 215, 0, 1, 1, null],
            ['Owner', 'Therapy', HealthService::MentalOutpatient, 150, 0, 0, 6, 'Only if it is needed; the high year assumes six sessions.'],
        ];
        foreach ($needs as $i => [$who, $name, $service, $cost, $low, $medium, $high, $note]) {
            $need = HealthCareNeed::query()->create([
                'user_id' => $user->id, 'member_id' => $members[$who]->id, 'name' => $name, 'service' => $service,
                'unit_cost' => $cost, 'low_count' => $low, 'medium_count' => $medium, 'high_count' => $high,
                'sort_order' => $i, 'note' => $note,
            ]);

            // The PPO's network bills imaging lower — one negotiated price to
            // show what an override looks like.
            if ($service === HealthService::Imaging) {
                HealthNeedPrice::query()->create(['user_id' => $user->id, 'need_id' => $need->id, 'plan_id' => $ppo->id, 'unit_cost' => 1250]);
            }
        }

        // One what-if, priced and given a yearly chance, so the Overview's
        // what-if table and its simulation both have something to read. The
        // prices are this sample household's, never a template's.
        HealthScenario::query()->create([
            'user_id' => $user->id, 'comparison_id' => $comparison->id, 'member_id' => $members['Child 1']->id,
            'name' => 'A broken arm', 'chance_pct' => 10, 'sort_order' => 0,
            'items' => [
                ['name' => 'Emergency room', 'service' => HealthService::EmergencyRoom->value, 'unit_cost' => 2400, 'count' => 1],
                ['name' => 'X-rays', 'service' => HealthService::DiagnosticTest->value, 'unit_cost' => 280, 'count' => 2],
                ['name' => 'Orthopedist visits', 'service' => HealthService::Specialist->value, 'unit_cost' => 215, 'count' => 3],
                ['name' => 'Physical therapy', 'service' => HealthService::RehabTherapy->value, 'unit_cost' => 140, 'count' => 6],
            ],
        ]);
    }

    /**
     * A needs analysis modeled on the household spreadsheet this feature
     * ports: costs at death + ongoing costs, offset by assets and the
     * surviving spouse's income, declining to self-insured near the end of
     * the horizon.
     */
    private function seedLifeInsurance(User $user, int $year): void
    {
        // Two insured people: a scenario counts only the policies on the person
        // it is about, which is the whole reason the demo has more than one.
        $owner = InsuredPerson::query()->firstOrCreate(['user_id' => $user->id, 'name' => 'Owner']);
        $partner = InsuredPerson::query()->firstOrCreate(['user_id' => $user->id, 'name' => 'Partner']);

        $scenario = InsuranceScenario::query()->firstOrCreate(
            ['user_id' => $user->id, 'name' => 'Primary Earner Protection'],
            [
                'insured_id' => $owner->id,
                'start_year' => $year, 'end_year' => $year + 40,
                'note' => 'Ported from the household needs-analysis spreadsheet.',
            ],
        );

        $items = [
            // Not a debt-advisor debt: the household pays the mortgage as the
            // Rent/Mortgage expense line, as the Add Debt modal recommends, and a
            // $285k balance there would sink the dashboard's net worth (which has
            // no home value to set against it). So the row amortizes itself.
            ['Home Mortgage Balance', InsuranceLineItemKind::Liability, 285000, 0, [
                'apr_pct' => 4.25, 'monthly_payment' => 1850,
                'note' => 'Payoff balance, amortized at 4.25% from the monthly mortgage payment.',
            ], []],
            ['Other Debts', InsuranceLineItemKind::Liability, 18000, 0, [
                'apr_pct' => 7.5, 'monthly_payment' => 300,
                'note' => 'Car loan and cards, amortized at a blended 7.5%.',
            ], []],
            ['Final Expenses', InsuranceLineItemKind::CostAtDeath, 14000, 2, [
                'note' => 'Funeral and estate settlement, 2% inflation.',
            ], []],
            ['Annual Living Expenses', InsuranceLineItemKind::OngoingCost, 76000, 2, [], [
                $year + 8 => [66000, 'Youngest leaves home — expenses step down.'],
                $year + 20 => [0, 'Spouse can draw retirement funds from here.'],
            ]],
            ['Health Insurance', InsuranceLineItemKind::OngoingCost, 8400, 5, [
                'end_year' => $year + 19,
                'note' => 'Marketplace coverage for the survivors, 5% medical inflation, until Medicare.',
            ], []],
            ['College Expenses', InsuranceLineItemKind::OngoingCost, 0, 0, [
                'note' => '2 years community college then 2 years university, tuition only.',
            ], [
                $year + 9 => [15000, 'Community college years.'],
                $year + 10 => 15000,
                $year + 11 => [35000, 'University years.'],
                $year + 12 => 35000,
                $year + 13 => 0,
            ]],
            ['Savings & Retirement', InsuranceLineItemKind::Asset, 0, 0, [
                'linked_type' => InsuranceLineItemLink::RetirementTotal,
                'note' => 'Projected value of every retirement account.',
            ], []],
            ['Sale of Home — Down Payment Proceeds', InsuranceLineItemKind::Asset, 100000, 0, [
                'note' => 'Sell the house, buy smaller and keep $100k of the equity.',
            ], []],
            ['Surviving Spouse Employment', InsuranceLineItemKind::AlternateIncome, 0, 2, [
                'end_year' => $year + 19,
                'note' => 'Until the spouse retires; after that the retirement accounts carry the household.',
            ], [
                $year + 1 => [39000, 'Returns to full-time work the year after.'],
            ]],
        ];

        foreach ($items as $sort => [$name, $kind, $base, $growth, $extra, $overrides]) {
            $item = InsuranceLineItem::query()->firstOrCreate(
                ['user_id' => $user->id, 'scenario_id' => $scenario->id, 'name' => $name],
                [
                    'kind' => $kind, 'base_amount' => $base, 'growth_pct' => $growth,
                    'sort_order' => $sort,
                ] + $extra,
            );

            foreach ($overrides as $overrideYear => $value) {
                [$amount, $note] = is_array($value) ? $value : [$value, null];
                $item->yearOverrides()->firstOrCreate(
                    ['year' => $overrideYear],
                    ['user_id' => $user->id, 'amount' => $amount, 'note' => $note],
                );
            }
        }

        // A ladder of plain term policies rather than one large policy or a
        // whole-life one: each rung lapses as the need it was bought for runs
        // out (the youngest leaving home, the last college bill, the mortgage),
        // which is the shape the need curve itself has. The current ladder
        // leaves a short window uncovered, so the Overview has a cliff to name;
        // the second plan adds the rung that closes it.
        $current = InsurancePolicyPlan::query()->firstOrCreate(
            ['user_id' => $user->id, 'name' => 'Current coverage'],
            ['note' => 'The term ladder in force today.'],
        );
        $extended = InsurancePolicyPlan::query()->firstOrCreate(
            ['user_id' => $user->id, 'name' => 'Extend the ladder'],
            ['note' => 'Today\'s ladder plus a 10-year rung for the years after the 20-year term lapses.'],
        );

        // [name, coverage, first year, last year, annual premium]
        $ladder = [
            ['20-Year Term', 400000, $year - 12, $year + 7, 520],
            ['15-Year Term', 300000, $year - 8, $year + 6, 330],
            ['10-Year Term', 400000, $year - 6, $year + 3, 290],
        ];
        foreach ([$current, $extended] as $plan) {
            foreach ($ladder as [$name, $coverage, $from, $to, $premium]) {
                InsurancePolicy::query()->firstOrCreate(
                    ['user_id' => $user->id, 'plan_id' => $plan->id, 'name' => $name],
                    [
                        'insured_id' => $owner->id, 'type' => InsurancePolicyType::Term, 'coverage_amount' => $coverage,
                        'start_year' => $from, 'end_year' => $to, 'annual_premium' => $premium,
                    ],
                );
            }
            InsurancePolicy::query()->firstOrCreate(
                ['user_id' => $user->id, 'plan_id' => $plan->id, 'name' => 'Partner 15-Year Term'],
                [
                    'insured_id' => $partner->id, 'type' => InsurancePolicyType::Term, 'coverage_amount' => 450000,
                    'start_year' => $year, 'end_year' => $year + 11, 'annual_premium' => 280,
                ],
            );
        }
        InsurancePolicy::query()->firstOrCreate(
            ['user_id' => $user->id, 'plan_id' => $extended->id, 'name' => 'New 10-Year Term'],
            [
                'insured_id' => $owner->id, 'type' => InsurancePolicyType::Term, 'coverage_amount' => 200000,
                'start_year' => $year, 'end_year' => $year + 9, 'annual_premium' => 190,
            ],
        );
        $scenario->update(['policy_plan_id' => $current->id]);

        // A slimmer second scenario to demo the switcher
        $spouse = InsuranceScenario::query()->firstOrCreate(
            ['user_id' => $user->id, 'name' => 'Spouse Income Protection'],
            ['insured_id' => $partner->id, 'start_year' => $year, 'end_year' => $year + 15, 'policy_plan_id' => $current->id],
        );
        foreach ([
            ['Final Expenses', InsuranceLineItemKind::CostAtDeath, 14000, 2],
            ['Childcare & Household Help', InsuranceLineItemKind::OngoingCost, 24000, 3],
            ['Savings', InsuranceLineItemKind::Asset, 82000, 7],
        ] as $sort => [$name, $kind, $base, $growth]) {
            InsuranceLineItem::query()->firstOrCreate(
                ['user_id' => $user->id, 'scenario_id' => $spouse->id, 'name' => $name],
                ['kind' => $kind, 'base_amount' => $base, 'growth_pct' => $growth, 'sort_order' => $sort],
            );
        }
    }

    /**
     * Checking and savings with transactions over the last two months, and the
     * Visa with six months of them (seedCards). Last month also has tracking
     * entries (seeded above with wobble), so its cells demo the variance hint;
     * the current month has none, so its cells demo ghost drafts. Idempotent
     * via the dedupe fingerprint.
     */
    private function seedLedger(User $user, $categoriesByName): void
    {
        $checking = Account::query()->firstOrCreate(
            ['user_id' => $user->id, 'name' => 'Everyday Checking'],
            [
                'type' => AccountType::Checking, 'institution' => 'First National',
                'starting_balance' => 7200, 'started_on' => self::ledgerStart()->toDateString(),
            ],
        );
        $savings = Account::query()->firstOrCreate(
            ['user_id' => $user->id, 'name' => 'Emergency Savings'],
            [
                'type' => AccountType::Savings, 'institution' => 'First National',
                'starting_balance' => 9000, 'started_on' => self::ledgerStart()->toDateString(),
            ],
        );

        $activity = [
            // The fixed lines at exactly what the worksheet tracks for them.
            [1, 'Acme Corp Payroll', 3200.00, 'Paycheck'],
            [15, 'Acme Corp Payroll', 3200.00, 'Paycheck'],
            [1, 'Hometown Mortgage', -1850.00, 'Rent/Mortgage'],
            [15, 'Metro Auto Finance', -425.00, 'Car Payment'],
            [3, 'Grocery Mart', -168.24, 'Groceries'],
            [10, 'Grocery Mart', -142.91, 'Groceries'],
            [17, 'Farmers Market', -63.75, 'Groceries'],
            [24, 'Grocery Mart', -155.40, 'Groceries'],
            [6, "Luigi's Trattoria", -84.50, 'Restaurants'],
            [13, 'Taco Palace', -32.80, 'Restaurants'],
            [8, 'Gas-N-Go', -52.10, 'Fuel'],
            [22, 'Gas-N-Go', -49.35, 'Fuel'],
            [12, 'City Power & Water', -304.87, 'Utilities'],
        ];

        foreach ([now()->subMonthNoOverflow()->startOfMonth(), now()->startOfMonth()] as $monthStart) {
            foreach ($activity as [$day, $payee, $amount, $categoryName]) {
                $date = $monthStart->copy()->day($day);
                if ($date->isFuture()) {
                    continue;
                }

                Transaction::query()->firstOrCreate(
                    [
                        'account_id' => $checking->id,
                        'fingerprint' => Transaction::fingerprintFor($date->toDateString(), $amount, $payee),
                    ],
                    [
                        'user_id' => $user->id, 'date' => $date->toDateString(),
                        'payee' => $payee, 'amount' => $amount,
                        'category_id' => $categoriesByName[$categoryName]->id,
                        'status' => TransactionStatus::Cleared,
                    ],
                );
            }

            // Monthly transfer to savings on the 1st, categorized so it feeds
            // the worksheet's Transfers section from the outflow leg
            $transferDate = $monthStart->copy()->day(1);
            $transferExists = Transaction::query()
                ->where('account_id', $checking->id)
                ->where('fingerprint', Transaction::fingerprintFor(
                    $transferDate->toDateString(), -800.00, 'Transfer to '.$savings->name,
                ))
                ->exists();
            if (! $transferDate->isFuture() && ! $transferExists) {
                app(TransferService::class)->create($checking, $savings, [
                    'date' => $transferDate->toDateString(), 'amount' => 800,
                    'category_id' => $categoriesByName['Transfer to Savings']->id,
                ]);
            }
        }

        $this->seedCards($user, $checking, $categoriesByName);
    }

    /**
     * Six months of both cards. The Visa carries the household's Pharmacy and
     * Medical & Dental at exactly what the worksheet tracks for them, and the
     * two payments add up to the Credit Card Payments line, so nothing here
     * disagrees with a tracked month. The other card is only a debt, so its
     * payment is an ordinary withdrawal.
     */
    private function seedCards(User $user, Account $checking, $categoriesByName): void
    {
        $card = Account::query()->firstOrCreate(
            ['user_id' => $user->id, 'name' => 'Visa'],
            [
                'type' => AccountType::CreditCard, 'institution' => 'First National',
                'starting_balance' => 0, 'started_on' => self::ledgerStart()->toDateString(),
            ],
        );
        $post = function (Account $account, Carbon $date, string $payee, float $amount, Category $category) use ($user) {
            Transaction::query()->firstOrCreate(
                ['account_id' => $account->id, 'fingerprint' => Transaction::fingerprintFor($date->toDateString(), $amount, $payee)],
                [
                    'user_id' => $user->id, 'date' => $date->toDateString(), 'payee' => $payee, 'amount' => $amount,
                    'category_id' => $category->id, 'status' => TransactionStatus::Cleared,
                ],
            );
        };

        foreach (range(6, 0) as $back) {
            $month = now()->startOfMonth()->subMonths($back);

            foreach ([['Pharmacy', 'Corner Pharmacy', 9], ['Medical & Dental', 'Family Health Clinic', 18]] as [$line, $payee, $day]) {
                $tracked = (float) TrackingEntry::query()->where('category_id', $categoriesByName[$line]->id)
                    ->where('year', $month->year)->where('month', $month->month)->value('amount');
                if ($tracked > 0) {
                    $post($card, $month->copy()->day($day), $payee, -$tracked, $categoriesByName[$line]);
                }
            }

            $payments = $categoriesByName['Credit Card Payments'];
            if (! $month->copy()->day(20)->isFuture()) {
                $post($checking, $month->copy()->day(20), 'Balance Transfer Card', -680.00, $payments);
            }
            $paidOn = $month->copy()->day(22);
            $paid = Transaction::query()->where('account_id', $checking->id)
                ->where('fingerprint', Transaction::fingerprintFor($paidOn->toDateString(), -320.00, 'Transfer to '.$card->name))
                ->exists();
            if (! $paidOn->isFuture() && ! $paid) {
                $leg = app(TransferService::class)->create($checking, $card, [
                    'date' => $paidOn->toDateString(), 'amount' => 320, 'category_id' => $payments->id,
                ]);
                // This month's is still on its way; the rest cleared long ago.
                if ($back > 0) {
                    Transaction::query()->whereKey([$leg->id, $leg->transfer_id])->update(['status' => TransactionStatus::Cleared]);
                }
            }
        }

        // Opened at whatever leaves it owing today what the debt says.
        $card->update(['starting_balance' => round(-self::VISA_OWED - (float) $card->transactions()->sum('amount'), 2)]);
    }

    /** The first day the ledger covers: six complete months, which is what the charge forecast reads. */
    private static function ledgerStart(): Carbon
    {
        return now()->startOfMonth()->subMonths(6);
    }
}
