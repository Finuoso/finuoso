<?php

use App\Enums\CashFlow;
use App\Enums\SpendingStyle;
use App\Models\BankConnection;
use App\Models\BillDate;
use App\Models\Budget;
use App\Models\BudgetItem;
use App\Models\DebtBalanceReading;
use App\Models\InsuranceYearOverride;
use App\Models\RemoteTransaction;
use App\Models\TrackingEntry;
use App\Models\Transaction;
use App\Models\TransactionSplit;

return [

    /*
    |--------------------------------------------------------------------------
    | Sample categories
    |--------------------------------------------------------------------------
    |
    | The one prebuilt set, offered by the "Set up categories" modal to a user
    | who has none — a whole budget skeleton to prune rather than a stub to
    | grow. A new account is created with *no* categories precisely so that
    | modal is what greets it; nothing is seeded at sign-up.
    |
    | Installed only when the user has zero categories, so nothing here ever
    | collides with what they already have; even so, every name must be
    | distinct, because `categories` is unique on (user_id, name) — hence
    | "Car Insurance"/"Health Insurance" rather than "Insurance" twice.
    | Authored order is preserved as sort_order within each group by
    | App\Services\CategorySetInstaller. Both name and group_name are max 40.
    |
    | **Groups are anchored to COICOP 2018**, the UN Statistics Division's
    | classification of household consumption expenditure *by purpose* — which
    | is what a budget category is. Each group names its division(s) below.
    |
    | The anchor is the point, not decoration. It means every row here has a
    | citable reason that has nothing to do with App\Support\Data\MerchantLexicon,
    | whose seventeen labels (App\Enums\MerchantLabel) are one synthetic
    | dataset's vocabulary and not a standard anyone published — so swapping
    | that data source cannot strand this list. The two answer different
    | questions: a merchant label says *what kind of business took the money*, a
    | category says *what purpose it served*, and they genuinely disagree —
    | Walmart is one merchant and a basket of groceries, clothing and a
    | lightbulb. `category_aliases` is the join between them, and the
    | merchant-category rule in docs/csv-import-rules.md is why it stays a join
    | rather than the two becoming one list.
    |
    | Income, Transfers, taxes and debt repayment sit *outside* COICOP, which
    | classifies consumption only. Their groups say so.
    |
    | Two rows are here for coverage rather than for COICOP, and saying so is
    | better than pretending otherwise: "Shopping" is a shop-type rather than a
    | purpose (COICOP splits it across 03 and 05), and "Transfer to Savings" is
    | named for a payment rail. Both exist so every merchant label has somewhere
    | plausible to land — the invariant tests/Unit/SampleCategoryCoverageTest.php
    | pins, and the alarm that fires if the merchant data is ever swapped for a
    | source carrying a label this set has no home for.
    |
    */

    'sample_categories' => [
        // Outside COICOP: it classifies consumption, not earnings.
        ['name' => 'Paycheck', 'group_name' => 'Income', 'cash_flow' => CashFlow::Income, 'show_as' => SpendingStyle::Fixed],
        ['name' => 'Bonus', 'group_name' => 'Income', 'cash_flow' => CashFlow::Income, 'show_as' => SpendingStyle::Variable],
        ['name' => 'Interest & Dividends', 'group_name' => 'Income', 'cash_flow' => CashFlow::Income, 'show_as' => SpendingStyle::Variable],
        ['name' => 'Other Income', 'group_name' => 'Income', 'cash_flow' => CashFlow::Income, 'show_as' => SpendingStyle::Variable],

        // COICOP 01 food and non-alcoholic beverages; 11 restaurants.
        ['name' => 'Groceries', 'group_name' => 'Food', 'cash_flow' => CashFlow::Expense, 'show_as' => SpendingStyle::Variable],
        ['name' => 'Restaurants', 'group_name' => 'Food', 'cash_flow' => CashFlow::Expense, 'show_as' => SpendingStyle::Discretionary],

        // COICOP 04 housing, water, electricity, gas; 08 information and communication.
        ['name' => 'Rent/Mortgage', 'group_name' => 'Housing & Utilities', 'cash_flow' => CashFlow::Expense, 'show_as' => SpendingStyle::Fixed],
        ['name' => 'Utilities', 'group_name' => 'Housing & Utilities', 'cash_flow' => CashFlow::Expense, 'show_as' => SpendingStyle::Variable],
        ['name' => 'Internet & Phone', 'group_name' => 'Housing & Utilities', 'cash_flow' => CashFlow::Expense, 'show_as' => SpendingStyle::Fixed],
        ['name' => 'Home Maintenance', 'group_name' => 'Housing & Utilities', 'cash_flow' => CashFlow::Expense, 'show_as' => SpendingStyle::Variable],

        // COICOP 03 clothing and footwear; 05 furnishings and household equipment.
        ['name' => 'Household Goods', 'group_name' => 'Household & Clothing', 'cash_flow' => CashFlow::Expense, 'show_as' => SpendingStyle::Variable],
        ['name' => 'Clothing', 'group_name' => 'Household & Clothing', 'cash_flow' => CashFlow::Expense, 'show_as' => SpendingStyle::Discretionary],
        ['name' => 'Shopping', 'group_name' => 'Household & Clothing', 'cash_flow' => CashFlow::Expense, 'show_as' => SpendingStyle::Discretionary],

        // COICOP 06 health.
        ['name' => 'Health Insurance', 'group_name' => 'Health', 'cash_flow' => CashFlow::Expense, 'show_as' => SpendingStyle::Fixed],
        ['name' => 'Medical & Dental', 'group_name' => 'Health', 'cash_flow' => CashFlow::Expense, 'show_as' => SpendingStyle::Variable],
        ['name' => 'Pharmacy', 'group_name' => 'Health', 'cash_flow' => CashFlow::Expense, 'show_as' => SpendingStyle::Variable],

        // COICOP 07 transport.
        ['name' => 'Car Payment', 'group_name' => 'Transportation', 'cash_flow' => CashFlow::Expense, 'show_as' => SpendingStyle::Fixed],
        ['name' => 'Fuel', 'group_name' => 'Transportation', 'cash_flow' => CashFlow::Expense, 'show_as' => SpendingStyle::Variable],
        ['name' => 'Car Insurance', 'group_name' => 'Transportation', 'cash_flow' => CashFlow::Expense, 'show_as' => SpendingStyle::Fixed],
        ['name' => 'Car Maintenance', 'group_name' => 'Transportation', 'cash_flow' => CashFlow::Expense, 'show_as' => SpendingStyle::Variable],
        ['name' => 'Public Transportation', 'group_name' => 'Transportation', 'cash_flow' => CashFlow::Expense, 'show_as' => SpendingStyle::Variable],

        // COICOP 09 recreation, sport and culture; 11 accommodation services.
        ['name' => 'Entertainment', 'group_name' => 'Recreation & Travel', 'cash_flow' => CashFlow::Expense, 'show_as' => SpendingStyle::Discretionary],
        ['name' => 'Subscriptions', 'group_name' => 'Recreation & Travel', 'cash_flow' => CashFlow::Expense, 'show_as' => SpendingStyle::Fixed],
        ['name' => 'Travel', 'group_name' => 'Recreation & Travel', 'cash_flow' => CashFlow::Expense, 'show_as' => SpendingStyle::Discretionary],

        // COICOP 10 education services.
        ['name' => 'Education', 'group_name' => 'Education', 'cash_flow' => CashFlow::Expense, 'show_as' => SpendingStyle::Variable],

        // COICOP 13.3 social protection, whose child care services are daycare,
        // nurseries and after-school care. Its own group rather than Personal
        // Care & Gifts (also division 13), where nobody would look for it.
        ['name' => 'Childcare', 'group_name' => 'Childcare', 'cash_flow' => CashFlow::Expense, 'show_as' => SpendingStyle::Fixed],

        // COICOP 12 covers the fees; repaying a debt is not consumption and is outside it.
        ['name' => 'Credit Cards', 'group_name' => 'Debt & Fees', 'cash_flow' => CashFlow::Expense, 'show_as' => SpendingStyle::Variable],
        ['name' => 'Student Loans', 'group_name' => 'Debt & Fees', 'cash_flow' => CashFlow::Expense, 'show_as' => SpendingStyle::Fixed],
        ['name' => 'Personal Loan', 'group_name' => 'Debt & Fees', 'cash_flow' => CashFlow::Expense, 'show_as' => SpendingStyle::Fixed],
        ['name' => 'Bank Fees', 'group_name' => 'Debt & Fees', 'cash_flow' => CashFlow::Expense, 'show_as' => SpendingStyle::Variable],

        // Outside COICOP: a tax is not consumption. The row is the set-aside for
        // tax nobody withholds (self-employed income, estimated payments), so it
        // moves with that income: Variable, not Fixed.
        ['name' => 'Taxes', 'group_name' => 'Taxes', 'cash_flow' => CashFlow::Expense, 'show_as' => SpendingStyle::Variable],

        // COICOP 13 personal care, social protection and miscellaneous.
        ['name' => 'Personal Care', 'group_name' => 'Personal Care & Gifts', 'cash_flow' => CashFlow::Expense, 'show_as' => SpendingStyle::Variable],
        ['name' => 'Gifts & Giving', 'group_name' => 'Personal Care & Gifts', 'cash_flow' => CashFlow::Expense, 'show_as' => SpendingStyle::Discretionary],

        // Outside COICOP: money moved to the user's own savings is not consumption.
        ['name' => 'Transfer to Savings', 'group_name' => 'Transfers', 'cash_flow' => CashFlow::Transfer, 'show_as' => SpendingStyle::Fixed],
        ['name' => 'To Retirement', 'group_name' => 'Transfers', 'cash_flow' => CashFlow::Transfer, 'show_as' => SpendingStyle::Fixed],
    ],

    /*
    |--------------------------------------------------------------------------
    | Tracking worksheet budget-variance thresholds
    |--------------------------------------------------------------------------
    |
    | How far a tracked month may run from its share of the year's budget
    | (annual ÷ 12) before the cell is tinted, as a percentage. Only the
    | unfavorable direction colors — see App\Services\BudgetVarianceService.
    | App-wide for now; per-user thresholds are on the roadmap.
    |
    | Warn starts at 15%, not 5%: ordinary month-to-month spending swings past
    | 5% almost always, so the lower threshold tinted most of the grid and the
    | color stopped carrying information.
    |
    */

    'budget_variance' => [
        'warn_pct' => 15,
        'alert_pct' => 25,
    ],

    /*
    |--------------------------------------------------------------------------
    | Budget Remaining warning band
    |--------------------------------------------------------------------------
    |
    | How close to zero the budget planner's Budget Remaining figure may come
    | before it tints amber rather than green. Negative is always red.
    |
    | Annual dollars, and compared against the *annual* figure whatever the
    | Amounts unit is set to, so switching between per-year and per-month never
    | changes a color: the tint is a property of the budget, not of how you
    | happen to be looking at it.
    |
    */

    'budget_remaining' => [
        'warn_within' => 200,
    ],

    /*
    |--------------------------------------------------------------------------
    | Guidance
    |--------------------------------------------------------------------------
    |
    | `cache_ttl` is how long one user's App\Guidance\GuidanceSnapshot stands
    | before the rules are run again, in seconds. Guidance is about slow-moving
    | facts — this year's budget, whether categories exist, how stale a goal is —
    | so five minutes is invisible in use while collapsing a whole browsing
    | session down to one evaluation.
    |
    | It is deliberately short rather than hours, and the reason is the
    | onboarding rules: a user who has just created their first budget must not
    | be told to create one for much longer. There is no write-side invalidation
    | (see the guidance cache rule in docs/guidance-framework.md for why that was rejected), so this
    | number *is* the staleness ceiling, and /guidance carries a Refresh button
    | for anyone who wants to skip the wait.
    |
    | `refresh_cooldown` is how long that button stays spent, in seconds. It
    | exists because recomputing is the expensive path and the button is the one
    | place a user can ask for it on demand.
    |
    | `widget_limit` caps the Next Steps dashboard widget. Uncapped it renders
    | every open nudge, which is fine at seven rules and a wall of cards at
    | forty; the overflow has somewhere to live now, so the widget links to it.
    |
    */

    'guidance' => [
        'cache_ttl' => 300,
        'refresh_cooldown' => 30,
        'widget_limit' => 3,
        // The adoption rules (debt-unplanned so far): how far back interest
        // charges are read, and the total below which they are not evidence.
        'adoption' => [
            'interest_months' => 3,
            'interest_floor' => 5.00,
            // savings-without-goal: a savings account below this is a float, not savings.
            'savings_floor' => 500.00,
        ],
        // bill-price-rose: a rise must be past both to be a new price.
        'bills' => ['rise_floor' => 0.50, 'rise_pct' => 2.0],
    ],

    /*
    |--------------------------------------------------------------------------
    | Sign-in prompts
    |--------------------------------------------------------------------------
    |
    | One-shot messages shown on the first page after a sign-in (app/Prompts/,
    | docs/prompt-rules.md) — not guidance, which is persistent. Off until
    | FINUOSO_PROMPTS_ENABLED, the bank-sync precedent, while 0.4 builds on it.
    | `remind_days` is how long "Remind me later" holds a prompt back;
    | `welcome_days` is how new an account must be to be welcomed, so an
    | account that predates the feature is not greeted as a stranger.
    |
    */

    'prompts' => [
        'enabled' => (bool) env('FINUOSO_PROMPTS_ENABLED', false),
        'remind_days' => 3,
        'welcome_days' => 14,
    ],

    /*
    |--------------------------------------------------------------------------
    | The email digest
    |--------------------------------------------------------------------------
    |
    | One email, at most one a week, gathering what guidance and the sign-in
    | prompts would have said to someone who has stopped signing in
    | (finuoso:send-digest, docs/prompt-rules.md's email section). Off until
    | FINUOSO_DIGEST_ENABLED, and the gate being off writes nothing at all, so
    | turning it on later starts clean (the ANNOUNCE_RELEASES rule).
    | `quiet_days` is how long since the last web sign-in or phone app use before
    | anyone is mailed: a reader who is here sees all of it already. 22, not a round
    | 30: someone who signs in on the 31st and then goes quiet still hears about
    | that month's tracking within the next month, not two months behind.
    |
    */

    'digest' => [
        'enabled' => (bool) env('FINUOSO_DIGEST_ENABLED', false),
        'quiet_days' => 22,
    ],

    /*
    |--------------------------------------------------------------------------
    | Retirement Monte Carlo
    |--------------------------------------------------------------------------
    |
    | `trials` is how many simulated futures one run of the Overview's fan
    | walks. A thousand is where the deciles stop visibly moving between runs
    | — and they are steadier than a raw thousand would be, because the trials
    | are drawn in antithetic pairs (App\Support\ReturnSequence::antithesis).
    | Raising it buys smoothness the reader cannot see, at a second a
    | thousand; the honest lever if a run ever feels slow is to lower it, not
    | to restructure the engine. Rounded down to an even number, since a pair
    | is the unit.
    |
    | `cache_ttl` can be generous because the key carries a fingerprint of
    | every input — accounts, milestones, both slider figures — so a stale
    | entry is never *found* rather than being found and needing eviction.
    | Unlike the guidance cache above, which is keyed by user alone and leans
    | on its TTL for freshness. An hour is really just a bound on how long a
    | question nobody is asking any more may sit in the cache table.
    |
    */

    'retirement' => [
        'monte_carlo' => [
            'trials' => 1000,
            'cache_ttl' => 3600,
        ],
    ],

    /*
    | The health-insurance simulation (HealthYearSimulator): every trial runs
    | the calculator once per plan, so a run costs trials × plans estimates.
    | Its answer is cached under a fingerprint of the whole comparison, which
    | is also its seed — the same comparison always gets the same odds.
    */
    'health' => [
        'simulation' => [
            'trials' => (int) env('FINUOSO_HEALTH_SIMULATION_TRIALS', 1000),
            'cache_ttl' => 3600,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Backfilling past years
    |--------------------------------------------------------------------------
    |
    | `horizon` is how many years back /backfill offers to fill in. Five,
    | because that is where the budget report stops distinguishing them:
    | resources/js/budget-report.js shades a past bar by `7 - yearsAgo` and
    | clamps at the lightest step, so a sixth year is drawn the same as the
    | fifth. Offering more would be offering work that changes nothing.
    |
    | `plausibility` is App\Services\HistoryPlausibilityService: how far an
    | entered figure may sit from what that category usually comes to before
    | the review step mentions it, as a ratio either side. Both directions,
    | unlike the budget-variance thresholds above — a figure far from your
    | own history is worth a second look whichever way it runs, because the
    | question is whether it is true rather than whether it is good.
    |
    | `min_reference` is the annual figure below which no flag is raised at
    | all: a category that costs $30 a year clears 2.5x on a rounding
    | difference, and the flag would be noise on the rows nobody cares about.
    |
    | `sufficient_ratio` is the share of categories that must already be
    | "fully entered" — data for all twelve months — before a year is hidden
    | from the hub's list. The hub exists to close gaps; once half a user's
    | categories already have a complete year, offering to "fill it in" is
    | noise rather than help.
    |
    */

    'backfill' => [
        'horizon' => 5,
        'sufficient_ratio' => 0.5,
        'plausibility' => [
            'low_ratio' => 0.4,
            'high_ratio' => 2.5,
            'min_reference' => 120,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Debt advisor
    |--------------------------------------------------------------------------
    |
    | `charge_window_months` is how many *complete* calendar months
    | App\Services\CardChargeObserver averages a linked card's new charges over.
    | Six, which spans a quarter's worth of lumpy spending without reaching so
    | far back that it describes a life the user has since changed. The current
    | partial month is always excluded — reading three weeks as a month
    | understates the figure, and for a debt tool that is the direction of error
    | that matters (the partial-year trap RetirementSpendEstimator documents).
    |
    | `transactor_cycle_multiple` is how many months of its own spending a card
    | may still owe and still count as one the user clears every cycle. Someone
    | who charges $400 and pays it off each month ends the window owing about
    | $400; modeling charges for them can only ever report "never pays off",
    | which is true and useless, so the observer declines and says why. One and
    | a half rather than exactly one because a statement cycle straddles a month
    | boundary — a card paid in full on the 5th still shows a month's spending
    | plus a few days on the 30th. Note this is deliberately *not* a test on the
    | balance being flat: a balance sitting at $3,000 and not moving is a
    | revolver, and "these payments never clear this card" is the plain truth
    | about that account and worth saying.
    |
    | `charge_drift_ratio` is how far a stored charge figure may sit from a
    | fresh observation before `debt-charges-drifted` mentions it, either
    | direction — the figure is wrong in both, and someone who cut their
    | spending wants the credit as much as someone who did not wants the
    | warning.
    |
    | `min_meaningful_charge` is the monthly figure below which none of this
    | speaks at all: a card seeing $8 a month is not a card being charged on,
    | and every rule and control here would be noise on it.
    |
    */

    'debt' => [
        // How long a debt's hand-typed figures may stand before
        // `debt-balances-stale` mentions them. Three months rather than the
        // twelve the retirement balances get: a statement arrives monthly and a
        // payoff date compounds from the balance, so a year is three quarters
        // of the drift gone unnoticed.
        'balance_stale_months' => 3,
        'charge_window_months' => 6,
        'transactor_cycle_multiple' => 1.5,
        'charge_drift_ratio' => 0.25,
        'min_meaningful_charge' => 25,
    ],

    'savings' => [
        // How long a dated manual goal's saved-so-far may stand before
        // `goal-balance-stale` mentions it. Twice the debts' three months: a
        // goal's figure feeds its own progress and status, not a compounding
        // payoff date.
        'balance_stale_months' => 6,
        // How many months of expenses an emergency fund should cover for someone
        // whose pay varies: the top of the usual three-to-six-month advice.
        // `emergency-fund-variable-income` speaks below it.
        'variable_income_months' => 6,
    ],

    /*
    |--------------------------------------------------------------------------
    | Recurring charges in a budget line
    |--------------------------------------------------------------------------
    |
    | What App\Services\RecurringChargeObserver reads when it lists the
    | repeating charges a budget line is made of.
    |
    | `window_months` is how far back the ledger is read. Fifteen rather than
    | twelve so a once-a-year bill can be seen twice, which is the only
    | evidence it can offer of being annual at all.
    |
    | `max_per_line` caps what one line reports, largest yearly cost first —
    | the itemize popup is a short list, and the batch write behind it takes
    | 25 items.
    |
    | What each cadence *is* (the gap bands) is in App\Enums\ChargeCadence.
    |
    */

    'recurring_charges' => [
        'window_months' => 15,
        'max_per_line' => 12,
    ],

    /*
    |--------------------------------------------------------------------------
    | Category dropdown group separator
    |--------------------------------------------------------------------------
    |
    | A <select> cannot nest optgroups, so the cash-flow section and the
    | category group share one label: "Cash Out · Housing". Rendered by
    | resources/views/components/category-options.blade.php and rebuilt in the
    | browser by resources/js/import-preview.js when a category is created
    | inline — both read this value, and they have to agree on it or the JS
    | stops finding the optgroup it should append to.
    |
    */

    'category_option_separator' => ' · ',

    /*
    |--------------------------------------------------------------------------
    | Searchable category pickers
    |--------------------------------------------------------------------------
    |
    | A filter box over every category <select> (resources/js/category-search.js),
    | drawn from the select's own options and writing back to it. Off means the
    | browser's own dropdown everywhere. The panel also stands down on its own
    | for a touch screen, a short list, or an error. The category search rule in
    | docs/frontend-rules.md.
    |
    */

    'category_search' => (bool) env('FINUOSO_CATEGORY_SEARCH', true),

    /*
    |--------------------------------------------------------------------------
    | Optional tools (modules)
    |--------------------------------------------------------------------------
    |
    | Which optional planning tools this instance offers its users — the operator
    | half of the two-layer rule in docs/module-rules.md. Each user then turns on
    | the ones they want from Settings → Tools. Unset or blank offers every
    | module; otherwise a comma list of keys (`life-insurance,health-insurance`),
    | and `none` offers nothing. A tool left out is off for everyone, its data
    | untouched, so adding it back restores each user's own choice.
    |
    */

    'modules' => [
        'offered' => (function (): ?array {
            $raw = trim((string) env('FINUOSO_MODULES', ''));

            if ($raw === '') {
                return null;
            }

            if (strtolower($raw) === 'none') {
                return [];
            }

            return array_values(array_filter(array_map('trim', explode(',', $raw))));
        })(),
    ],

    /*
    |--------------------------------------------------------------------------
    | Landing pages
    |--------------------------------------------------------------------------
    |
    | The curated list a user may pick from on Settings → General. `/` resolves
    | the choice (see SettingsController::home), and every post-authentication
    | redirect points at `/` rather than a fixed page — fortify.home, the
    | Socialite callback, the invite accept, and the passkey login script.
    |
    | `requires_accounts` marks a page that disappears when a user turns the
    | Accounts feature off; UserSetting::landingRoute() falls back to the
    | dashboard rather than sending them to a route that now 404s.
    |
    */

    'landing_pages' => [
        'dashboard' => ['label' => 'Dashboard', 'route' => 'dashboard'],
        'budget' => ['label' => 'Budget Planner', 'route' => 'budget.index'],
        'tracking' => ['label' => 'Tracking Worksheet', 'route' => 'tracking.index'],
        'report' => ['label' => 'Budget Report', 'route' => 'reports.budget'],
        'accounts' => ['label' => 'Accounts', 'route' => 'accounts.index', 'requires_accounts' => true],
        'savings-goals' => ['label' => 'Savings Goals', 'route' => 'savings-goals.index'],
        'debt-advisor' => ['label' => 'Debt Advisor', 'route' => 'debt-advisor'],
        'retirement' => ['label' => 'Retirement', 'route' => 'retirement.index'],
    ],

    /*
    |--------------------------------------------------------------------------
    | Account access and extension slots
    |--------------------------------------------------------------------------
    |
    | Empty on every install that adds nothing. An operator's own package fills
    | them from its service provider; docs/access-rules.md is the contract.
    |
    | `access.always_open` names the routes (patterns allowed, as routeIs takes
    | them) that a read-only account may still write to: the exits. Signing out,
    | securing the account and closing it stay in core so that nothing a package
    | adds can stand between an owner and leaving, which includes stopping an
    | email and withdrawing a bank connection. So do the two calls a page makes
    | for itself (staying signed in, saying its timezone). The data export is a
    | GET and needs no entry. A package appends its own routes, such as its billing pages.
    |
    | `extensions.banners` lists views drawn under the demo banner on every
    | signed-in page; `extensions.settings_tabs` lists extra Settings tabs, each
    | ['route' => name, 'label' => text], placed before About.
    |
    */

    'access' => [
        'always_open' => [
            'logout',
            'session.keep-alive',
            'password.confirm.store',
            'user-password.update',
            'two-factor.*',
            'passkey.*',
            'settings.security.*',
            'settings.appearance.update',
            'settings.view-preference.update',
            'settings.timezone.detect',
            'guidance.update',
            'guidance.refresh',
            'api.guidance.update',
            'api.connection.destroy',
            'prompts.update',
            'email.unsubscribe.update',
            'bank-connections.destroy',
            'settings.data.destroy',
        ],
    ],

    'extensions' => [
        'banners' => [],
        'settings_tabs' => [],
    ],

    /*
    |--------------------------------------------------------------------------
    | About page
    |--------------------------------------------------------------------------
    |
    | Everything Settings → About renders. Links with an empty URL are skipped,
    | so the policy entries can sit here as placeholders without becoming dead
    | links before the documents exist.
    |
    | `version` is the version this code is on its way to, never the last one
    | that shipped. A release commit sets it to X.Y.Z and is tagged vX.Y.Z; the
    | next commit on that branch sets the release after it with `-dev` on it:
    | master to the next minor (0.5.0-dev), a patch line to its next patch
    | (0.4.4-dev). So a build between releases says which release it is heading
    | for rather than passing as the last one, and semver sorts it before that
    | release, which is what ReleaseObligationsTest's version_compare relies on.
    | Not `-beta`: `beta` below is the 0.x badge, a different fact. A `-dev`
    | version has no changelog entry, so it announces nothing.
    |
    | `changelog` holds the latest release's notes and no others, as a list of one
    | ['version', 'notes' => [...]] entry. It is there for the release email
    | (App\Console\Commands\AnnounceRelease), not for a page. The history is CHANGELOG.md, which
    | About links: a release commit adds its section there and replaces the entry
    | here with the same notes, and ChangelogTest checks that the two match.
    |
    | Deliberately undated. What a reader wants from the notes is what changed
    | in the version they are on; a date only invites them to measure how long
    | ago that was, which is a fact about the project rather than about them.
    |
    */

    /*
    |--------------------------------------------------------------------------
    | Demo snapshot
    |--------------------------------------------------------------------------
    |
    | Demo mode: on only while the app is being rendered into a static,
    | read-only snapshot of sample data. It switches the views over — a banner,
    | no sign-out, no Security or Your-data tabs, no idle-session timer — and
    | sets `data-demo` on <body>, which is what resources/js/demo.js and the
    | apiFetch shim in resources/js/api.js key off: every control that would
    | write is locked and every request is answered from the snapshot's files.
    | Never set it on a real install.
    |
    */

    'demo' => [
        'snapshot' => (bool) env('FINUOSO_DEMO_SNAPSHOT', false),
        // Where the banner's "About Finuoso" link goes; no link when unset.
        'home_url' => env('FINUOSO_DEMO_HOME_URL'),
    ],

    'about' => [
        'version' => env('APP_VERSION', '0.6.0-dev'),
        // The Beta badge on About and the invitation's "in beta" paragraph.
        // On through every 0.x release, released or not; 1.0.0 turns it off.
        'beta' => true,

        // The "Source Code" link in the page and mail footers and on About,
        // resolved by App\Support\SourceCode. source_url is the operator's:
        // anyone serving changed code must point it at their own source (the
        // AGPL's section 13). source_ref is the image's, set by release.yml's
        // build to the tag or commit it built; never set it by hand.
        'source_url' => env('FINUOSO_SOURCE_URL', ''),
        'source_ref' => env('FINUOSO_SOURCE_REF', ''),

        // The first two default to the documents this app serves itself
        // (resources/legal/*.md, App\Http\Controllers\LegalController), so the
        // About page and the footer link them with no configuration at all —
        // which is what stops "publish a privacy policy" being a deploy-time
        // chore that never happens. A deployment with its own document points the
        // env var at it instead. Relative paths on purpose: these are baked in by
        // `config:cache`, and an absolute URL would freeze the wrong host into
        // the image.
        //
        // Support stays empty, because there is no honest default for it: it is
        // an inbox or a helpdesk that only the operator has. An unset link
        // renders as nothing rather than as a dead one.
        'links' => [
            ['label' => 'Privacy policy', 'url' => env('FINUOSO_PRIVACY_URL', '/privacy')],
            ['label' => 'Terms of service', 'url' => env('FINUOSO_TERMS_URL', '/terms')],
            ['label' => 'Support', 'url' => env('FINUOSO_SUPPORT_URL', '')],
        ],

        /*
        | An address a *locked-out* reader can use, rendered into the privacy
        | policy's "Getting in touch" section.
        |
        | Separate from the Support link above, and not a duplicate of it: that
        | one is a URL in a footer, reachable only from inside a page somebody
        | has already loaded. This is the one the privacy policy promises, and
        | the whole point of it is that every other route — Settings → Your
        | data, the feedback modal — sits behind authentication and so fails the
        | reader most likely to need it.
        |
        | Blank by default, the convention every operator-shaped setting here
        | follows, and the policy says so in as many words rather than rendering
        | a gap. Set it before inviting anybody who is not known personally.
        */
        'support_contact' => env('FINUOSO_SUPPORT_CONTACT', ''),

        /*
        | Who runs this instance — a person or a company — named once at the
        | top of the privacy policy and the terms, which call them "the
        | operator" everywhere after that.
        |
        | Deliberately not the software's copyright holder, which the footer
        | names and which is the same on every install: a self-hoster runs
        | Finuoso without becoming Finuoso Labs, LLC, and their readers'
        | agreement is with them. Blank by default for the support_contact
        | reason, and the documents say so rather than leave the party unnamed.
        */
        'operator_name' => env('FINUOSO_OPERATOR_NAME', ''),

        /*
        | Two more facts about one instance that the terms cannot know, each
        | rendering its own section of /terms and nothing at all while blank —
        | silence being what the terms said about both before they existed.
        |
        | governing_law: the jurisdiction, written to follow "the laws of", e.g.
        | "the State of Illinois".
        |
        | fees: which preset paragraph the Fees section carries. `free` says the
        | instance costs nothing and nothing is charged without agreement;
        | `grandfathered` says it is free today, that paid plans may come, and
        | that an account opened before they begin keeps a free plan. Any other
        | value renders nothing. There are no more of these to add: anything else
        | an operator charges or promises is their own `fees.md`, below, which
        | wins over a preset.
        */
        'governing_law' => env('FINUOSO_GOVERNING_LAW', ''),
        'fees' => env('FINUOSO_TERMS_FEES', ''),

        /*
        | A directory of the operator's own sections for the two documents, as
        | this container sees it: `fees.md` is the terms' Fees section, and
        | `hosting.md` is the privacy policy's account of how this server is run.
        | Each is optional, holds the text below its heading, and opens with the
        | same `updated:` block the bundled documents do. Blank reads none.
        |
        | They are files rather than settings because they are prose, and outside
        | the image because they are one operator's agreement with their users: a
        | price or a backup promise is not the software's to state, and changing
        | one should not need a release.
        */
        'legal_path' => env('FINUOSO_LEGAL_PATH', ''),

        'changelog' => [
            [
                'version' => '0.5.0',
                'notes' => [
                    'Your Situation, in the menu under your name, keeps the facts several tools share, such as your household, your work and your taxes, so each is asked once. All of it is optional, and Don\'t ask stops a question coming up.',
                    'You can restore an export into a new, empty account, from Settings → Your data. You see what the file holds before anything is written.',
                    'Some suggestions can now do the job for you: close out a debt you have paid off, use the charges Finuoso measured on a card, or add a dashboard widget that suits what you track.',
                    'Net worth and retirement figures are more accurate, so yours may change. A credit card linked to its debt now counts once in your net worth, and so does an investment account you link to the retirement planner. If you have used the retirement spending worksheet, open it again and check your figures.',
                    'Importing older transactions from a file no longer changes an account\'s balance today. If an earlier import already threw one off, choose "Doesn\'t match your bank?" on its ledger and enter the bank\'s figure. No transactions change.',
                    'Budget reports now go by the months you have tracked: monthly averages, Net Cash Flow, Biggest Movers and the yearly gauge leave out months with nothing entered, and the Year-End Forecast no longer reads the month under way as a finished one. Your figures may change.',
                    'The privacy policy and terms have changed, so please read both again; they are linked at the foot of every page. If you have a bank connected, its card on the Accounts page asks you to review and agree to how your bank data is used. It keeps syncing in the meantime.',
                    'Fixes and polish: a category can be marked as paid a few times a year, loans have their own account type, debt dates no longer skip a short month, card payments from your bank are no longer mistaken for transfers to savings, and security updates.',
                ],
            ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Operator alerts
    |--------------------------------------------------------------------------
    |
    | Where App\Listeners\AlertOnFailedJob mails when a queued job exhausts its
    | retries. Invitations and password resets are both queued, so a silent
    | queue failure locks people out of their accounts with nothing to see.
    |
    | Leave blank to log only — the listener always writes the failure to the
    | log first, and mail is the addition rather than the record. Point it at a
    | mailbox this application does not serve: an alert about broken mail that
    | is itself delivered by the broken mail path tells you nothing.
    |
    */

    /*
    | The same mailbox also receives App\Listeners\AlertOnAuthAnomaly, which
    | watches the events behind storage/logs/auth.log. A lockout always alerts;
    | loose failures alert once they cross `failed_threshold` inside
    | `window_minutes`. The cooldown is what makes this survivable during an
    | actual attack: without it a sustained run would send one email per attempt.
    | It is per source address, so a second attacker is still heard immediately.
    | One account reaching `limits.login_per_account_per_hour` also alerts, once
    | an hour per account, and its mail shares `max_mails_per_hour`.
    |
    | fail2ban bans these addresses at the firewall (the hosting operator's fail2ban jails); this
    | is the half that tells a human it happened. Set the threshold below the
    | jail's maxretry so the alert arrives before the ban ends the evidence.
    */

    /*
    | `honey_emails` are the addresses of honey accounts — real `users` rows that
    | nobody uses, whose address appears nowhere except that table. So any sign-in
    | attempt on one means the table has been read, and
    | App\Listeners\AlertOnHoneyAccount alerts on the first touch, with no
    | threshold. Create the row with `finuoso:honey-account`, then list its address
    | here. The address must never be committed anywhere, including this file's
    | default, which is why the value lives only in the host's .env. Blank means
    | the tripwire is off. See the hosting operator's tripwire notes.
    */

    'alerts' => [
        'email' => env('ALERT_EMAIL', ''),
        'auth' => [
            'failed_threshold' => (int) env('AUTH_ALERT_THRESHOLD', 10),
            'window_minutes' => (int) env('AUTH_ALERT_WINDOW', 15),
            'cooldown_minutes' => (int) env('AUTH_ALERT_COOLDOWN', 60),
            // Alert emails an hour from every address together. The cooldown
            // above is per address, which rotating addresses walks around.
            'max_mails_per_hour' => (int) env('AUTH_ALERT_MAX_PER_HOUR', 6),
        ],
        // Unhandled errors on a page (App\Listeners\AlertOnError). One mail per
        // spot per cooldown, and a cap across all spots. Counted in the file
        // cache, never the default store, which is the database on a stock
        // install and so fails in the one outage this must still report.
        'errors' => [
            'cooldown_minutes' => (int) env('ERROR_ALERT_COOLDOWN', 60),
            'max_mails_per_hour' => (int) env('ERROR_ALERT_MAX_PER_HOUR', 6),
            'cache_store' => env('ERROR_ALERT_CACHE', 'file'),
        ],
        'honey_emails' => array_values(array_filter(array_map(
            fn (string $address) => strtolower(trim($address)),
            explode(',', (string) env('ALERT_HONEY_EMAILS', '')),
        ))),
    ],

    /*
    |--------------------------------------------------------------------------
    | Operator status reporting
    |--------------------------------------------------------------------------
    |
    | The admin-only /settings/status page and the `finuoso:status` command —
    | see docs/status-reporting.md. Both read App\Services\StatusReporter.
    |
    | `digest_enabled` gates the scheduled daily email only; the page and the
    | bare command are always available to an admin. It is off by default so a
    | self-hoster who has not configured a mailbox gets nothing rather than a
    | daily failure, and the mail goes to `alerts.email` above — the same
    | operator mailbox, since a digest is the same kind of message as an alert.
    |
    | `cache_ttl` is short on purpose. Unlike the guidance snapshot, staleness
    | here would actively mislead, so this exists only to stop a browser reload
    | re-running information_schema on a shared vCPU. Set 0 to disable.
    |
    | `limits` are the ceilings each watched figure is compared against, and
    | they are config because every one is a fact about *this* deployment —
    | a 2 GB Linode with a 256M buffer pool. How close is too close (75% and
    | 90%) is not here: that is a property of how a person reads a bar, and it
    | lives as constants in App\Support\LimitWatch.
    |
    */

    'status' => [
        'digest_enabled' => (bool) env('STATUS_DIGEST', false),
        'cache_ttl' => (int) env('STATUS_CACHE_TTL', 60),
        // Rows per encrypted column the key check decrypts (App\Services\KeyRingAudit).
        // A sample, newest first: a key change shows in the newest rows first,
        // and finuoso:rotate-key reads every row when it matters.
        'key_sample' => (int) env('STATUS_KEY_SAMPLE', 25),
        'limits' => [
            // Percent. Below this, reads are reaching disk often enough to
            // notice on a host whose disk is shared.
            'hit_rate_floor' => (float) env('STATUS_HIT_RATE_FLOOR', 99),
            // Rows in failed_jobs. Not zero: one failure is a thing that
            // happened, a hundred is a thing that is happening.
            'failed_jobs' => (int) env('STATUS_FAILED_JOBS_LIMIT', 100),
            // Rows in jobs. The queue worker clears a healthy backlog in
            // seconds, so a standing figure this size means it is not running.
            'jobs_pending' => (int) env('STATUS_JOBS_PENDING_LIMIT', 50),
            // Both default to 0, which LimitWatch reads as "no ceiling" — these
            // two are reported as a trend rather than against a limit, because
            // what is too many depends entirely on how many users there are.
            'sessions_rows' => (int) env('STATUS_SESSIONS_LIMIT', 0),
            'cache_rows' => (int) env('STATUS_CACHE_ROWS_LIMIT', 0),
        ],

        /*
        | The backup sidecar's heartbeat. docker-compose.prod.yml's `backup`
        | service writes a small JSON file into the `backup-state` volume, which
        | is mounted read-only into app/queue/scheduler; App\Services\BackupInspector
        | reads it and the status page and the digest report it. Nothing here is
        | measured by this application — see docs/backup-rules.md.
        |
        | A blank `state_path` is the off switch, and it is off by default the
        | same way ALERT_EMAIL, STATUS_DIGEST and ANNOUNCE_RELEASES are: a fresh
        | clone, the dev container and the whole test suite must report nothing
        | rather than warn about a sidecar they were never meant to have. Setting
        | it is this deployment DECLARING that it backs up, after which silence
        | is an error and every surface says so out loud.
        |
        | The ceilings are config for the reason the ones above are: each is a
        | fact about this deployment's schedule (one dump a night, one drill a
        | week), not a property of how a human reads a bar.
        */
        'backup' => [
            'state_path' => env('BACKUP_STATE_FILE', ''),
            // One missed night. Not 24 — a healthy reading taken shortly before
            // tonight's run is already nearly a day old.
            'max_age_hours' => (int) env('BACKUP_MAX_AGE_HOURS', 48),
            // A weekly drill, plus a day of drift and a day to run in.
            'verify_max_age_days' => (int) env('BACKUP_VERIFY_MAX_AGE_DAYS', 9),
        ],
    ],

    /*
    | Follow-ups — the things applying a plan or a strategy leaves the user to do
    | out in the world (App\Enactment, docs/enactment-rules.md).
    |
    | `stale_after_days` is how long EnactmentStaleRule waits before saying
    | anything. Somebody who applied a plan this morning is quite possibly on the
    | phone about it, and a nudge then would be the app talking over them. It is
    | config rather than a constant because it is a judgment about how long is
    | too long, which is exactly the kind of number the guidance catalog asks
    | to be tunable.
    */

    'enactment' => [
        'stale_after_days' => (int) env('ENACTMENT_STALE_AFTER_DAYS', 7),
    ],

    /*
    | Where the navbar's Feedback modal (App\Http\Controllers\FeedbackController)
    | sends what a user types. A separate mailbox from `alerts.email` on purpose —
    | feedback and security alerts are different concerns and may end up read by
    | different people.
    */

    'feedback' => [
        'email' => env('FEEDBACK_EMAIL', ''),
    ],

    /*
    | Whether a healthy deploy mails this version's `about.changelog` notes to every
    | user (App\Console\Commands\AnnounceRelease, run from docker/deploy.sh).
    |
    | Off by default, and set only in production's .env. The test environment
    | deploys a sha-<short> build on every push to master, so an ungated command
    | there would mail its users several times a day; a fresh clone and the dev
    | container should likewise never send anything nobody asked for. With it off
    | the command still reports what it *would* send, and deliberately records
    | nothing — a row written while the gate was off would mean turning it on later
    | never sends that version at all.
    */

    'release_notes' => [
        'announce' => (bool) env('ANNOUNCE_RELEASES', false),
    ],

    /*
    |--------------------------------------------------------------------------
    | Ceilings on the endpoints that cost real CPU
    |--------------------------------------------------------------------------
    |
    | These are facts about *this* deployment — 1 vCPU — in the way
    | `status.limits` above is, not judgements about how a person reads a page.
    | Both sit under the 300/min `web` backstop rather than replacing it.
    |
    | Two numbers because there are two kinds of expensive, and the distinction
    | is the rule: a *button* whose answer is expensive gets a tight budget,
    | because pressing it faster than this is not reading; a *page* that is
    | expensive gets a ceiling loose enough to be invisible to a reader and
    | tight enough to stop a loop. A cooldown on a page would break the back
    | button and break "change a setting and look again", which is most of what
    | either page is for.
    |
    | `simulation_per_minute` is priced off the trial count above: one run is a
    | thousand full-horizon walks, so six of them caps one user near a tenth of
    | the single core. It also bounds a second cost that is easy to miss — the
    | controller validates both slider figures as bare `numeric`, so a caller
    | walking cents writes a fresh `cache` row per value, and that table is
    | MySQL here and is one /settings/status already counts.
    |
    */

    'limits' => [
        // Password sign-in attempts on one account an hour, from every address
        // together (FortifyServiceProvider's login limiter). The per-address
        // limits beside it cannot see a guesser spread across many addresses.
        // Reaching it logs "Account login cap reached" and mails alerts.email,
        // once an hour per existing account (AlertOnAuthAnomaly::accountCapReached).
        'login_per_account_per_hour' => (int) env('FINUOSO_LOGIN_ACCOUNT_LIMIT', 30),
        'expensive_page_per_minute' => (int) env('FINUOSO_EXPENSIVE_PAGE_LIMIT', 20),
        'simulation_per_minute' => (int) env('FINUOSO_SIMULATION_LIMIT', 6),

        // A bank CSV is uploaded, previewed, maybe re-uploaded once with a
        // better export — nobody previews ten files a minute. Each upload is
        // parked on disk for up to a day (StagesCsvUploads), so without this the
        // 300/min backstop was the only thing between one account and ~600 MB
        // of disk a minute. `parked_uploads` is the second half: however fast
        // the uploads come, one user's parked directory never holds more than
        // this many files, oldest evicted first.
        'csv_uploads_per_minute' => (int) env('FINUOSO_CSV_UPLOAD_LIMIT', 10),
        'parked_uploads' => (int) env('FINUOSO_PARKED_UPLOADS', 20),

        /*
        | The throttle-strike rule: every limiter above answers a single burst,
        | and none of them notices an account that is refused *minute after
        | minute*. App\Services\ThrottleStrikes counts the distinct minutes in
        | which a signed-in user drew a 429, and once `strike_minutes` of the
        | last `window_minutes` carry one, the account is suspended and the
        | operator mailed. Ten throttled minutes out of fifteen is not something
        | a person can do by typing — the web backstop alone needs five requests
        | a second held for a minute — so this reads as a script, not a user.
        | Administrators are alerted and never suspended; see the class.
        */
        'abuse' => [
            'enabled' => (bool) env('FINUOSO_ABUSE_SUSPEND', true),
            'strike_minutes' => (int) env('FINUOSO_ABUSE_STRIKE_MINUTES', 10),
            'window_minutes' => (int) env('FINUOSO_ABUSE_WINDOW_MINUTES', 15),
        ],

        /*
        | The row-quota rule (App\Support\RowQuota): how many rows of each table
        | one user may own. A ceiling on *growth*, not a product limit — each
        | figure is well over ten times the largest real account measured when
        | it was set (2026-09-22: 642 tracking entries, 88 budgets, 43
        | transactions), so nobody meets it by using the app. What it stops is
        | a loop of import commits (2,000 rows each) filling the disk on a host
        | whose database and backups share one volume.
        |
        | Keyed by model class; anything not listed takes `default`. The
        | per-month and per-year grids are listed because their honest size is
        | categories × months × years, and a decades-long backfill is a real use.
        */
        'rows' => [
            'default' => (int) env('FINUOSO_ROW_LIMIT', 5000),
            Transaction::class => 250000,
            TransactionSplit::class => 250000,
            TrackingEntry::class => 100000,
            Budget::class => 20000,
            BudgetItem::class => 20000,
            InsuranceYearOverride::class => 20000,
            // One row per debt per day it is saved, and written as a side effect
            // of a debt save — so its ceiling must sit well clear of any real
            // use, or an ordinary edit would be refused over its history.
            DebtBalanceReading::class => 20000,
            // One row per due date answered: a dozen weekly bills over ten years
            // is past the default.
            BillDate::class => 20000,
            // Every row a bank feed reports, whatever became of it — so it
            // grows with the ledger and takes the ledger's ceiling.
            RemoteTransaction::class => 250000,
            // Each connection is outbound requests every six hours, and one
            // Bridge token already covers many banks — ten is generous for a
            // person and a ceiling for a script.
            BankConnection::class => 10,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Administrator policy
    |--------------------------------------------------------------------------
    |
    | Whether an is_admin account must have TOTP enrolled before the admin pages
    | open (App\Http\Middleware\RequiresTwoFactorForAdmins).
    |
    | Default **true**, against this file's usual off-by-default convention for
    | operator-shaped settings, and the exception is the point: an unset flag
    | must never quietly be the insecure branch. The env var exists for the one
    | case where this design is wrong on a live host, not as the expected state.
    |
    | Enforcement is a redirect to the enrollment card rather than a 403, and
    | both admin jobs have console equivalents (finuoso:invite, finuoso:status),
    | which is what makes it safe to turn on before anybody has enrolled.
    |
    */

    'admin' => [
        'require_two_factor' => (bool) env('ADMIN_REQUIRE_2FA', true),
    ],

    /*
    |--------------------------------------------------------------------------
    | Bank sync (0.3.0, in progress)
    |--------------------------------------------------------------------------
    |
    | Transactions pulled from an aggregator rather than uploaded as a file. Off
    | by default, the off-by-default convention for anything an operator must
    | opt into: with `enabled` false nothing is scheduled, no provider is
    | offered and no connection syncs, whatever rows exist. A provider listed
    | here must also appear in App\BankSync\ProviderRegistry::TYPES; this block
    | only says whether it is offered. See docs/bank-sync-rules.md.
    |
    | overlap_days re-asks for the tail of the last window on every sync, which
    | is how a pending row is seen to post (or vanish). initial_history_days is
    | how far back a new connection's first sync reaches, capped by what the
    | provider itself allows (90 days for SimpleFIN, 730 for Plaid, which every
    | new connection asks for). It defaults to SimpleFIN's cap: for SimpleFIN
    | the first sync is the one chance to receive the oldest days, and a feed's
    | "Import from" never offers a day before the oldest one received.
    |
    */

    'bank_sync' => [
        'enabled' => (bool) env('BANK_SYNC_ENABLED', false),
        'overlap_days' => (int) env('BANK_SYNC_OVERLAP_DAYS', 10),
        'initial_history_days' => (int) env('BANK_SYNC_INITIAL_HISTORY_DAYS', 90),
        // How much of a bank account that has never fed a ledger staging keeps:
        // the provider's own history depth, so linking it later loses nothing a
        // fresh connection could fetch. The unlinked-retention rule in
        // docs/bank-sync-rules.md.
        'unlinked_retention_days' => (int) env('BANK_SYNC_UNLINKED_RETENTION_DAYS', 90),
        // Sync now presses per user per hour, beside the provider's own minimum
        // interval — which a failed sync does not reset. Kept here rather than
        // in `limits` so this feature's edits stay inside its own block.
        'sync_now_per_hour' => (int) env('BANK_SYNC_NOW_LIMIT', 6),
        // Connect and Reconnect attempts per user per hour. Each one makes this
        // server ask the provider something (a SimpleFIN claim), so a loop of
        // bad tokens is traffic from the server's address that the provider
        // could answer by blocking it — for every user here, not just the one.
        'connect_per_hour' => (int) env('BANK_SYNC_CONNECT_LIMIT', 10),
        // How long a connection that is still Active may keep failing before
        // its owner is emailed (a lapsed subscription, a provider outage, one
        // bank wanting a sign-in). A connection that needs its owner outright
        // mails at once. The attention-mail rule in docs/bank-sync-rules.md.
        'attention_mail_after_days' => (int) env('BANK_SYNC_ATTENTION_MAIL_DAYS', 3),
        // How long a synced row may sit uncategorized, or filed automatically
        // and not yet seen in a category review, before the ledger-review-
        // overdue nudge speaks. Counted from when the row entered the ledger,
        // so a first sync of months of history is not overdue on its first day.
        'review_after_days' => (int) env('BANK_SYNC_REVIEW_AFTER_DAYS', 30),
        // The provider a *new* connection is made through, unless the operator
        // assigned a user another (users.bank_sync_provider). One per user, so
        // nothing a user sees ever asks which aggregator to use.
        'provider' => (string) env('BANK_SYNC_PROVIDER', 'simplefin'),
        // Each switch says whether a provider is *served*: its existing
        // connections still sync, reconnect and revoke. The offered provider
        // must be switched on too. On a pivot, leave the retiring provider on
        // until its users have moved their ledgers (the drain), then switch it
        // off. The offered-and-served rule in docs/bank-sync-rules.md.
        'providers' => [
            // The user brings their own Bridge subscription and pastes a setup
            // token. `hosts` is the allowlist the token's URL must name — it is
            // a URL the server POSTs to, so it is never trusted on its own.
            // beta-bridge is the live protocol host, not a demo: real tokens
            // name it, so it must stay in any list an operator sets.
            'simplefin' => [
                'enabled' => (bool) env('BANK_SYNC_SIMPLEFIN', true),
                'hosts' => explode(',', (string) env('BANK_SYNC_SIMPLEFIN_HOSTS', 'bridge.simplefin.org,beta-bridge.simplefin.org')),
            ],
            // The operator's own Plaid application: its client id and the
            // secret for one environment (sandbox or production; each has its
            // own secret). Off until switched on, and neither offered nor
            // served without both keys. Plaid bills the operator per connected
            // bank, which is why a connection's revoke matters.
            'plaid' => [
                'enabled' => (bool) env('BANK_SYNC_PLAID', false),
                'client_id' => (string) env('BANK_SYNC_PLAID_CLIENT_ID', ''),
                'secret' => (string) env('BANK_SYNC_PLAID_SECRET', ''),
                'env' => (string) env('BANK_SYNC_PLAID_ENV', 'production'),
            ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | The client API (OAuth 2 via Passport)
    |--------------------------------------------------------------------------
    |
    | `/api/v1` and Passport's `/oauth` routes, for the mobile app and for any
    | later client of the same token system (the MCP server takes its own
    | `mcp.enabled` rather than this one, and either switch registers `/oauth`). Off by default, the
    | off-by-default convention for anything an operator opts into: with it and
    | MCP both off `/oauth` is never registered — which is also what lets an
    | install with no signing keys boot — and `/api/v1` answers 404. Read docs/api-rules.md
    | before changing any of it.
    |
    | Lifetimes are short access tokens over a longer refresh token, rotated on
    | every use, so a phone that is used stays signed in and one left in a
    | drawer for a month signs in again.
    |
    | `scopes` is the whole vocabulary, id => what the consent screen says it
    | lets the client do. Every route under /api/v1 names the one it needs; a
    | client asks for a subset, and an MCP connection will start read-only.
    |
    */

    'api' => [
        'enabled' => (bool) env('FINUOSO_API_ENABLED', false),
        'requests_per_minute' => (int) env('FINUOSO_API_LIMIT', 120),
        // `/oauth/token`, which every sign-in's code exchange and every hourly
        // refresh reach with no user signed in (the `oauth-token` limiter in
        // AppServiceProvider). Per client per address, then per address, so one
        // runaway connection cannot spend what a vendor's shared address or a
        // carrier's CGNAT address carries for everyone else.
        'token_requests_per_minute' => (int) env('FINUOSO_API_TOKEN_LIMIT', 60),
        'token_requests_per_ip_per_minute' => (int) env('FINUOSO_API_TOKEN_IP_LIMIT', 600),
        'access_token_minutes' => (int) env('FINUOSO_API_ACCESS_MINUTES', 60),
        'refresh_token_days' => (int) env('FINUOSO_API_REFRESH_DAYS', 30),
        // The oldest app build still served; older ones get 426 upgrade_required
        // (EnsureSupportedAppVersion). Null serves every build. Raise it only for a
        // break the compatibility rule in docs/api-rules.md cannot avoid.
        'min_app_version' => env('FINUOSO_API_MIN_APP_VERSION') ?: null,
        // The client id GET /api/v1/server gives an app, so that nobody types one:
        // what finuoso:api-client printed. Unset, an app has to be told it.
        'app_client_id' => env('FINUOSO_API_APP_CLIENT_ID') ?: null,
        // Leave third-party sign-in (Google) off the login page when an app opened
        // it. Every other way in stays (App\Support\AppSignIn).
        'hide_social_sign_in' => (bool) env('FINUOSO_API_HIDE_SOCIAL_SIGN_IN', false),
        // How long a POST's Idempotency-Key is remembered (minutes).
        'idempotency_minutes' => (int) env('FINUOSO_API_IDEMPOTENCY_MINUTES', 1440),
        'scopes' => [
            'read:dashboard' => 'See the figures on your dashboard',
            'read:ledger' => 'See your accounts, their transactions and your categories',
            'write:transactions' => 'Add transactions, and change their category, memo or cleared status',
            // Apart from write:transactions, so an app approved before it existed
            // cannot change an amount or delete a row nobody agreed to.
            'edit:transactions' => 'Edit and delete transactions',
            // Apart from write:transactions for the same reason: neither asking a
            // bank for data nor settling what it sent is in that sentence.
            'write:bank' => 'Sync your connected banks, and answer the transactions held for review',
            'read:guidance' => 'See your suggested next steps, and the follow-ups from plans you applied',
            'write:guidance' => 'Dismiss or snooze a suggestion',
            // The planning areas, one each so a user can share one and withhold
            // another. Offered to an assistant over MCP (`mcp.scopes`); no
            // /api/v1 route names them yet.
            'read:budget' => 'See your budgets and the budget reports',
            'read:goals' => 'See your savings goals',
            'read:debts' => 'See your debts and how they pay off',
            'read:retirement' => 'See your retirement outlook',
            'read:insurance' => 'See your life and health insurance figures',
            'read:giving' => 'See your giving plan',
        ],
    ],

    // The MCP server (ROADMAP "LLM access"): an assistant the user connects
    // reads the engines' figures over `/mcp`. Off until FINUOSO_MCP_ENABLED, and
    // independent of the client API's switch (EnsureMcpEnabled says why); either
    // switch registers Passport's `/oauth`. Tokens and their lifetimes are the
    // `api` block's: one Passport, two kinds of client (App\Enums\ClientAudience).
    'mcp' => [
        'enabled' => (bool) env('FINUOSO_MCP_ENABLED', false),
        // The scopes an assistant is offered, all read-only, a subset of `api.scopes`
        // so the consent screen reads the same words. Advertised in the discovery
        // documents; each tool names the one it needs.
        'scopes' => [
            'read:dashboard', 'read:ledger', 'read:guidance', 'read:budget', 'read:goals',
            'read:debts', 'read:retirement', 'read:insurance', 'read:giving',
        ],
        // Self-registrations allowed per IP per hour (`/oauth/register`). Sized
        // for a hosted assistant, which registers from its vendor's few shared
        // addresses on behalf of every user connecting from it, so this is the
        // ceiling on how many sign-in attempts one vendor address can carry.
        'registrations_per_hour' => (int) env('FINUOSO_MCP_REGISTRATIONS', 120),
        // Registration is refused (503) while this many assistant clients hold no
        // connection: the bound on what anonymous registrations can add to
        // oauth_clients between hourly prunes. A finished sign-in never counts;
        // 0 turns the ceiling off.
        'unclaimed_clients' => (int) env('FINUOSO_MCP_UNCLAIMED_CLIENTS', 500),
    ],

];
