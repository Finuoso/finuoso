# Working on one tool

Which files each tool owns, what it reads of the others, where two branches meet, and which tests
prove a change. It is for working on more than one tool at a time (two branches, two people or two
agents), and for knowing what a change to one tool can break in another.

The code is laid out by layer (`app/Models`, `app/Services`, `app/Http/Controllers`…), not by tool,
so ownership goes by **name**. Nearly every file a tool owns starts with its prefix, wherever it
sits; the exceptions are named under each tool. "Reads" below was measured from the code
(2026-12-24), not assumed, so a dependency missing from it is one that did not exist then.

## The working rule

1. **Edit only your tool's files.** Read anything. Needing to edit another tool's file means the
   change has a second half, which belongs to that tool or to the platform and goes on its own
   branch.
2. **A shared file takes a short addition, placed beside your tool's existing lines.** Two branches
   that both add to the end of one list conflict; two that each add beside their own tool's lines
   usually merge cleanly. `ModuleRegistry::TYPES` is the exception: it is append-only, and its
   order is the Tools tab's.
3. **Never in a tool branch:** `CHANGELOG.md` and `config/finuoso.php`'s `about` block (the release
   commit writes both), the platform files below, and another tool's part of `ROADMAP.md`.
4. **A migration takes `make:migration`'s timestamped name**, not a hand-numbered `_000001`, so two
   branches written on the same day cannot choose the same name.
5. **Run your tool's tests and those of every tool listed as reading yours**, then the
   cross-cutting set if you touched a shared file. The filters are anchored with `\b` because
   PHPUnit matches them case-insensitively against `Class::method`, so a bare `Budget` also runs
   `DebtBudgetReconcilerTest`.
6. **The branch that lands second resolves the shared-file conflicts, reading both sides.** Keeping
   both is usually right and sometimes wrong. Git leaves an identical closing line (a route group's
   `});`, a method's `}`) outside the conflict, so the plain union of two added blocks loses one
   brace. Two assertions over one ordered list must become a single assertion. Run `php -l` over
   every PHP file you resolved before running anything else.

## Shared files

| File | What a tool adds there |
|---|---|
| `routes/web.php` | its routes, kept in one block (an optional tool's is its `module:` group) |
| `app/Modules/ModuleRegistry.php` | an optional tool's one line, appended |
| `app/Dashboard/WidgetRegistry.php`, `app/Guidance/GuidanceRegistry.php`, `app/Explain/ExplainRegistry.php`, `app/Mcp/Servers/FinuosoServer.php` | one line per widget, rule, explainer, MCP tool or prompt |
| `app/Support/UserDataManifest.php` | one section per table, after the sections it references |
| `app/Providers/AppServiceProvider.php` | a rate limiter |
| `config/finuoso.php` | its own block (`debt`, `retirement`, `health`, `savings`, `backfill`, `bank_sync`…) |
| `resources/js/app.js` | an import and its `init` call |
| `resources/css/app.scss` | rules beside its existing ones |
| `database/seeders/DemoSeeder.php` | one `seed…()` method and its call |
| `tests/Feature/ModuleTest.php`, `tests/Feature/EmptyStateTest.php`, `tests/Support/SeedsUserData.php`, `tests/Feature/McpToolsTest.php` | its cases |
| `docs/architecture.md`, `docs/routes.md`, `docs/module-rules.md` | its rules-index row and services-table rows, a row per page, its name in the list of optional tools |

**The cross-cutting set**, after touching any of them:

```bash
docker compose exec app php artisan test --filter='\b(ModuleTest|EmptyStateTest|UserDataExportTest|UserDataRestoreTest|MassAssignmentTest|ReaderTimezoneTest|McpToolsTest|GuidanceTest|ExplainInvariantTest)'
```

## The platform

Owned by no tool, and changed on a branch of its own, never alongside tool work, because every tool
rides on it:

- **The module contract**: `app/Modules/Module.php`, the registries' code as opposed to their lists,
  `EnsureModuleEnabled`.
- **The frameworks**: guidance (`GuidanceEvaluator`, `GuidanceRule`, `Nudge`, and the snapshot's
  `CACHE_VERSION`), explain's base classes, `app/Help/`, `app/Wizards/`, `app/Prompts/`, and
  `app/Enactment/` apart from each tool's own enactment class.
- **The shared facts**: `Situation` and `app/Situation/` (`docs/situation-rules.md`).
- **Categories**: `Category`, `<x-category-options>` and `CategoryMatcher`. Every tool files money
  under them.
- **The cross-tool readers**: `NetWorthWidget`, `MonthlyCashFlowWidget`, `/balances`
  (`BalanceReviewController`, `StaleFigureReview`) and `CloseoutService`. Each reads three or more
  tools.
- **The seams**: `BelongsToUser`, `CurrentUser`, `UserClock`, `Money`, `NumericInput`, `YearParam`,
  `RowQuota`, the layouts, the shared Blade components, the front-end mechanics in
  `docs/frontend-rules.md`, sign-in and Settings, the client API and the MCP server.

## Which two can run at once

Two tools collide only through the shared files above, **unless one calls into the other**. These
pairs do, so run them one after the other: a change to either can break the other without a merge
conflict.

- **Life insurance** with retirement, the debt advisor, savings goals or accounts, and with health
  insurance (the shared MCP figures only)
- **Savings goals** with the debt advisor, retirement, the budget or accounts
- **The debt advisor** with retirement, accounts or the budget
- **Retirement** with the budget or health insurance
- **Accounts and the ledger** with bank sync, tracking or the budget
- **The budget** with tracking or giving
- **Health insurance** with tracking

Every other pair can run together. For example: giving with anything but the budget, bank sync
with anything but accounts, assets with anything at all, and health insurance with the debt
advisor, savings goals, giving or the budget.

Reading another tool's **rows** (`TrackingEntry`, `Account`, `Budget`, `DebtAccount`,
`SavingsGoal`) is common and does not put a pair on this list. It matters only when that table's
columns change, and such a change is a platform change, because every reader moves with it.

## The tools

Each entry gives what the tool owns, what it reads (call it, but do not change it from here), what
reads it (run their tests too), and its test filter. The JavaScript tests run with
`docker compose exec -T node npx vitest run <name>`.

### Budget planner and reports

- **Owns:** `Budget*` and `Report*` (but not `BudgetVarianceService`, which is tracking's; `BudgetByMonth` reads Bills through `BillMonths`), `app/BudgetPlanning/`,
  `CategoryController`, `CategorySetupController`, `StarterSetupController`, `RecurringCharge*`,
  the report MCP tools (`Budget*Tool`, `MonthInReviewTool`, `NextYearPlanTool`, `PlanAccuracyTool`,
  `SeasonalityTool`, `WhereToFocusTool`, `YearEndForecastTool`, `ReportSections`,
  `PlanNextYearPrompt`), views `budget/` and `reports/`, `budget-plan.js`, `budget-report.js`,
  `report-charts.js`, `report-print.js`, help `budget-*.md`, `docs/budget-planner-rules.md`.
- **Reads:** tracking (`TrackingEntry`, `TrackingCoverage`), the ledger (`Transaction`,
  `CategoryPayeeSummary` for Suggest from ledger), and open debts and goals in the year-end
  forecast.
- **Read by:** tracking, debt advisor, retirement, savings goals and giving, all through
  `BudgetSummaryService`, `BudgetRemaining` and `Budget`. A change to what those answer is a
  change to five tools.
- **Tests:** `--filter='\b(Budget(?!Variance)|ReportTest|StarterSetup|CategorySetup|RecurringCharge)'`

### Bills & Subscriptions

- **Owns:** `Bill*`, `app/Bills/`, `routes/tools/bills.php`, views `bills/`, `bills.js`, help
  `bills.md`, `docs/bills-rules.md`.
- **Reads:** accounts, for the names a bill can be paid from; the ledger, for what repeats, through
  `RecurringChargeObserver`, which the budget planner owns.
- **Read by:** the budget planner's itemize popup (`BillBudget`); the ledger, whose split editor saves and uses paychecks (`PaycheckRecorder`, called from
  `TransactionController`). `CategoryController` moves a bill's category, and a paycheck line's, when one
  is deleted. `Transaction`'s saved hook asks `BillMatcher` about every row written.
- **Tests:** `--filter='\b(Bill|Paycheck|TransactionSplit|CategoryDelete)'`

### Tracking worksheet and backfill

- **Owns:** `Tracking*`, `Backfill*`, `WorksheetFill`, `BudgetVarianceService`, views `tracking/`
  and `backfill/`, `tracking-months.js`, `tracking-totals.js`, `backfill-estimate.js`, `cell-history.js`, the
  `tracking-avg` and `tracking-delta` components, help `tracking-worksheet.md` and
  `backfill-past-years.md`, `docs/tracking-worksheet-rules.md`.
- **Reads:** the budget (`BudgetSummaryService`, `BudgetReportService`), the ledger
  (`TransactionSummaryService`, `CategoryAlias`).
- **Read by:** budget and reports, debt advisor, retirement, savings goals, giving and health
  insurance, all through `TrackingEntry`.
- **Tests:** `--filter='\b(Tracking|Backfill|NextStepsBackfill|BudgetVariance)'`

### Accounts, the ledger and CSV import

- **Owns:** `Account`, `Ledger*`, `Transaction*`, `Import*`, `CsvImportService`, `app/Import/`,
  `CategoryRule*`, `CategoryAlias*`, `DismissedSuggestion`, `Merchant*`, `app/Support/Qif/`,
  `TransferService`, `CardPayment*`, `RefusedTransferPair`, `AccountLinkReleaser`, `LedgerDataPurger`, `EnsureAccountsEnabled`,
  `AccountSpotlightWidget`, `FindTransactions`, the API's `AccountController` and
  `TransactionController`, views `accounts/` (except `partials/bank-connections`), `ledger/` and
  `import/`, `ledger-*.js`, `import-preview.js`, help `import-*.md`, `docs/csv-import-rules.md`,
  `docs/transfer-rules.md`.
- **Reads:** bank sync (the Accounts page draws `ConnectionsPanel`), and the records that link to an
  account when Accounts is turned off: debts, savings goals and life-insurance line items.
- **Read by:** bank sync, budget and reports, tracking, debt advisor (the charge forecast),
  retirement, savings goals and life insurance.
- **Tests:** `--filter='\b(Ledger|Import|Transaction|CategoryRule|CategoryAlias|Merchant|Qif|Transfer|CardPayment|CsvImport|AccountNumberHint)'`

### Bank sync

- **Owns:** `app/BankSync/`, `Bank*`, `Remote*`, `SyncBankConnection`, the `bank-connect`,
  `bank-sync` and `bank-provider` commands, views `bank-review/` and `accounts/partials/bank-connections`,
  `bank-*.js`, help `bank-sync.md`, `docs/bank-sync-rules.md`, the `bank_sync` config block.
- **Reads:** the ledger's writers and matchers (`LedgerWriter`, `DuplicateDetector`,
  `ImportCategoryResolver`, `CategoryRuleMatcher`). Change one of those from the accounts side.
- **Read by:** accounts and the ledger.
- **Tests:** `--filter='\b(Bank|Plaid|SimpleFin|ProviderRegistry|RemoveBankCredential)'`

### Savings goals

- **Owns:** `SavingsGoal*`, `Goal*` (`GoalTargetEstimator`, `GoalBudgetReconciler`,
  `GoalTargetSource`, the `Goal*Rule`s), `EmergencyCushionRule`, `EmergencyFundVariableIncomeRule`,
  `EmergencyFundFactors`, `RevisitSavingsGoalRule`, `SavingsWithoutGoalRule`, `SavingsGoalsTool`,
  `SavingsGoals` figures, views `savings/`, the `goal-*` components, help `savings-goals.md`,
  `docs/savings-goal-rules.md`.
- **Reads:** life insurance (the coverage-gap target: `InsuranceNeedsProjector`,
  `InsuranceScenario`), retirement (`RetirementSpendEstimator`), debts (`SavingsVersusDebt`), the
  budget, tracking and accounts.
- **Read by:** debt advisor (close-out and debt-derived targets), life insurance, and accounts
  (`AccountLinkReleaser` freezes a goal's linked balance when Accounts is turned off).
- **Tests:** `--filter='\b(SavingsGoal|GoalTarget|GoalBehind|GoalBudgetFunding|SavingsVersusDebt)'`

### Debt advisor

- **Owns:** `Debt*`, `app/DebtPlanning/`, `PaymentAxis`, `PaymentCapacity*`, `OfferAnalyzer`,
  `TransferAnalyzerController`, `TransferOfferVerdict`, `CardChargeObserver`, `Charge*`
  (`ChargeDerivation`, `ChargeObservation`, `ChargeForecastRebaser`), `InterestCharges`,
  `SavingsVersusDebt`, `HighAprVersusSavingsRule`, `PromoRateEndingRule`,
  `DeferredInterestDeadlineRule`, `SuggestDebtPayoffWidgetRule`, `DebtOverviewTool`,
  `DebtPayoffAtTool`, `PaymentCapacityTool`, `AnalyzeOfferTool`, `DebtCheckInPrompt`,
  `RolloverComparison`, `RolloverScope`, `Promo*`, `DebtMonthlyAmount`, views `debts/`, `debt-advisor.js`, `payment-curve.js`, `charge-forecast.js`, the `debt-free-label`
  component, help `debt-*.md`, `docs/debt-rules.md`.
- **Reads:** the budget, tracking, the ledger (the charge forecast), assets (the asset a loan is
  against), savings goals, retirement (`RetirementBudgetReconciler`, `AssetClass`).
- **Read by:** retirement (`PaymentCapacityService`, `DebtPayoffCalculator`), life insurance
  (`DebtPayoffCalculator`), savings goals, assets, accounts and the budget.
  `DebtPayoffCalculator` is the most widely read engine in the app.
- **Tests:** `--filter='\b(Debt|PaymentAxis|PortfolioPaymentAxis|PaymentCapacity|OfferAnalyzer|TransferAnalyzer|TransferOffer|CardCharge|SavingsVersusDebt|FinishedPayments|PromoDeadline|RegularPayment)'`

### Retirement

- **Owns:** `Retirement*`, `app/Retirement/`, `Milestone*`, `MarketAssumptions`, `AssetClass`,
  `Glidepath`, `RiskProfile`, `PortfolioAllocation`, `MonteCarloOutcome`, `NoEmployerMatchRule`,
  the retirement explainers (`AllocationExplainer`, `MonteCarloExplainer`, `ProjectedPotExplainer`,
  `RequiredPotExplainer`, `SustainableSpendExplainer`), views `retirement/`, `retirement-*.js`,
  help `retirement*.md`, `docs/retirement-rules.md`.
- **Reads:** debts (`PaymentCapacityService`, `DebtPayoffCalculator`), the budget, tracking,
  accounts.
- **Read by:** life insurance (`RetirementProjector::monthsToRetirement()`, `valueAt()` and
  `retirementYear()`, which must not change; `RetirementPlan`, `RetirementAccount`,
  `RetirementSpendEstimator`), savings goals, debt advisor, and health insurance
  (`MarketAssumptions`, `PortfolioAllocation`). `AssetClass` is also read by the debt advisor's
  `SavingsVersusDebt`.
- **Tests:** `--filter='\b(Retirement|Glidepath|MarketAssumptions|PortfolioAllocation)'`

### Assets

- **Owns:** `Asset`, `AssetKind`, `AssetController`, views `assets/`, `docs/asset-rules.md`.
- **Reads:** debts (the loan that points at an asset).
- **Read by:** debt advisor, life insurance, and `NetWorthWidget` and `/balances` (platform).
- **Tests:** `--filter='\bAssetTest'`

### Life insurance (optional tool)

- **Owns:** `Insurance*`, `InsuredPerson`, `app/Insurance/`, `LifeInsurance*`,
  `ProjectsInsuredScenarios`, `ResolvesInsuredPerson`, `BuildsInsuranceContext`,
  `InsuranceProjectionPools`, `StarterLineItem`, views `insurance/` and the `life-insurance`
  widget, `insurance-chart.js`, help `insurance-*.md` and `life-insurance.md`,
  `docs/insurance-rules.md`. **Shares** `app/Mcp/Figures/InsuranceFigures.php` with health
  insurance.
- **Reads:** retirement, debts (`DebtPayoffCalculator`), accounts, assets, savings goals, health
  insurance (in the MCP figures only), `Situation`. The most coupled tool in the app.
- **Read by:** savings goals (the coverage-gap target) and accounts (`AccountLinkReleaser`).
  Turning it off releases those links (`LifeInsuranceModule::releaseLinks()`).
- **Tests:** `--filter='\b(LifeInsurance|Insurance(Guidance|Needs|Policy|LineItem))'` plus
  savings goals'.

### Health insurance (optional tool)

- **Owns:** `Health*`, `CostShare*`, `FsaKind`, `HealthScenarioTemplates`, views `health-insurance/`, `health-*.js`,
  help `health-insurance*.md`, `docs/health-insurance-rules.md`, the `health` config block and the
  `health-simulation` limiter.
- **Reads:** retirement (`MarketAssumptions`, `PortfolioAllocation`), tracking
  (`HealthTrackedSpendReader` reads `TrackingEntry`), `Situation`, `CategoryMatcher`.
- **Read by:** nothing outside itself, apart from the shared MCP figures.
- **Tests:** `--filter='\bHealth(Care|Comparison|Coverage|Insurance|Plan|Scenario|CostCurve|Outlay|Verdict)'`

### Giving (optional tool)

- **Owns:** `Giving*`, `app/Giving/`, `GivingBenchmarks`, `GivingPlanTool`, `GivingFigures`,
  views `giving/`, `giving.js`, help `giving.md`, `docs/giving-rules.md`.
- **Reads:** the budget (`BudgetSummaryService`, `BudgetRemaining`, and the one write to `Budget`),
  tracking, `Situation`.
- **Read by:** nothing.
- **Tests:** `--filter='\bGiving'`

## A new tool

Choose a prefix no existing file uses and give every file it. Put its routes in a file of its own,
`routes/tools/<tool>.php`, required inside the `auth` group, and its styles in a partial of its own,
so neither `routes/web.php` nor `app.scss` grows by more than one line. Add its section here in
the same commit, with "Reads" and "Read by" taken from the code. If it reads another tool's
internals, give the reader a small interface with a test owned by the tool it reads, so a change
on that side fails a test rather than a page.
