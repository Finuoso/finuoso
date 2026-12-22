<?php

use App\Enums\CashFlow;
use App\Enums\SpendingStyle;
use App\Models\BankConnection;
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
    | `quiet_days` is how long since the last sign-in before anyone is mailed:
    | a reader who signs in sees all of it in the app already. 22, not a round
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
    | adds can stand between an owner and leaving. The data export is a GET and
    | needs no entry. A package appends its own routes, such as its billing pages.
    |
    | `extensions.banners` lists views drawn under the demo banner on every
    | signed-in page; `extensions.settings_tabs` lists extra Settings tabs, each
    | ['route' => name, 'label' => text], placed before About.
    |
    */

    'access' => [
        'always_open' => [
            'logout',
            'password.confirm.store',
            'user-password.update',
            'two-factor.*',
            'passkey.*',
            'settings.security.*',
            'settings.appearance.update',
            'settings.view-preference.update',
            'guidance.update',
            'guidance.refresh',
            'prompts.update',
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
    | `changelog` is a list of ['version', 'notes' => [...]] entries, newest
    | first. Empty until the first release, which the page states outright
    | rather than showing a bare heading.
    |
    | Deliberately undated. What a reader wants from this list is what changed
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
        'version' => env('APP_VERSION', '0.5.0-dev'),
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
        | fees: which fixed paragraph the Fees section carries. `free` says the
        | instance costs nothing and nothing is charged without agreement;
        | `grandfathered` says it is free today, that paid plans may come, and
        | that an account opened before they begin keeps a free plan. A fixed
        | choice rather than free text, because a promise about money is wording
        | that should be read once and then not drift between installs. Any
        | other value renders nothing.
        */
        'governing_law' => env('FINUOSO_GOVERNING_LAW', ''),
        'fees' => env('FINUOSO_TERMS_FEES', ''),

        'changelog' => [
            [
                'version' => '0.4.4',
                'notes' => [
                    'A passkey added in Safari on an iPhone or iPad can now sign you in.',
                    'Security updates, including a stricter limit on password guesses.',
                ],
            ],
            [
                'version' => '0.4.3',
                'notes' => [
                    'On the tracking worksheet, Copy a month copies one month\'s figures onto the months you choose, marked as estimates. Before it does, it tells you which figures it will replace.',
                    'A linked bank account now ends up at the balance your bank shows, even when its first download brings in history from before you linked it.',
                    'If you linked a bank account before this version, check that each one shows the same balance as your bank. If it doesn\'t, correct its Starting balance (Amount owed, for a card) on the Accounts page.',
                    'Each line in Month in Review opens its Category Detail, and a top payee in Category Detail opens its transactions in the ledger.',
                    'A card\'s charge forecast leaves out the interest your card issuer charges, since the payoff plan already counts it.',
                    'Fixes and polish: a few new suggestions about your budget and plans, no more asking about months from before you joined, suggestion headings that name their topic, emails without a sign-off, and security updates.',
                ],
            ],
            [
                'version' => '0.4.2',
                'notes' => [
                    'The offer analyzer walks you through a balance transfer or consolidation offer one question at a time.',
                    'Every email you can turn off now ends with a one-click unsubscribe link.',
                    'From the ledger, you can turn a transaction or a selection into a payee rule, and see which rule already files a payee.',
                    'Retirement counts pre-tax accounts after an estimated tax in retirement (15% unless you change it), and works out your employer match from what you contribute, up to its cap. Your projection may come out lower than before.',
                    'Life insurance now counts each future year\'s costs in today\'s dollars, allowing for what the payout earns (4% unless you change it), and counts linked pre-tax retirement money after tax. Your coverage need will change.',
                    'Health insurance comparisons ask for your tax rates instead of assuming 0%.',
                    'Fixes and polish: a refused offer keeps what you typed, a new needs-analysis row starts at 3% growth like guided setup, and childcare spending gets its own row instead of being counted in living expenses.',
                ],
            ],
            [
                'version' => '0.4.1',
                'notes' => [
                    'Category lists filter as you type: type part of a name or a group to narrow them.',
                    'On the tracking worksheet, Fill from budget fills the empty cells of the months you choose with your budget, marked as estimates.',
                    'A savings goal can name the budget line that pays into it, and says when that line falls short of what the goal needs.',
                    'The dashboard\'s budget widgets compare against the months you have tracked, not every month the calendar has passed.',
                    'The offer analyzer caps a balance transfer at the new card\'s credit limit.',
                    'When interest charges or loan payments show up for a debt that is not in the debt advisor, a suggestion points you to it.',
                    'Fixes and polish: the dashboard notices a month you have just filled in straight away, a money cell keeps what you are typing when a save lands, a short paycheck reads as under budget, a term life policy can leave its end year blank, and the starter categories gain Childcare, Taxes and Personal Loan.',
                ],
            ],
            [
                'version' => '0.4.0',
                'notes' => [
                    'New accounts are walked through a short setup: your categories, the accounts you want to track, and a first budget.',
                    'Planning next year\'s budget has a step-by-step guide, with shortcuts for each section.',
                    'A review walk-through takes you through a month of your budget report page by page.',
                    'You can connect an AI assistant to read your figures, read-only, once you approve it.',
                    'Life insurance, health insurance and the new giving planner are optional tools you turn on in Settings → Tools.',
                    'The giving planner works out how much to give each year and how to divide it among your causes.',
                    'Savings goals can follow an emergency-fund ladder: a starter cushion, then expensive debt, then the full reserve.',
                    'A home or car can count toward your net worth beside its loan, and stays there once the loan is paid off.',
                    'You can change your account\'s email address, confirmed from the new inbox.',
                    'A suggestion\'s button now takes you straight to the fix, and afterwards says whether it worked.',
                    'If you haven\'t signed in for a few weeks, a weekly email shows what Finuoso would have told you. You can turn it off.',
                    'Fixes and polish throughout, including security updates.',
                ],
            ],
            [
                'version' => '0.3.7',
                'notes' => [
                    'The debt Overview now states what you owe, shows how your debts have gone since Finuoso first saw them, and lists the payoff order the way your extra payment goes.',
                    'On the tracking worksheet, a cell\'s ledger figure now opens the transactions behind it, with that month\'s budget beside them, on a phone too.',
                    'A savings goal with a target date now tells you when it falls behind.',
                    'The retirement chart can show just your saving years or the whole plan, and a plan can now raise, cut or stop your contributions from a chosen age.',
                    'Dismissing a suggestion now asks what you mean: Not now brings it back on a date you can see, and Got it hides it until it is next checked.',
                    'The Next-Year Planner shows the likely range around each projected figure.',
                    'Fixes and polish: a balance transfer\'s suggested payment now covers the old card\'s pay-by deadline, buttons and headings stay whole on a phone, close chart labels no longer overprint, and the ledger popover stays open once it loads.',
                ],
            ],
            [
                'version' => '0.3.6',
                'notes' => [
                    'Changing or resetting your password now signs you out on every other device and disconnects your connected apps, so a stolen password stops working everywhere at once. Sign out everywhere else no longer asks for your password.',
                    'Stronger sign-in protection: repeated wrong passwords for one account are now limited no matter how many different places they come from.',
                    'Bank sync keeps less of your data: a bank account you have not linked to a ledger keeps only its last 90 days, and disconnecting a bank deletes everything it had not added to your ledger. The privacy policy has been updated to say so.',
                    'Fixes and polish: security updates to passkeys and to the server and browser libraries, Forgot password no longer reveals whether an address has an account, import files you never finished are cleared after a day, and an email address entered with capital letters at setup no longer stops you signing in.',
                ],
            ],
            [
                'version' => '0.3.5',
                'notes' => [
                    'The privacy policy and terms have been updated, and creating an account now asks you to agree to them.',
                    'An app you haven\'t opened in a while now stays on Connected apps, so you can still disconnect it.',
                    'The suggestion about expensive debt beside savings now quotes the rate a card charges today, even during a 0% promotion.',
                    'Pressing Enter in the life-insurance Needs Analysis setup now moves forward a step instead of back.',
                    'Importing a YNAB file now picks its Category column rather than the combined group and category one.',
                    'Fixes and polish: the life-insurance coverage chart shrinks to fit narrow screens and paper instead of being cut off, the Seasonality report keeps its shading when printed, and app sign-ins are fairer to phones sharing a mobile network.',
                ],
            ],
            [
                'version' => '0.3.4',
                'notes' => [
                    'A transaction wrongly marked "the same one" can now be unpaired, from the Paired list on the bank review page.',
                    'A slow first bank sync, or Sync now, no longer ends in an error page: it carries on in the background.',
                    'A bank account that reports in another currency is now flagged. Its amounts are still not converted.',
                    'Account for ongoing charges on a debt now saves the charge it shows as chosen.',
                    'Fixes and polish: a tidier Bank connections card, a smoother Next Steps card, and updated libraries.',
                ],
            ],
            [
                'version' => '0.3.3',
                'notes' => [
                    'Finuoso is now open source, under the GNU Affero General Public License: anyone can read the code or run their own copy.',
                    'The ledger now fits a phone screen. Each transaction shows its category under the payee, where a tap changes it, and a note appears as an icon beside it.',
                    'Tables that used to scroll sideways on a phone, among them held transactions, Update your balances, accounts and the plan comparisons, now stack each row so it reads without scrolling.',
                    'Category pickers can list your categories alphabetically instead of by group: choose it in Settings → Appearance.',
                    'Fixes and polish: security updates to the server software, and a rule Finuoso proposes keeps a merchant\'s whole name, such as TRADER JOE\'S rather than TRADER JOE.',
                ],
            ],
            [
                'version' => '0.3.2',
                'notes' => [
                    'The ledger can now review categories for every uncategorized row, not just synced ones: Review categories, in the ledger header, suggests a category for each merchant, and you answer Use, Not now or Never, or file it somewhere else.',
                    'When a bank sync files transactions under a category on its own, the review now shows what it filed, once, so nothing is categorized behind your back.',
                    'If you keep filing one payee under the same category, Finuoso offers to remember it as a rule.',
                    'A new suggestion reminds you when synced transactions have waited over a month for a category review.',
                    'Fixes and polish: after a bulk edit, the ledger no longer shows stale category pickers.',
                ],
            ],
            [
                'version' => '0.3.1',
                'notes' => [
                    'A new Category Detail report reads one budget line in full: which months carried it, its history, what it is made of and its top payees. A line running over budget now gets a suggestion that opens it.',
                    'Reminders to update stale debt balances and savings figures now appear on the debt advisor and savings pages, and Update your balances saves only the rows you tick.',
                    'Connecting a bank to an account that already has history now asks where the bank feed should start.',
                    'Fixes and polish: dashboard widgets fit their own width.',
                ],
            ],
            [
                'version' => '0.3.0',
                'notes' => [
                    'Added bank sync: connect a bank through SimpleFIN Bridge and new transactions arrive in your ledger on their own, from the Bank connections card on the Accounts page.',
                    'Synced transactions are checked against what you have already entered or imported, so connecting a bank to an account with history does not double anything. One that might be a duplicate is held on a new review page, where you say whether it is the same transaction or a different one.',
                    'Synced transactions that still need a category are gathered behind one link at the top of the ledger, with a suggested category you can accept in one click.',
                    'A connection can be reconnected in place when your bank asks you to sign in again, and Finuoso emails you if a bank feed stops. You can turn that email off in Settings.',
                    'The budget report has six new reports: Where to Focus, Month in Review, Year-End Forecast, Plan Accuracy, Seasonality and a Next-Year Planner.',
                    'When you itemize a budget line, Finuoso can suggest the repeating charges it finds in your ledger as items.',
                    'The privacy policy now covers bank connections: what is kept, which service is involved, who can read a connection’s access, and how to end it.',
                ],
            ],
            [
                'version' => '0.2.7',
                'notes' => [
                    'The health insurance comparison now shows how each plan\'s total is reached in one side-by-side table, so you can compare plans line by line. Hovering over a care level highlights it across every plan.',
                    'When you add a health plan, you can name a new person in its "Offered through" list directly, so you no longer need to visit the Care estimate tab first.',
                    'When importing a tracking worksheet, you can change the category choices you already applied without starting over and uploading the file again.',
                    'Money you send to a person through Zelle, Venmo or Cash App is no longer guessed to be a Transfer when you import a bank file. Finuoso leaves it for you to file, unless you have filed that person before or have a rule for them.',
                    'This release updates the server software Finuoso runs on to close several security vulnerabilities.',
                    'Fixes and polish: the health comparison is easier to read on a phone, 2027 FSA elections are checked against the new limit, and the break-even chart and three more suggestions now link to help.',
                ],
            ],
            [
                'version' => '0.2.6',
                'notes' => [
                    'The health insurance chart of how your costs change with your care offers a view of one person\'s care again, now counting the rest of your household\'s bills so the figures are realistic.',
                    'A health plan whose summary lists a separate embedded deductible for family coverage can now record it, so one person\'s expensive year is no longer underpriced and the plan no longer shows a false warning.',
                    'The health insurance charts are easier to read, with clearer labels and explanations of what each one shows.',
                    'Error pages now appear inside Finuoso with a plain explanation and a way back.',
                ],
            ],
            [
                'version' => '0.2.5',
                'notes' => [
                    'Health insurance plan premiums can now be entered per month as well as per paycheck, so a figure copied from a monthly cost sheet is no longer overstated.',
                    'A health plan covering several people now warns you when only a self-only premium has been entered, since everyone would otherwise be priced at the self-only rate.',
                    'This release updates the server software Finuoso runs on to close several security vulnerabilities.',
                    'The health insurance chart of how your costs change with your care no longer offers a view of one person\'s care on its own, which made costs look higher than they are. It is set aside while we rework it to show something more useful.',
                    'Fixes and polish: the health plan form no longer squeezes its fields on smaller screens and says which unit its premiums are typed in, and the error message at the top of a page can now be closed.',
                ],
            ],
            [
                'version' => '0.2.4',
                'notes' => [
                    'The dashboard can now be restored to its default widgets, a dashboard you clear stays empty instead of refilling itself, and a spotlight widget can be pointed at a different account, goal or category without removing it.',
                    'A savings goal with a target date now shows how much to save each month to reach it on time.',
                    'Ledger imports now recognize the Outflow and Inflow columns in a YNAB export.',
                    'Fixes and polish throughout: a cell note that fails to save now stays open and says why, and the suggestions about promotional rates and employer matching now link to help.',
                ],
            ],
            [
                'version' => '0.2.3',
                'notes' => [
                    'This release updates the server software Finuoso runs on to close a serious security vulnerability.',
                    'The Debts, Retirement Accounts and Coverage Plans tables now sort when you click a column heading.',
                    'Life insurance line items are now reordered by dragging them within their section, instead of typing a sort number.',
                    'A bank file whose long payee or memo starts with a symbol such as a minus sign now imports instead of failing.',
                    'Interface improvements throughout the app for better user experience.',
                ],
            ],
            [
                'version' => '0.2.2',
                'notes' => [
                    'Health insurance comparisons can now split a household across plans, such as you on your employer\'s plan and your spouse and children on theirs, with a premium for each coverage tier.',
                    'The Debts tab keeps a history of the balances you report and shows how each debt has moved since, set against what the minimum payments alone would have done.',
                    'With Accounts turned off, Settings can now delete the stored account and transaction data for good.',
                    'A savings goal set aside for a low-rate debt now points out when another debt costs more and should come first.',
                    'Fixes throughout: the dashboard\'s debt-free date follows your current course, a plan that keeps a balance on a debt now says "Targets met" rather than "Debt-free", and an amount retyped while the previous one was still saving can no longer be lost.',
                ],
            ],
            [
                'version' => '0.2.1',
                'notes' => [
                    'Added Health Insurance: compare next year\'s plans by what each would actually cost your household at low, medium and high care and in the worst case, counting premiums, HSA, FSA and HRA money, and the tax saved.',
                    'Health insurance comparisons chart where plans trade places as care grows, price what-if events such as a surgery under every plan, simulate many possible years, and project the HSA over time.',
                    'Help pages can pop out into their own window, open on the topic for the page you are on, and show the full table of contents beside the article.',
                    'The tracking worksheet and budget planner now undo and redo saved amounts with Ctrl+Z and Ctrl+Shift+Z.',
                    'Reliability and security fixes behind the scenes, including the nightly backups.',
                ],
            ],
            [
                'version' => '0.2.0',
                'notes' => [
                    'Added Help: a documentation section reached from the account menu, plus "What is this?" links beside the figures and suggestions.',
                    'The life-insurance needs analysis now opens with a guided setup that explains each kind of need and seeds its rows from your own debts, accounts, budget and retirement savings, instead of a blank grid.',
                    'Savings goals can now be \'Finished\' and debts marked paid off in one step when the goal\'s money is what cleared the debt.',
                    'Added Update your balances: one screen for every figure that changes monthly but that the app cannot watch directly.',
                    'The budget report\'s group-totals chart can now expand a group into its categories, and either a group or a single category can be clicked to take it out of the chart.',
                    'Settings adds \'Your data\': download everything the app holds about you as JSON or a zip, or delete the account entirely.',
                    'Security hardening throughout: passwords now checked against known breaches, improved login behavior.',
                    'Interface polish throughout, including the budget report\'s chart legend and two new suggestions for a goal reached and a debt paid off.',
                ],
            ],
            [
                'version' => '0.1.8',
                'notes' => [
                    'The ledger can now be exported as CSV or QIF, alongside the existing import.',
                    'Ledger import now suggests a category by payee when a file has no category column, first from your past choices, then a bundled reference table.',
                    'An import preview row can create or edit the categorization rule that resolved it, without a trip to Settings.',
                    'The ledger gains bulk editing: select rows to categorize, rename, mark cleared, or delete them together.',
                    'Each active ledger filter now shows as a clearable chip, and the filter bar handles medium-small screens better.',
                    'The ledger import remembers each account\'s column layout, so the next file from the same source arrives already mapped.',
                    'Savings goals can now calculate a target: months of expense, a year of a budget line, or a life insurance coverage gap.',
                    '"Show my math" links now walk through the arithmetic behind a computed figure or projection.',
                    'The tracking worksheet can clear a month\'s entries or refill them from the ledger by clicking the month heading.',
                    'Interface polish throughout, including split transactions shown inline and the ledger\'s transfer payee.',
                ],
            ],
            [
                'version' => '0.1.7',
                'notes' => [
                    'Added an idle-session timeout: a warning appears before you\'re signed out after a period of inactivity.',
                    'The offer analyzer now lets you weigh a balance transfer or consolidation loan against several balances at once instead of just one.',
                    'Retirement\'s risk presets are now grounded in a stated stocks/bonds/cash mix that shifts along a glide path as you near retirement, replacing three fixed return assumptions.',
                    'Added Follow-ups: after applying a debt plan or retirement strategy, a checklist of what to go do out in the world, like calling the bank or updating payroll.',
                    'Leaving Retirement with unsaved slider changes now shows an in-app warning describing what would be lost instead of relying only on the browser\'s generic prompt.',
                    'Added transaction splits, so a single ledger entry can be divided across multiple categories.',
                    'Account, savings goal and debt names must now be unique.',
                    'The guidance widget\'s Later and Dismiss actions are clearer about what each does, and snoozed items default to a week instead of a month.',
                    'Interface and reliability polish throughout, including the debt payment axis and detail, budget planner, and ledger.',
                ],
            ],
            [
                'version' => '0.1.6',
                'notes' => [
                    'Retirement\'s balance chart now marks the danger zone where your combination of contribution and spending can no longer be sustained, live as you move either slider.',
                    'The chart\'s "best/worst case" toggle is replaced by "Run simulation" button that runs a Monte Carlo model replacing the prior shading that was far too wide to be useful.',
                    'The guided spend worksheet stages its answer to the spend slider instead of saving over your other settings, rounds to whole dollars, and the page tells you when something is unsaved and offers a Reset.',
                    'Retirement health is now measured against the pot your drawdown actually needs; a manually set target is still honored but nudges you toward what we calculated instead of reading as healthy when it isn\'t.',
                    'A linked credit card you\'re still using now accounts for its ongoing charges in the debt payoff plan, and a plan can change course at a date instead of only stating one.',
                    'The ledger drops the transfer tag, adds an inline category picker, and turns Memo into an icon you click to read; credit card balances are entered and shown as amount owed, not negative.',
                    'CSV transaction import now auto-categorizes from the payee, not just the category column.',
                    'The guidance page hides deferred items and eliminated the irrelevant, and the dashboard\'s Next Steps card now shows one suggestion at a time with a carousel.',
                    'A form left open too long now says the page expired and offers a way back instead of a dead end, and modals no longer discard your entry on a stray click outside them.',
                    'Interface improvements throughout the app, including mobile layouts for the financial planning tools.',
                ],
            ],
            [
                'version' => '0.1.5',
                'notes' => [
                    'Retirement has been enhanced with additional analysis tools: A library of strategies each show their own projection, and can be applied when you are ready to make the change',
                    'The retirement Overview draws a balance chart over time, with a contribution slider and a spend slider you can move live to see what each buys, plus "Set as my contribution/spending" to make either one real.',
                    'A guided worksheet estimates what retirement will cost, seeded from what you already track, your budget, or your bare category groups.',
                    'The debt advisor\'s Overview gained a "What would paying more buy me?" card showing what a bigger monthly payment buys across your whole portfolio, with a one-click "Set as my monthly amount".',
                    'Fixed a bug where the payoff-strategy chart on Overview double-counted uncategorized debts and threw the bands off; Budgeted for Debt now shows the breakdown behind its recommendation.',
                    'A debt can link to its matching credit card account, and the extra-payment field was retired in favor of the new payment controls.',
                    'A never-pays-off debt now gets a one-click fix, and "How to pay these off" moved from the Overview tab to the Debts tab.',
                    'Interface improvements throughout the app.',
                ],
            ],
            [
                'version' => '0.1.4',
                'notes' => [
                    'The debt advisor is now three tabs. With the new Plans tab you can compare options then easily convert to your real debts. Analyze and offer to see if you can save on interest.',
                    'A debt can name the budget category that pays it, so the extra payment is derived from your budget instead of guessed.',
                    'The worksheet accepts credits. Refunds, chargebacks and corrected double charges are recorded as negative amounts, and the CSV importers no longer turn a refund into a second charge.',
                    'A new Avg/mo column reports each row\'s pace for the year against its monthly budget, tinted ahead or behind and updating as you type.',
                    'Importing a tracking CSV reads the file\'s own sign convention and offers to correct it, and several rows that land on one category are added together instead of refused.',
                    'The budget report exports as printer friendly (for PDF) or a CSV. The spending gauge now divides by the months you have actually tracked rather than the months that have passed.',
                    'Remembered CSV import names have moved to their own Import Memory tab in Settings.',
                    'Interface improvements throughout the app.',
                ],
            ],
            [
                'version' => '0.1.3',
                'notes' => [
                    'The app now suggests what to do next: a Next Steps widget on the dashboard, or a banner if widget is disabled or start page is changed. Full list is found in user menu. Suggestions can be disabled in settings.',
                    'A new account can add past years instead of starting with an empty chart: estimate a year from memory, upload a worksheet CSV, or adopt a year of totals from the ledger.',
                    'Manage Budgets gives budget years a home of their own, and the planner now shows a running Budget Remaining figure.',
                    'Savings goals can be ongoing with no target date, these are now tracked simply as funded or not. Over 100% is now shown and highlighted.',
                    'The budget report reads from whichever year you select rather than always the current year and its header stays visible while you scroll.',
                    'A note now opens in a popover you can read at a glance, with an Edit button to go furthr instead of opening the editor. (with fancy colors!)',
                    'The life-insurance needs analysis explains each kind of need as you pick it, and marks which fields are optional.',
                    'Free-text fields warn if what you\'ve typed looks like it might be a full account number. Please don\'t store any PII in the database!',
                    'A Feedback option in the user menu sends a message straight to the app\'s support address.',
                    'Interface and security improvements throughout the app.',
                ],
            ],
            [
                'version' => '0.1.2',
                'notes' => [
                    'Budget amounts can be shown per year or per month, and the planner remembers which you picked.',
                    'New View menu on the planner toggles group headings, adds last year\'s figures and row notes.',
                    'A pencil on any budget row opens the category editor directly so renaming or deleting one category no longer requires a trip through Edit Categories mode.',
                    'The worksheet can show a single month instead of the whole year, with that month\'s budget and your ledger\'s own figure beside each cell.',
                    'The budget report is rebuilt around charts: spending gauges, a month-by-month over/under, group and category totals across every tracked year, the biggest movers year over year, and a savings-rate trend.',
                    'The planner, the worksheet and the report remember the year you were looking at, so moving between them keeps your place.',
                    'Rates take four decimal places everywhere, so a 3.125% APR is stored exactly as you entered it.',
                    'The page behind an open dialog no longer scrolls away on a phone, and returns you where you were when you close it.',
                    'Interface improvements throughout the app for better user experience.',
                ],
            ],
            [
                'version' => '0.1.1',
                'notes' => [
                    'Life insurance is now three tabs over one scenario: Overview, Needs Analysis and Coverage Plans. Scenarios management now has its own page.',
                    'The wide grids now take advantage of the full page width, and their month headings stay put under the navbar as you scroll the page.',
                    'A zoom control appears on a grid only when it does not already fit, which can now fit twelve months on a phone in landscape.',
                    'The ledger drops its least useful columns as the screen narrows instead of scrolling sideways, so the payee is always readable.',
                    'A budget group subtotal now counts only the categories in its own section.',
                    'Sign-in, password reset and account recovery are rate limited against automated guessing, and repeated attempts raise an alert.',
                ],
            ],
            [
                'version' => '0.1.0',
                'notes' => [
                    'Plan a budget for the year, breaking any line into sub-items and annotating it with a note.',
                    'Track what you actually spend month by month, with cells tinted where they drift from the plan.',
                    'Export and re-import the tracking worksheet as CSV, and import bank CSVs into an optional account ledger.',
                    'Review the year in a budget report, and set savings goals against it.',
                    'Project retirement, order a debt payoff, and size life-insurance coverage year by year.',
                    'Arrange the dashboard from a set of widgets, in whatever order suits you.',
                    'Sign in with a password, a Google account, or a passkey; new accounts are invite-only.',
                    'Works on a phone, and can be installed to the home screen.',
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
    | provider itself allows (90 days for both). It defaults to that cap: the
    | first sync is the one chance to receive the oldest days, and a feed's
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
        // How long a POST's Idempotency-Key is remembered (minutes).
        'idempotency_minutes' => (int) env('FINUOSO_API_IDEMPOTENCY_MINUTES', 1440),
        'scopes' => [
            'read:dashboard' => 'See the figures on your dashboard',
            'read:ledger' => 'See your accounts, their transactions and your categories',
            'write:transactions' => 'Add transactions, and change their category, memo or cleared status',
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
