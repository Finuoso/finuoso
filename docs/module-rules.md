# Optional tools (modules)

Since 0.4.0 some planning tools are things an account **turns on**: Settings → Tools,
`App\Modules`, the `module:<key>` route middleware. The tools are life insurance, health insurance
and giving (`docs/giving-rules.md`). The budget, tracking worksheet, reports, accounts, savings
goals, debt advisor and retirement planner are the **core** and are always on.

## The module rule

A module is **visibility only**, the accounts-off rule (`docs/architecture.md`) made general.
Turning one off deletes its `user_modules` row and nothing else, so turning it back on restores
every scenario, comparison and saved dashboard widget exactly as they were. Enforcement sits at
the same points the accounts flag uses:

- **Routes**: each tool's routes are one `Route::middleware('module:<key>')` group in
  `routes/web.php`, and `EnsureModuleEnabled` answers **404**, not 403. To that user, the page
  does not exist.
- **The nav**: `App\Support\PlanningMenu` lists the Financial Planning entries, one per enabled module
  among the three core tools, for `partials/nav` (a view composer in `AppServiceProvider`) and for the
  Tools tab.
- **Registries filter, never delete.** A widget, guidance rule or explainer declares `module()`
  beside `requiresAccounts()`, and `WidgetRegistry`, `GuidanceRegistry` and `ExplainRegistry`
  drop it from `available()` while `all()` stays complete. A saved `life-insurance` widget row
  or a stale `/explain/insurance.needed` link must keep resolving, and an unguarded lookup is
  the bug the accounts-off rule records.
- **Validation refuses, it does not only hide.** `GoalTargetSource::available()` leaves the
  insurance-gap source out of the picker, and `SavingsGoalController` refuses it on save and
  404s its estimate.
- **The guidance snapshot** is cached per user and built from `available()`, so the toggle drops
  it (`GuidanceEvaluator::forget()`), the same as the accounts toggle does.

Help is **never** filtered (the no-filter rule in `docs/help-rules.md`): somebody reads about a tool
while deciding whether to turn it on. The **data export** always includes a tool's data whether
it is on or not. Turning a tool off is not a way to make the account forget it.

## The two-layer rule

The **operator** decides what the instance offers: `FINUOSO_MODULES` in `.env`
(`.env.selfhost.example` shows it) → `finuoso.modules.offered`, a comma list, with unset meaning
every module and `none` meaning nothing. Each **user** enables what they want from that set. `ModuleRegistry::enabledFor()` is
the intersection, and it is the one question every enforcement point asks
(`CurrentUser::moduleEnabled()`). A module the operator stops offering is off for everyone, and
its rows and data are left alone. Offering it again restores each person's own choice, which
is why "not offered" never deletes `user_modules` rows.

## The menu order rule

The Tools tab's **Menu order** list is the Financial Planning menu, dragged into the reader's own order
(the list order rule in `docs/frontend-rules.md`) and stored as entry keys in `user_settings.tool_order`.
**Not:** a position on `user_modules`, whose row goes when a tool is turned off and which the core tools
never have. `PlanningMenu` passes over a stored key the menu does not currently hold, so a tool turned off
and on again finds its place, and puts one the order never named where the default order has it, so a new
tool needs nothing here. The cards above the list keep the registry's order.

## Who starts with what

A **new** account starts with the core only. The first-run setup's last step offers the tools,
every box unticked, so a new account hears they exist without any being turned on for it (the
first-run setup rule in `docs/budget-planner-rules.md`). Every account that existed when the
`create_user_modules` migration ran was given both insurance tools, so the upgrade changed
nothing for anybody already signed up. The migration names its keys literally rather than
reading the registry, because a migration has to mean the same thing forever.

`UserFactory` enables every module (the migrated state, not the sign-up state). A test of a new
account or of a tool being off uses `User::factory()->coreOnly()`, a callback rather than a flag
because a factory rebuilds itself on every `state()` and only callbacks survive. `ModuleTest`
pins that a real sign-up (`/setup`) gets no rows. The demo seeder turns everything on.

## Releasing what reads from a tool

A tool can be read *from* by the core. Today the only case is a savings goal whose target is
worked out from a life-insurance coverage gap. `Module::linkedRecords()` names such records and
`releaseLinks()` detaches them, the `AccountLinkReleaser` shape. Turning the tool off is refused
while one exists unless the Tools tab's confirm modal posts `release_links`. For the goal,
releasing means dropping `target_source` and `target_derivation`: `target_amount` is
authoritative (the derived-target rule), so the goal keeps the figure it shows today.

The operator layer has no confirm modal, so the readers check too.
`GoalTargetEstimator::refresh()` answers null for a source whose tool is off, which makes such
a goal read as a typed target everywhere: the savings page, `goal-target-drifted`, and
`retarget()` (404). A number a hidden tool computes must not go on moving a visible one.

The dependency runs one way on purpose. A module may read the core (life insurance reads
debts, accounts and retirement), but nothing in the core may *need* a module. That is why debt,
retirement and savings goals are not modules: each is read by several other features
(`PaymentCapacityService`, `CloseoutService`, the insurance projector, `NetWorthWidget`), and
making one optional would turn every one of those contacts into a release step.

## Adding a module

1. A class in `app/Modules/` extending `Module`, and a line in `ModuleRegistry::TYPES`. Keys are
   append-only, since a stored row has to keep resolving.
2. Its routes in one `module:<key>` group.
3. `module()` on each widget, guidance rule and explainer it owns.
4. If anything in the core reads from it, `linkedRecords()` and `releaseLinks()`, plus a guard in
   that reader for the not-offered case.
5. A help topic, named by `helpKey()`, and a row in `ModuleTest`'s coverage.
6. Its section in `docs/tool-ownership.md`: the files it owns, what it reads and what reads it.

No migration is needed: a module is a row, not a column.

## Why the contract is internal

A self-hosted install runs published images, so a user can never install *code*. "Install"
means turning on a tool the image already carries. A tool from outside the repository would
mean an operator-installed Composer package running with full access to everybody's financial
data, and every change to `Module` would be a breaking change for someone else's code. Until at
least two modules have been built on the contract without it changing, new tools arrive as
contributions to this repository. ROADMAP records the condition for revisiting that.
