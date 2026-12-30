<?php

use App\Http\Controllers\AccountController;
use App\Http\Controllers\AssetController;
use App\Http\Controllers\Auth\FirstRunSetupController;
use App\Http\Controllers\Auth\InviteAcceptController;
use App\Http\Controllers\Auth\SocialAuthController;
use App\Http\Controllers\BackfillController;
use App\Http\Controllers\BalanceReviewController;
use App\Http\Controllers\BankConnectionController;
use App\Http\Controllers\BankReviewController;
use App\Http\Controllers\BudgetController;
use App\Http\Controllers\BudgetEntryController;
use App\Http\Controllers\BudgetItemController;
use App\Http\Controllers\BudgetItemSuggestionController;
use App\Http\Controllers\BudgetPlanWizardController;
use App\Http\Controllers\BudgetWalkthroughController;
use App\Http\Controllers\BudgetYearController;
use App\Http\Controllers\CategoryAliasController;
use App\Http\Controllers\CategoryController;
use App\Http\Controllers\CategoryRuleController;
use App\Http\Controllers\CategorySetupController;
use App\Http\Controllers\CspReportController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DashboardWidgetController;
use App\Http\Controllers\DebtAccountController;
use App\Http\Controllers\DebtAdvisorController;
use App\Http\Controllers\DebtCloseoutController;
use App\Http\Controllers\DebtPlanActionController;
use App\Http\Controllers\DebtPlanController;
use App\Http\Controllers\EmailChangeController;
use App\Http\Controllers\EmailUnsubscribeController;
use App\Http\Controllers\EnactmentController;
use App\Http\Controllers\EnactmentItemController;
use App\Http\Controllers\ExplainController;
use App\Http\Controllers\FeedbackController;
use App\Http\Controllers\GivingAllocationController;
use App\Http\Controllers\GivingBudgetController;
use App\Http\Controllers\GivingCauseController;
use App\Http\Controllers\GivingController;
use App\Http\Controllers\GivingPlanController;
use App\Http\Controllers\GuidanceActionController;
use App\Http\Controllers\GuidanceController;
use App\Http\Controllers\GuidancePageController;
use App\Http\Controllers\HealthCareNeedController;
use App\Http\Controllers\HealthComparisonController;
use App\Http\Controllers\HealthCoverageOptionController;
use App\Http\Controllers\HealthInsuranceController;
use App\Http\Controllers\HealthMemberController;
use App\Http\Controllers\HealthPlanController;
use App\Http\Controllers\HealthScenarioController;
use App\Http\Controllers\HelpController;
use App\Http\Controllers\ImportController;
use App\Http\Controllers\ImportLayoutController;
use App\Http\Controllers\InsuranceLineItemController;
use App\Http\Controllers\InsuranceNeedsWizardController;
use App\Http\Controllers\InsurancePolicyController;
use App\Http\Controllers\InsurancePolicyPlanController;
use App\Http\Controllers\InsuranceScenarioController;
use App\Http\Controllers\InvitationController;
use App\Http\Controllers\LedgerBalanceController;
use App\Http\Controllers\LedgerController;
use App\Http\Controllers\LedgerExportController;
use App\Http\Controllers\LedgerRuleController;
use App\Http\Controllers\LedgerSuggestionController;
use App\Http\Controllers\LegalController;
use App\Http\Controllers\LifeInsuranceController;
use App\Http\Controllers\ModuleController;
use App\Http\Controllers\PromptController;
use App\Http\Controllers\ReportController;
use App\Http\Controllers\RetirementAccountController;
use App\Http\Controllers\RetirementController;
use App\Http\Controllers\RetirementMilestoneController;
use App\Http\Controllers\RetirementStrategyController;
use App\Http\Controllers\SavingsGoalCloseoutController;
use App\Http\Controllers\SavingsGoalController;
use App\Http\Controllers\SecuritySettingsController;
use App\Http\Controllers\SessionKeepAliveController;
use App\Http\Controllers\SettingsController;
use App\Http\Controllers\SituationController;
use App\Http\Controllers\StarterSetupController;
use App\Http\Controllers\SystemStatusController;
use App\Http\Controllers\TrackingController;
use App\Http\Controllers\TrackingCsvController;
use App\Http\Controllers\TransactionBulkController;
use App\Http\Controllers\TransactionController;
use App\Http\Controllers\TransferAnalyzerController;
use App\Http\Controllers\UserAdminController;
use App\Http\Controllers\UserDataController;
use App\Http\Controllers\UserDataRestoreController;
use App\Http\Middleware\RequiresRecentAuthentication;
use App\Http\Middleware\RequiresTwoFactorForAdmins;
use Illuminate\Support\Facades\Route;

Route::middleware(['guest', 'throttle:10,1'])->group(function () {
    Route::get('/invite/{token}', [InviteAcceptController::class, 'show'])->name('invite.show');
    Route::post('/invite/{token}', [InviteAcceptController::class, 'store'])->name('invite.store');
    Route::get('/invite/{token}/google', [InviteAcceptController::class, 'startGoogle'])->name('invite.google');

    // First-run setup: 404 once the install has an administrator (App\Support\FirstRunSetup).
    Route::get('/setup', [FirstRunSetupController::class, 'show'])->name('setup.show');
    Route::post('/setup', [FirstRunSetupController::class, 'store'])->name('setup.store');
});

// Passkey ceremonies are registered by Fortify — /passkeys/login
// for guests and /user/passkeys for management. config/fortify.php carries the
// middleware, throttle and relying-party pinning; there is nothing to declare here.

// Deliberately outside the guest/auth groups: guests use these to sign in,
// and signed-in users use the same pair to link a provider from settings.
// Throttled at the invite group's rate — the callback is unauthenticated, takes
// attacker-supplied state, and reaches out to Google on each hit.
Route::get('/auth/{provider}/redirect', [SocialAuthController::class, 'redirect'])
    ->middleware('throttle:10,1')
    ->whereIn('provider', config('services.socialite_providers', []))->name('social.redirect');
Route::get('/auth/{provider}/callback', [SocialAuthController::class, 'callback'])
    ->middleware('throttle:10,1')
    ->whereIn('provider', config('services.socialite_providers', []))->name('social.callback');

// Where the browser reports a Content-Security-Policy violation. Outside the
// auth group because the browser posts these without credentials, and a report
// from the sign-in page is one of the more interesting ones — which also makes
// it an unauthenticated write, hence the tight throttle. The controller writes
// nothing it was handed; see its docblock.
Route::post('/csp-report', [CspReportController::class, 'store'])
    ->middleware('throttle:20,1')->name('csp.report');

// An email's unsubscribe link: outside every group, since the reader is often
// signed out, and proved by its signature, which the controller checks so a bad
// link gets a page rather than a 403. The GET only asks; the POST writes, and is
// what a mail client's own Unsubscribe button sends (exempt from the CSRF check in
// bootstrap/app.php). The unsubscribe rule in docs/architecture.md.
Route::get('/email/unsubscribe/{user}/{list}', [EmailUnsubscribeController::class, 'show'])
    ->whereNumber('user')->middleware('throttle:20,1')->name('email.unsubscribe');
Route::post('/email/unsubscribe/{user}/{list}', [EmailUnsubscribeController::class, 'update'])
    ->whereNumber('user')->middleware('throttle:20,1')->name('email.unsubscribe.update');

// Outside every group on purpose: the moment somebody most wants to read a
// privacy policy is while deciding whether to accept an invitation, which is
// before they have an account — and the whole help corpus sits behind `auth`.
// Readable signed in as well, since the About page links here.
Route::get('/{document}', [LegalController::class, 'show'])
    ->whereIn('document', ['privacy', 'terms'])
    ->name('legal.show');

Route::middleware('auth')->group(function () {
    // Resolves the user's landing-page preference; every post-auth redirect aims here.
    Route::get('/', [SettingsController::class, 'home'])->name('home');

    Route::get('/dashboard', [DashboardController::class, 'index'])->name('dashboard');

    // resources/js/idle-session.js's "are you still there?" round trip — see
    // SessionKeepAliveController.
    Route::post('/session/keep-alive', SessionKeepAliveController::class)->name('session.keep-alive');

    Route::redirect('/settings', '/settings/general');
    Route::get('/settings/general', [SettingsController::class, 'general'])->name('settings.general');
    Route::put('/settings/general', [SettingsController::class, 'updateGeneral'])->name('settings.general.update');
    Route::put('/settings/timezone', [SettingsController::class, 'detectTimezone'])->name('settings.timezone.detect');
    Route::delete('/settings/general/ledger-data', [SettingsController::class, 'destroyLedgerData'])
        ->name('settings.general.ledger-data.destroy');
    // Settings → Tools: the optional planning tools (docs/module-rules.md).
    // Outside every module group, or a tool that is off could not be turned on.
    Route::get('/settings/tools', [ModuleController::class, 'index'])->name('settings.tools');
    // Before {module}, which would otherwise match it.
    Route::put('/settings/tools/order', [ModuleController::class, 'order'])->name('settings.tools.order');
    Route::put('/settings/tools/{module}', [ModuleController::class, 'update'])
        ->where('module', '[a-z0-9-]+')->name('settings.tools.update');
    Route::get('/settings/appearance', [SettingsController::class, 'appearance'])->name('settings.appearance');
    Route::put('/settings/appearance', [SettingsController::class, 'updateAppearance'])->name('settings.appearance.update');
    // The remembered CSV import-name → category mappings, moved here from the
    // deprecated /categories page — see CategoryAliasController.
    Route::get('/settings/import-mappings', [CategoryAliasController::class, 'index'])->name('settings.import-mappings');
    // The page itself is open — it is a tab in the strip, and a tab that bounces
    // you somewhere else is a dead end. It also must not be guarded, or a
    // passwordless account meeting the guard would be redirected to the page
    // that redirected it.
    Route::get('/settings/data', [UserDataController::class, 'index'])->name('settings.data');

    // The three *actions* are another matter. An export is the entire financial
    // history in one file and a deletion cannot be undone, so neither may be
    // reachable from a stolen idle session — the same rule passkey enrollment
    // and the first password-set already follow.
    Route::middleware(RequiresRecentAuthentication::class.':data')->group(function () {
        Route::get('/settings/data/export.zip', [UserDataController::class, 'exportCsv'])
            ->name('settings.data.export.csv');
        Route::get('/settings/data/export.json', [UserDataController::class, 'exportJson'])
            ->name('settings.data.export.json');
        Route::delete('/settings/data', [UserDataController::class, 'destroy'])
            ->name('settings.data.destroy');

        // Restore from an export: upload, review, confirm. Behind the same
        // fresh factor, since a restore writes an entire financial history,
        // and throttled because reading a large file costs seconds of work.
        Route::post('/settings/data/restore', [UserDataRestoreController::class, 'upload'])
            ->middleware('throttle:10,1')->name('settings.data.restore.upload');
        Route::get('/settings/data/restore', [UserDataRestoreController::class, 'show'])
            ->name('settings.data.restore');
        Route::post('/settings/data/restore/confirm', [UserDataRestoreController::class, 'store'])
            ->middleware('throttle:10,1')->name('settings.data.restore.store');
        Route::delete('/settings/data/restore', [UserDataRestoreController::class, 'destroy'])
            ->name('settings.data.restore.destroy');
    });

    Route::get('/settings/about', [SettingsController::class, 'about'])->name('settings.about');
    // Not a Settings tab: every per-view toggle posts here from the page it acts
    // on — see App\Support\ViewPreference.
    Route::put('/settings/view-preference', [SettingsController::class, 'updateViewPreference'])
        ->name('settings.view-preference.update');

    // The guidance deep dive — every rule and where it stands, reached from the
    // account dropdown rather than the main nav. Refresh recomputes the cached
    // snapshot and is throttled in the controller, not here: the limit is
    // per-user and one press per cooldown, which `throttle:` cannot express.
    Route::get('/guidance', [GuidancePageController::class, 'index'])->name('guidance.index');
    Route::post('/guidance/refresh', [GuidancePageController::class, 'refresh'])->name('guidance.refresh');

    // What the user says back to a nudge — dismiss / snooze / done / restore. Not
    // a Settings tab either: the buttons sit on whichever surface the nudge
    // appeared on. The key is a GuidanceRegistry key, not a model, so the
    // controller validates it. It does not collide with /guidance/refresh above,
    // which is a POST, but keep it declared second anyway: matching a literal
    // path before a wildcard is one less thing to reason about if a verb moves.
    Route::put('/guidance/{key}', [GuidanceController::class, 'update'])
        ->where('key', '[a-z0-9-]+')->name('guidance.update');
    // Carrying out what a nudge offers, apart from answering it: this one writes to
    // the reader's own records (the act-in-place rule in docs/guidance-framework.md).
    Route::post('/guidance/{key}/act', [GuidanceActionController::class, 'store'])
        ->where('key', '[a-z0-9-]+')->name('guidance.act');

    // What the user says back to a sign-in prompt — acted / dismiss / later. A
    // PromptRegistry key, not a model; 404s while FINUOSO_PROMPTS_ENABLED is off.
    // Its own path rather than a guidance action, because a prompt is not
    // guidance (docs/prompt-rules.md).
    Route::put('/prompts/{key}', [PromptController::class, 'update'])
        ->where('key', '[a-z0-9-]+')->name('prompts.update');

    // "Show my math": how one figure on a page was worked out. The key is an
    // ExplainRegistry key rather than a model, so the controller resolves it —
    // and the pattern admits the dot those keys carry, since a bare {key} would
    // still match but nothing else in this file leaves that implicit.
    Route::get('/explain/{key}', [ExplainController::class, 'show'])
        ->where('key', '[a-z0-9.-]+')->name('explain.show');

    // The documentation. One route per topic serving two surfaces — a page for a
    // reader who went looking, JSON for the <x-help-link> modal — because a topic
    // has to be linkable and two URLs for one article is a choice nobody should
    // have to make when writing a link. The key is a filename in resources/help,
    // not a model, so the controller resolves it.
    Route::get('/help', [HelpController::class, 'index'])->name('help.index');
    // A chapter is a HelpCategory, bound by its value, so an unknown one is a
    // 404 before the controller runs. Its own path segment rather than a key
    // shape, because two chapter slugs are also topic keys.
    Route::get('/help/chapter/{chapter}', [HelpController::class, 'chapter'])->name('help.chapter');
    // Where the account menu's Help goes: the topic about the page the reader
    // was on, or the index when no topic claims it. A redirect rather than a
    // link resolved while the navbar renders, because resolving means reading
    // the whole corpus and the navbar renders on every page.
    Route::get('/help/for/{page}', [HelpController::class, 'forPage'])
        ->where('page', '[A-Za-z0-9._-]+')->name('help.for');
    Route::get('/help/{key}', [HelpController::class, 'show'])
        ->where('key', '[a-z0-9-]+')->name('help.show');

    // Follow-ups: what applying a plan or a strategy left the user to do out in
    // the world. Reached from the account dropdown beside Suggestions, and from
    // a card on the two tabs that produce them. Deliberately not behind
    // `accounts-enabled` — a phone call to a card issuer has nothing to do with
    // whether the ledger is switched on.
    Route::get('/follow-ups', [EnactmentController::class, 'index'])->name('enactment.index');
    Route::put('/follow-ups/{item}', [EnactmentItemController::class, 'update'])->name('enactment.update');
    Route::delete('/follow-ups/{item}', [EnactmentItemController::class, 'destroy'])->name('enactment.destroy');

    // Confirming the figures Finuoso holds but cannot watch — a debt's balance
    // and minimum, a manual goal's saved-so-far. Deliberately **not** behind
    // `accounts-enabled`: an unlinked debt and a manual goal both exist with
    // the ledger off, and those readers have no other source of truth at all.
    Route::get('/balances', [BalanceReviewController::class, 'index'])->name('balances.index');
    Route::put('/balances', [BalanceReviewController::class, 'update'])->name('balances.update');

    // What a household owns beyond its accounts: a home, a vehicle. Counted in
    // net worth and nothing else (the asset rule, docs/asset-rules.md). Not
    // behind `accounts-enabled` for the debts' reason — a house exists whether
    // or not the ledger is on — and not a module, since a user with no assets
    // already sees nothing of it but one link on the net worth widget.
    Route::get('/assets', [AssetController::class, 'index'])->name('assets.index');
    Route::post('/assets', [AssetController::class, 'store'])->name('assets.store');
    Route::put('/assets/{asset}', [AssetController::class, 'update'])->name('assets.update');
    Route::delete('/assets/{asset}', [AssetController::class, 'destroy'])->name('assets.destroy');

    require __DIR__.'/tools/bills.php';

    // Fired from the navbar's Feedback modal — no page of its own, just mails the
    // dev team and redirects back to wherever it was opened from. Throttled on its
    // own rather than leaning on the global 300/min: every post queues a mail
    // through the operator's own Resend account, so an authenticated user could
    // otherwise spend its quota and its sending reputation. Per minute and per
    // day: the `feedback` limiter in AppServiceProvider.
    Route::post('/feedback', [FeedbackController::class, 'store'])
        ->middleware('throttle:feedback')
        ->name('feedback.store');

    Route::get('/settings/security', [SecuritySettingsController::class, 'index'])->name('settings.security');
    Route::delete('/settings/security/other-sessions', [SecuritySettingsController::class, 'destroyOtherSessions'])
        ->name('settings.security.other-sessions');
    Route::delete('/settings/security/connected-apps/{token}', [SecuritySettingsController::class, 'destroyConnectedApp'])
        ->name('settings.security.connected-apps.destroy');
    // A stolen idle session must not be able to detach a second-factor-bypassing
    // sign-in method any more than it can add one — see the step-up rule in
    // RequiresRecentAuthentication and the linking half in SocialAuthController.
    Route::delete('/settings/security/social/{identity}', [SocialAuthController::class, 'unlink'])
        ->middleware(RequiresRecentAuthentication::class.':social')
        ->name('settings.security.social.unlink');
    // The email-change rule (docs/user-accounts.md). Asking needs a recent
    // sign-in, since an idle session must not be able to move where password
    // resets go; cancelling takes nothing away and needs none. The link's two
    // routes sit inside `auth` too, so only the account that asked can use it.
    Route::post('/settings/security/email', [EmailChangeController::class, 'store'])
        ->middleware([RequiresRecentAuthentication::class.':email', 'throttle:6,1'])
        ->name('settings.security.email.store');
    Route::delete('/settings/security/email', [EmailChangeController::class, 'destroy'])
        ->name('settings.security.email.destroy');
    Route::get('/settings/security/email/{token}', [EmailChangeController::class, 'show'])
        ->middleware('throttle:10,1')
        ->name('settings.security.email.show');
    Route::put('/settings/security/email/{token}', [EmailChangeController::class, 'update'])
        ->middleware('throttle:10,1')
        ->name('settings.security.email.update');

    // Admin-only, and outside the settings tab shell exactly as invitations is
    // — see docs/status-reporting.md. Aggregates only; nothing here reads a
    // user's rows.
    //
    // RequiresTwoFactorForAdmins sits *after* the `can:` on each of the three
    // admin groups, and the order is load-bearing: a non-admin must get the
    // ordinary 403 rather than being sent to enroll 2FA for a page they could
    // never reach. It redirects rather than refusing — see the class.
    Route::middleware(['can:view-system-status', RequiresTwoFactorForAdmins::class])->group(function () {
        Route::get('/settings/status', [SystemStatusController::class, 'index'])->name('settings.status');
    });

    Route::middleware(['can:manage-invitations', RequiresTwoFactorForAdmins::class])->group(function () {
        Route::get('/settings/invitations', [InvitationController::class, 'index'])->name('settings.invitations');
        Route::post('/settings/invitations', [InvitationController::class, 'store'])->name('settings.invitations.store');
        Route::delete('/settings/invitations/{invitation}', [InvitationController::class, 'destroy'])->name('settings.invitations.destroy');
    });
    // The operator's lever over an existing account. Outside the tab shell, the
    // invitations shape. This is the one admin surface that reads another user's
    // row — App\Support\AdminUserRow states the bound on what it may read, and
    // AdminSurfaceTest holds it.
    Route::middleware(['can:manage-users', RequiresTwoFactorForAdmins::class])->group(function () {
        Route::get('/settings/users', [UserAdminController::class, 'index'])->name('settings.users');

        // The three writes carry the step-up guard; the page deliberately does
        // not, or the guard's own fallback would redirect to the page that
        // redirected it — the loop /settings/data already records.
        Route::middleware(RequiresRecentAuthentication::class.':admin')->group(function () {
            Route::post('/settings/users/{user}/suspension', [UserAdminController::class, 'suspend'])
                ->name('settings.users.suspend');
            Route::delete('/settings/users/{user}/suspension', [UserAdminController::class, 'reinstate'])
                ->name('settings.users.reinstate');
            Route::delete('/settings/users/{user}/sessions', [UserAdminController::class, 'revokeSessions'])
                ->name('settings.users.sessions.destroy');
        });
    });

    Route::post('/dashboard/widgets', [DashboardWidgetController::class, 'store'])->name('dashboard.widgets.store');
    Route::post('/dashboard/widgets/defaults', [DashboardWidgetController::class, 'restore'])->name('dashboard.widgets.restore');
    Route::delete('/dashboard/hint', [DashboardWidgetController::class, 'dismissHint'])->name('dashboard.hint.dismiss');
    Route::put('/dashboard/widgets/order', [DashboardWidgetController::class, 'order'])->name('dashboard.widgets.order');
    // After /order, which the {widget} wildcard would otherwise match.
    Route::put('/dashboard/widgets/{widget}', [DashboardWidgetController::class, 'update'])->name('dashboard.widgets.update');
    Route::delete('/dashboard/widgets/{widget}', [DashboardWidgetController::class, 'destroy'])->name('dashboard.widgets.destroy');

    // Placeholder routes — each is replaced as its phase lands
    Route::get('/api/budget-years', [BudgetYearController::class, 'index'])->name('budget.years');
    // Registered above the optional-parameter route below. That route's
    // whereNumber already keeps it from swallowing this one; ordering keeps that
    // true if the constraint ever goes.
    Route::get('/budget/manage', [BudgetYearController::class, 'manage'])->name('budget.manage');
    // The guided way to add a year — Manage Budgets' Add made into a flow, so a
    // year is still created from /budget/manage and nowhere else (the Manage
    // Budgets rule). Back and Next share the step action; only save() writes.
    Route::get('/budget/manage/plan/{year}', [BudgetPlanWizardController::class, 'start'])
        ->whereNumber('year')->name('budget.plan.start');
    Route::post('/budget/manage/plan/{year}/step', [BudgetPlanWizardController::class, 'step'])
        ->whereNumber('year')->name('budget.plan.step');
    Route::post('/budget/manage/plan/{year}/save', [BudgetPlanWizardController::class, 'save'])
        ->whereNumber('year')->name('budget.plan.save');
    // First-run setup: categories, accounts and a first budget for an account
    // that has no categories yet. Refused once any exist. Static segments, so
    // the whereNumber route below can never read "setup" as a year.
    Route::get('/budget/setup', [StarterSetupController::class, 'start'])->name('budget.setup.start');
    Route::post('/budget/setup/step', [StarterSetupController::class, 'step'])->name('budget.setup.step');
    Route::post('/budget/setup/save', [StarterSetupController::class, 'save'])->name('budget.setup.save');
    Route::get('/budget/{year?}', [BudgetController::class, 'index'])
        ->whereNumber('year')->name('budget.index');
    Route::post('/budget/{year}', [BudgetYearController::class, 'store'])
        ->whereNumber('year')->name('budget.year.store');
    Route::get('/budget/{year}/deletion-impact', [BudgetYearController::class, 'deletionImpact'])
        ->whereNumber('year')->name('budget.year.impact');
    Route::delete('/budget/{year}', [BudgetYearController::class, 'destroy'])
        ->whereNumber('year')->name('budget.year.destroy');
    Route::put('/budget/{year}/categories/{category}', [BudgetEntryController::class, 'update'])
        ->whereNumber('year')->name('budget.entry.update');
    Route::get('/budget/{year}/categories/{category}/items', [BudgetItemController::class, 'index'])
        ->whereNumber('year')->name('budget.items.index');
    Route::post('/budget/{year}/categories/{category}/items', [BudgetItemController::class, 'store'])
        ->whereNumber('year')->name('budget.items.store');
    Route::delete('/budget/{year}/categories/{category}/items', [BudgetItemController::class, 'destroyAll'])
        ->whereNumber('year')->name('budget.items.destroyAll');
    Route::post('/budget/{year}/categories/{category}/items/batch', [BudgetItemController::class, 'storeMany'])
        ->whereNumber('year')->name('budget.items.storeMany');
    // Seeds only, never a write — the debts.charge-observation shape. Behind
    // accounts-enabled because it reads the ledger; the batch write above is
    // not, since what it stores are ordinary items.
    Route::get('/budget/{year}/categories/{category}/items/suggestions', [BudgetItemSuggestionController::class, 'index'])
        ->whereNumber('year')
        ->middleware('accounts-enabled')
        ->name('budget.items.suggestions');
    Route::put('/budget-items/{item}', [BudgetItemController::class, 'update'])->name('budget.items.update');
    Route::delete('/budget-items/{item}', [BudgetItemController::class, 'destroy'])->name('budget.items.destroy');
    Route::get('/categories', [CategoryController::class, 'index'])->name('categories.index');
    Route::post('/categories', [CategoryController::class, 'store'])->name('categories.store');
    Route::post('/categories/sample', [CategorySetupController::class, 'store'])->name('categories.sample');
    Route::put('/categories/order', [CategoryController::class, 'order'])->name('categories.order');
    Route::put('/categories/group', [CategoryController::class, 'renameGroup'])->name('categories.group.rename');
    Route::get('/categories/{category}/deletion-impact', [CategoryController::class, 'deletionImpact'])
        ->name('categories.deletion-impact');
    Route::put('/categories/{category}', [CategoryController::class, 'update'])->name('categories.update');
    Route::delete('/categories/{category}', [CategoryController::class, 'destroy'])->name('categories.destroy');
    Route::put('/category-aliases/{alias}', [CategoryAliasController::class, 'update'])
        ->name('category-aliases.update');
    Route::delete('/category-aliases/{alias}', [CategoryAliasController::class, 'destroy'])
        ->name('category-aliases.destroy');
    // Deliberately outside the accounts-enabled group: a layout is per account,
    // but forgetting one is housekeeping on the Import Memory page, which a user
    // who has just turned Accounts off can still reach. The card itself scopes
    // through Account::visible(), so there is nothing listed to forget while the
    // ledger is hidden — see the accounts-off rule.
    Route::delete('/import-layouts/{layout}', [ImportLayoutController::class, 'destroy'])
        ->name('import-layouts.destroy');
    // Outside accounts-enabled for the layouts' reason: forgetting a dismissed
    // suggestion is housekeeping, and the CSV importer reads the list too.
    Route::delete('/dismissed-suggestions/{dismissal}', [LedgerSuggestionController::class, 'destroy'])
        ->name('dismissed-suggestions.destroy');
    Route::delete('/refused-transfer-pairs/{pair}', [LedgerSuggestionController::class, 'destroyPair'])
        ->name('refused-transfer-pairs.destroy');
    Route::post('/category-rules', [CategoryRuleController::class, 'store'])->name('category-rules.store');
    Route::put('/category-rules/order', [CategoryRuleController::class, 'order'])->name('category-rules.order');
    Route::put('/category-rules/{rule}', [CategoryRuleController::class, 'update'])->name('category-rules.update');
    Route::delete('/category-rules/{rule}', [CategoryRuleController::class, 'destroy'])->name('category-rules.destroy');
    Route::get('/tracking/{year?}', [TrackingController::class, 'index'])
        ->whereNumber('year')->name('tracking.index');
    Route::put('/tracking/{year}/{category}/{month}', [TrackingController::class, 'upsertCell'])
        ->whereNumber('year')->whereNumber('month')->name('tracking.cell');
    // The ledger popover's list; reads the ledger, so behind accounts-enabled.
    Route::get('/tracking/{year}/{category}/{month}/transactions', [TrackingController::class, 'cellTransactions'])
        ->whereNumber('year')->whereNumber('month')
        ->middleware('accounts-enabled')
        ->name('tracking.cell.transactions');
    // The month actions' destructive half. Deliberately *not* behind
    // accounts-enabled: removing your own worksheet figures has nothing to do
    // with the ledger. Its companion — filling those months from the ledger —
    // is the backfill hub's own adoption scoped to a selection, and stays
    // gated where it already is.
    Route::get('/tracking/{year}/clear-impact', [TrackingController::class, 'clearImpact'])
        ->whereNumber('year')->name('tracking.clear.impact');
    Route::delete('/tracking/{year}/months', [TrackingController::class, 'clearMonths'])
        ->whereNumber('year')->name('tracking.months.clear');
    // Filling them from the budget reads only the budget, so it is not gated
    // either. Fill from ledger's only-empty-cells rule, shared through
    // App\Support\WorksheetFill.
    Route::get('/tracking/{year}/budget-impact', [TrackingController::class, 'budgetImpact'])
        ->whereNumber('year')->name('tracking.budget.impact');
    Route::post('/tracking/{year}/months/fill-from-budget', [TrackingController::class, 'fillFromBudget'])
        ->whereNumber('year')->name('tracking.months.fill-budget');
    Route::get('/tracking/{year}/copy-impact', [TrackingController::class, 'copyImpact'])
        ->whereNumber('year')->name('tracking.copy.impact');
    Route::post('/tracking/{year}/months/copy', [TrackingController::class, 'copyMonth'])
        ->whereNumber('year')->name('tracking.months.copy');
    Route::get('/tracking/{year}/export', [TrackingCsvController::class, 'export'])
        ->whereNumber('year')->name('tracking.export');
    Route::get('/tracking/{year}/import', [TrackingCsvController::class, 'create'])
        ->whereNumber('year')->name('tracking.import.create');
    Route::post('/tracking/{year}/import/preview', [TrackingCsvController::class, 'preview'])
        ->whereNumber('year')->name('tracking.import.preview');
    Route::post('/tracking/{year}/import', [TrackingCsvController::class, 'commit'])
        ->whereNumber('year')->name('tracking.import.commit');
    Route::get('/reports/budget/{year?}', [ReportController::class, 'budget'])
        ->whereNumber('year')->name('reports.budget');
    // The CSV half of the report's Export modal; the PDF half is the browser's
    // own print pipeline and needs no route. Safe beside the {year?} route above
    // because that one is whereNumber, so "export" can never be read as a year.
    Route::get('/reports/budget/{year}/export', [ReportController::class, 'exportCsv'])
        ->whereNumber('year')->name('reports.budget.export');
    // One route per report (App\Enums\BudgetReport), each taking the year as its
    // only parameter so <x-year-nav> can move between years without leaving the
    // report. The year is required here: a bare /reports/budget is the Summary.
    Route::get('/reports/budget/{year}/focus', [ReportController::class, 'focus'])
        ->whereNumber('year')->name('reports.budget.focus');
    Route::get('/reports/budget/{year}/forecast', [ReportController::class, 'forecast'])
        ->whereNumber('year')->name('reports.budget.forecast');
    Route::get('/reports/budget/{year}/month', [ReportController::class, 'month'])
        ->whereNumber('year')->name('reports.budget.month');
    Route::get('/reports/budget/{year}/accuracy', [ReportController::class, 'accuracy'])
        ->whereNumber('year')->name('reports.budget.accuracy');
    Route::get('/reports/budget/{year}/seasonality', [ReportController::class, 'seasonality'])
        ->whereNumber('year')->name('reports.budget.seasonality');
    Route::get('/reports/budget/{year}/planner', [ReportController::class, 'planner'])
        ->whereNumber('year')->name('reports.budget.planner');
    // The budget review walk-through: three of the reports above, a screen
    // each, for one tracked month (?month=, ?step=). GET because it writes
    // nothing; not a report of its own, so it is not in BudgetReport.
    Route::get('/reports/budget/{year}/walkthrough', [BudgetWalkthroughController::class, 'show'])
        ->whereNumber('year')->name('reports.budget.walkthrough');
    // One line in detail. The category names the page, as {scenario} does on
    // the insurance pages, so it is a path segment; optional, because the report
    // selector links here by year alone and lands on the busiest line. A
    // ?category= query from an older link is still read.
    Route::get('/reports/budget/{year}/category/{category?}', [ReportController::class, 'category'])
        ->whereNumber(['year', 'category'])->name('reports.budget.category');
    // Backfilling past years. Not behind accounts-enabled — estimating a year
    // and importing a worksheet CSV need no ledger; only the adoption below does.
    Route::get('/backfill', [BackfillController::class, 'index'])->name('backfill.index');
    Route::get('/backfill/{year}/estimate', [BackfillController::class, 'estimate'])
        ->whereNumber('year')->name('backfill.estimate');
    // The review's Back button. A POST rather than a link to the GET above,
    // because going back must return the figures the user typed rather than
    // re-seeding the grid from scratch and discarding them.
    Route::post('/backfill/{year}/estimate/edit', [BackfillController::class, 'estimate'])
        ->whereNumber('year')->name('backfill.edit');
    Route::post('/backfill/{year}/estimate/review', [BackfillController::class, 'review'])
        ->whereNumber('year')->name('backfill.review');
    Route::post('/backfill/{year}/estimate/save', [BackfillController::class, 'commit'])
        ->whereNumber('year')->name('backfill.commit');
    // throttle:expensive-page on the two Overviews and the analyzer: each
    // composes a real projection per request rather than reading one. See the
    // limiter's own note in AppServiceProvider for why these get a per-minute
    // ceiling and the simulation below gets a tighter budget.
    // Your situation: the facts about the person, and the one endpoint every
    // page that asks for some of them posts to (docs/situation-rules.md).
    Route::get('/situation', [SituationController::class, 'index'])->name('situation.index');
    Route::put('/situation', [SituationController::class, 'update'])->name('situation.update');
    Route::post('/situation/decline', [SituationController::class, 'decline'])->name('situation.decline');
    Route::get('/retirement', [RetirementController::class, 'index'])
        ->middleware('throttle:expensive-page')->name('retirement.index');
    Route::get('/retirement/accounts', [RetirementController::class, 'accounts'])->name('retirement.accounts');
    // One write for both sliders. They compose one curve, so committing half of
    // it and reloading discarded the other half — see the model-commit rule.
    Route::put('/retirement/model', [RetirementController::class, 'updateModel'])->name('retirement.model.update');
    Route::get('/retirement/model/preview', [RetirementController::class, 'modelPreview'])->name('retirement.model.preview');
    // Seed only. The worksheet writes nothing of its own any more: it stages its
    // rows onto the model form and rides the one commit above, so a reader
    // part-way through an exploration no longer loses the other slider to a
    // redirect. See the spend rule.
    Route::get('/retirement/spend/estimate', [RetirementController::class, 'spendEstimate'])->name('retirement.spend.estimate');
    // The one thing on this chart that round-trips, and the reason it has to:
    // a percentile of a distribution of paths is not affine in either slider,
    // so it cannot ride along as coefficients the browser recomposes. It is
    // asked for explicitly and its answer clears when a handle moves. See the
    // Monte Carlo rule.
    Route::get('/retirement/simulation', [RetirementController::class, 'simulation'])
        ->middleware('throttle:retirement-simulation')->name('retirement.simulation');
    Route::post('/retirement-accounts', [RetirementAccountController::class, 'store'])->name('retirement.accounts.store');
    // These two read the ledger, so they go with Accounts; the rest of the tab does not.
    Route::post('/retirement-accounts/link', [RetirementAccountController::class, 'link'])
        ->middleware('accounts-enabled')->name('retirement.accounts.link');
    Route::post('/retirement-accounts/decline', [RetirementAccountController::class, 'decline'])
        ->middleware('accounts-enabled')->name('retirement.accounts.decline');
    Route::put('/retirement-accounts/{account}', [RetirementAccountController::class, 'update'])->name('retirement.accounts.update');
    Route::delete('/retirement-accounts/{account}', [RetirementAccountController::class, 'destroy'])->name('retirement.accounts.destroy');
    Route::get('/retirement/strategies', [RetirementStrategyController::class, 'index'])->name('retirement.strategies.index');
    Route::post('/retirement-strategies', [RetirementStrategyController::class, 'store'])->name('retirement.strategies.store');
    Route::put('/retirement-strategies/{strategy}', [RetirementStrategyController::class, 'update'])->name('retirement.strategies.update');
    Route::delete('/retirement-strategies/{strategy}', [RetirementStrategyController::class, 'destroy'])->name('retirement.strategies.destroy');
    // A plain POST, not a spoofed PUT: applying is an action taken with a
    // strategy, not an edit of one. See the insurance active-plan rule.
    Route::post('/retirement-strategies/{strategy}/apply', [RetirementStrategyController::class, 'apply'])->name('retirement.strategies.apply');
    // Nested for create, because a milestone needs an owner and the two owners
    // mean different things — the situation's are facts every course inherits,
    // a strategy's are that strategy's own proposals. Flat for update and
    // delete, where the id already says which. The debt-plan-actions shape.
    Route::post('/retirement/milestones', [RetirementMilestoneController::class, 'store'])->name('retirement.milestones.store');
    Route::post('/retirement-strategies/{strategy}/milestones', [RetirementMilestoneController::class, 'storeForStrategy'])->name('retirement.strategies.milestones.store');
    Route::put('/retirement-milestones/{milestone}', [RetirementMilestoneController::class, 'update'])->name('retirement.milestones.update');
    Route::delete('/retirement-milestones/{milestone}', [RetirementMilestoneController::class, 'destroy'])->name('retirement.milestones.destroy');
    Route::get('/savings-goals', [SavingsGoalController::class, 'index'])->name('savings-goals.index');
    // Seeds only, never a write — the retirement.spend.estimate shape. Declared
    // before the {goal} routes so a literal segment can never be read as an id.
    Route::get('/savings-goals/target-estimate', [SavingsGoalController::class, 'targetEstimate'])
        ->name('savings-goals.target-estimate');
    Route::post('/savings-goals', [SavingsGoalController::class, 'store'])->name('savings-goals.store');
    Route::put('/savings-goals/{goal}', [SavingsGoalController::class, 'update'])->name('savings-goals.update');
    // Re-basing a derived target is an explicit act, never something that
    // happens on its own — the charge-basis rule's shape. Its own endpoint
    // because the rest of the goal is not in front of the reader when they
    // press it.
    Route::put('/savings-goals/{goal}/target', [SavingsGoalController::class, 'retarget'])
        ->name('savings-goals.retarget');
    // Finishing a goal: the money went where it was going. May close the debt it
    // paid off in the same act — the fifth debt-savings contact, and a moment
    // rather than a link. The preview is the modal's live readout and writes
    // nothing; DELETE is Reopen. See the close-out rule.
    Route::get('/savings-goals/{goal}/close/preview', [SavingsGoalCloseoutController::class, 'preview'])
        ->name('savings-goals.close.preview');
    Route::post('/savings-goals/{goal}/close', [SavingsGoalCloseoutController::class, 'store'])
        ->name('savings-goals.close');
    Route::delete('/savings-goals/{goal}/close', [SavingsGoalCloseoutController::class, 'destroy'])
        ->name('savings-goals.reopen');
    Route::delete('/savings-goals/{goal}', [SavingsGoalController::class, 'destroy'])->name('savings-goals.destroy');
    // The ledger is optional — Settings → General can turn it off for users who
    // budget without linking bank accounts, and then these 404.
    Route::middleware('accounts-enabled')->group(function () {
        Route::get('/accounts', [AccountController::class, 'index'])->name('accounts.index');
        Route::post('/accounts', [AccountController::class, 'store'])->name('accounts.store');
        // Before {account}, which would otherwise match it.
        Route::put('/accounts/order', [AccountController::class, 'order'])->name('accounts.order');
        Route::put('/accounts/{account}', [AccountController::class, 'update'])->name('accounts.update');
        Route::put('/accounts/{account}/close', [AccountController::class, 'close'])->name('accounts.close');
        Route::delete('/accounts/{account}', [AccountController::class, 'destroy'])->name('accounts.destroy');
        Route::get('/accounts/{account}/ledger', [LedgerController::class, 'index'])->name('ledger.index');
        // The ledger's "Doesn't match your bank?" dialog (the set-from-bank rule
        // in docs/bank-sync-rules.md).
        Route::get('/accounts/{account}/bank-balance', [LedgerBalanceController::class, 'show'])->name('ledger.balance.show');
        Route::put('/accounts/{account}/bank-balance', [LedgerBalanceController::class, 'update'])->name('ledger.balance.update');
        Route::post('/accounts/{account}/transactions', [TransactionController::class, 'store'])->name('transactions.store');
        // One action over a selection, rather than a selection of single-row
        // calls — see TransactionBulkController for why it is its own class.
        Route::post('/accounts/{account}/transactions/bulk', TransactionBulkController::class)->name('transactions.bulk');
        // The answers to a ledger's category suggestions, a merchant at a time
        // (the suggestion-review rule in docs/bank-sync-rules.md).
        Route::post('/accounts/{account}/suggestions', [LedgerSuggestionController::class, 'store'])->name('ledger.suggestions');
        // The two reads behind a payee rule written from the ledger: what a
        // pattern would claim, and the pattern a selection shares. The rule is
        // saved with the edit or the batch it rides on (the ledger-rule rule in
        // docs/csv-import-rules.md). derive is a POST only because a selection
        // can be ten thousand ids.
        Route::get('/accounts/{account}/rules/reach', [LedgerRuleController::class, 'reach'])->name('ledger.rules.reach');
        Route::post('/accounts/{account}/rules/derive', [LedgerRuleController::class, 'derive'])->name('ledger.rules.derive');
        Route::put('/transactions/{transaction}', [TransactionController::class, 'update'])->name('transactions.update');
        Route::delete('/transactions/{transaction}', [TransactionController::class, 'destroy'])->name('transactions.destroy');
        Route::post('/transactions/{transaction}/unlink', [TransactionController::class, 'unlink'])->name('transactions.unlink');
        Route::put('/transactions/{transaction}/status', [TransactionController::class, 'status'])->name('transactions.status');
        Route::put('/transactions/{transaction}/category', [TransactionController::class, 'category'])->name('transactions.category');
        Route::put('/transactions/{transaction}/memo', [TransactionController::class, 'memo'])->name('transactions.memo');
        Route::get('/accounts/{account}/import', [ImportController::class, 'create'])->name('import.create');
        Route::post('/accounts/{account}/import/preview', [ImportController::class, 'preview'])->name('import.preview');
        Route::post('/accounts/{account}/import', [ImportController::class, 'commit'])->name('import.commit');
        // Writing a rule from a preview row, and the rows the write moves.
        Route::post('/accounts/{account}/import/rule', [ImportController::class, 'saveRule'])->name('import.rule');
        Route::put('/accounts/{account}/import/rule/{rule}', [ImportController::class, 'saveRule'])->name('import.rule.update');
        Route::get('/accounts/{account}/export', [LedgerExportController::class, 'export'])->name('ledger.export');
        // The backfill hub's third door. Inside this group rather than beside the
        // other backfill routes because it reads the transaction ledger, so a user
        // who has turned Accounts off must get a 404 rather than an empty write.
        Route::get('/backfill/{year}/ledger-impact', [BackfillController::class, 'ledgerImpact'])
            ->whereNumber('year')->name('backfill.ledger.impact');
        Route::post('/backfill/{year}/adopt-ledger', [BackfillController::class, 'adoptLedger'])
            ->whereNumber('year')->name('backfill.adopt');
        // Bank sync's lifecycle, drawn on the Accounts page. Each also 404s while
        // bank sync is off. See docs/bank-sync-rules.md.
        // Connect and Reconnect each make the server ask the provider, so they
        // share one per-user budget (the SSRF rule's last paragraph).
        Route::post('/bank-connections', [BankConnectionController::class, 'store'])
            ->middleware('throttle:bank-connect')->name('bank-connections.store');
        Route::put('/bank-connections/{bankConnection}', [BankConnectionController::class, 'update'])
            ->middleware('throttle:bank-connect')->name('bank-connections.update');
        Route::delete('/bank-connections/{bankConnection}', [BankConnectionController::class, 'destroy'])->name('bank-connections.destroy');
        Route::post('/bank-connections/widget-session', [BankConnectionController::class, 'widgetSession'])
            ->middleware('throttle:bank-connect')->name('bank-connections.widget-session');
        Route::post('/bank-connections/{bankConnection}/consent', [BankConnectionController::class, 'consent'])->name('bank-connections.consent');
        Route::post('/bank-connections/{bankConnection}/sync', [BankConnectionController::class, 'sync'])
            ->middleware('throttle:bank-sync-now')->name('bank-connections.sync');
        Route::put('/bank-connections/{bankConnection}/links', [BankConnectionController::class, 'linkAll'])->name('bank-connections.links');
        Route::get('/remote-accounts/{remoteAccount}/link/preview', [BankConnectionController::class, 'previewLink'])->name('remote-accounts.link.preview');
        Route::put('/remote-accounts/{remoteAccount}/link', [BankConnectionController::class, 'link'])->name('remote-accounts.link');
        Route::put('/bank-provider', [BankConnectionController::class, 'move'])->name('bank-provider.move');
        // What a sync held back as a possible duplicate, and its owner's answer
        // to each. The held-review rule in docs/bank-sync-rules.md.
        Route::get('/bank-review', [BankReviewController::class, 'index'])->name('bank-review.index');
        Route::post('/bank-review/bulk', [BankReviewController::class, 'bulk'])->name('bank-review.bulk');
        Route::post('/bank-review/{remoteTransaction}', [BankReviewController::class, 'decide'])
            ->whereNumber('remoteTransaction')->name('bank-review.decide');
    });
    // Three tabs over one subject, each a real route so it is bookmarkable and
    // a form on one can redirect back to itself — the insurance tabs rule.
    Route::get('/debt-advisor', [DebtAdvisorController::class, 'index'])
        ->middleware('throttle:expensive-page')->name('debt-advisor');
    Route::get('/debt-advisor/debts', [DebtAdvisorController::class, 'debts'])->name('debt-advisor.debts');
    Route::get('/debt-advisor/plans', [DebtPlanController::class, 'index'])->name('debt-plans.index');
    Route::get('/debt-advisor/transfer-analyzer', [TransferAnalyzerController::class, 'show'])
        ->name('debt-advisor.analyzer');
    // The walk-through's screens. Unthrottled, unlike the analysis: a screen
    // reads the debts and computes nothing, and Back and Next are both a post.
    Route::post('/debt-advisor/transfer-analyzer/step', [TransferAnalyzerController::class, 'step'])
        ->name('debt-advisor.analyzer.step');
    Route::post('/debt-advisor/transfer-analyzer', [TransferAnalyzerController::class, 'analyze'])
        ->middleware('throttle:expensive-page')->name('debt-advisor.analyzer.analyze');
    Route::post('/debt-advisor/transfer-analyzer/save', [TransferAnalyzerController::class, 'save'])
        ->name('debt-advisor.analyzer.save');
    Route::put('/debt-advisor/settings', [DebtAdvisorController::class, 'updateSettings'])->name('debt-advisor.settings');
    Route::post('/debt-plans', [DebtPlanController::class, 'store'])->name('debt-plans.store');
    Route::put('/debt-plans/{plan}', [DebtPlanController::class, 'update'])->name('debt-plans.update');
    Route::delete('/debt-plans/{plan}', [DebtPlanController::class, 'destroy'])->name('debt-plans.destroy');
    // Writes the plan's moves onto the real debts and adopts its settings as
    // the current course. One-way; the confirm modal is the safety.
    Route::post('/debt-plans/{plan}/apply', [DebtPlanController::class, 'apply'])->name('debt-plans.apply');
    Route::post('/debt-plans/{plan}/actions', [DebtPlanActionController::class, 'store'])->name('debt-plan-actions.store');
    Route::put('/debt-plan-actions/{action}', [DebtPlanActionController::class, 'update'])->name('debt-plan-actions.update');
    Route::delete('/debt-plan-actions/{action}', [DebtPlanActionController::class, 'destroy'])->name('debt-plan-actions.destroy');
    // An optional tool (docs/module-rules.md): every life-insurance route 404s until
    // the instance offers it and the user turns it on in Settings → Tools.
    Route::middleware('module:life-insurance')->group(function () {
        // Registered above the optional-parameter route below. That route's
        // whereNumber already keeps it from swallowing this one; ordering keeps that
        // true if the constraint ever goes.
        Route::get('/life-insurance/scenarios', [InsuranceScenarioController::class, 'index'])
            ->name('insurance.scenarios.index');
        Route::get('/life-insurance/{scenario?}', [LifeInsuranceController::class, 'index'])
            ->whereNumber('scenario')->name('life-insurance.index');
        // Three segments, so this cannot be swallowed by the optional-parameter route above.
        Route::get('/life-insurance/{scenario}/needs', [LifeInsuranceController::class, 'needs'])
            ->whereNumber('scenario')->name('life-insurance.needs');

        // The guided setup for a scenario with no line items yet. Four segments, so
        // it cannot collide with the needs grid above. Deliberately *not* a fourth
        // tab — the insurance tabs rule makes those three one surface, and a
        // one-time setup flow does not belong beside three live analysis screens.
        // Steps carry their state in posted hidden fields, the backfill estimate
        // wizard's arrangement; there is no session key and no draft table.
        Route::get('/life-insurance/{scenario}/needs/start', [InsuranceNeedsWizardController::class, 'start'])
            ->whereNumber('scenario')->name('insurance.wizard.start');
        Route::post('/life-insurance/{scenario}/needs/start/step', [InsuranceNeedsWizardController::class, 'step'])
            ->whereNumber('scenario')->name('insurance.wizard.step');
        Route::post('/life-insurance/{scenario}/needs/start/save', [InsuranceNeedsWizardController::class, 'save'])
            ->whereNumber('scenario')->name('insurance.wizard.save');
        Route::post('/insurance-scenarios', [InsuranceScenarioController::class, 'store'])->name('insurance.scenarios.store');
        Route::put('/insurance-scenarios/{scenario}', [InsuranceScenarioController::class, 'update'])->name('insurance.scenarios.update');
        Route::delete('/insurance-scenarios/{scenario}', [InsuranceScenarioController::class, 'destroy'])->name('insurance.scenarios.destroy');
        Route::post('/insurance-scenarios/{scenario}/line-items', [InsuranceLineItemController::class, 'store'])->name('insurance.items.store');
        Route::put('/insurance-scenarios/{scenario}/line-items/order', [InsuranceLineItemController::class, 'order'])->name('insurance.items.order');
        Route::put('/insurance-line-items/{item}', [InsuranceLineItemController::class, 'update'])->name('insurance.items.update');
        Route::delete('/insurance-line-items/{item}', [InsuranceLineItemController::class, 'destroy'])->name('insurance.items.destroy');
        Route::put('/insurance-line-items/{item}/overrides/{year}', [InsuranceLineItemController::class, 'upsertOverride'])
            ->whereNumber('year')->name('insurance.items.override');
        // POST rather than PUT, and the verb is load-bearing: a spoofed method is
        // one hidden field between the click and the route, and a 405 here was
        // reported from a page whose markup is provably correct on every render.
        // Nothing about "put this plan in force" needs PUT — it is not idempotent
        // addressing of a resource, it is an action on a scenario, the same shape
        // as POST /debt-plans/{plan}/apply. Removing the spoof removes the class.
        Route::post('/insurance-scenarios/{scenario}/policy-plan', [InsuranceScenarioController::class, 'selectPlan'])->name('insurance.scenarios.plan');
        // Scenario-scoped so the page can carry the switcher, Outlook and chart, and
        // know which scenario "Make active" is setting. Optional: plans can be built
        // before any scenario exists.
        Route::get('/insurance-policy-plans/{scenario?}', [InsurancePolicyPlanController::class, 'index'])
            ->whereNumber('scenario')->name('insurance.plans.index');
        Route::post('/insurance-policy-plans', [InsurancePolicyPlanController::class, 'store'])->name('insurance.plans.store');
        Route::put('/insurance-policy-plans/{plan}', [InsurancePolicyPlanController::class, 'update'])->name('insurance.plans.update');
        Route::delete('/insurance-policy-plans/{plan}', [InsurancePolicyPlanController::class, 'destroy'])->name('insurance.plans.destroy');
        Route::post('/insurance-policy-plans/{plan}/policies', [InsurancePolicyController::class, 'store'])->name('insurance.policies.store');
        Route::put('/insurance-policies/{policy}', [InsurancePolicyController::class, 'update'])->name('insurance.policies.update');
        Route::delete('/insurance-policies/{policy}', [InsurancePolicyController::class, 'destroy'])->name('insurance.policies.destroy');
    });

    // An optional tool, the life-insurance group's arrangement.
    Route::middleware('module:health-insurance')->group(function () {
        // Health insurance planner — docs/health-insurance-rules.md. The manage
        // screen is registered before the optional-parameter Overview route, the
        // life-insurance arrangement, so "comparisons" is never read as an id.
        Route::get('/health-insurance/comparisons', [HealthComparisonController::class, 'index'])
            ->name('health-insurance.comparisons.index');
        Route::get('/health-insurance/{comparison?}', [HealthInsuranceController::class, 'index'])
            ->whereNumber('comparison')->name('health-insurance.index');
        // The break-even chart's other views, fetched as its controls change. Each
        // is a few hundred estimates, the Overview's own price, hence its throttle.
        Route::get('/health-insurance/{comparison}/curve', [HealthInsuranceController::class, 'curve'])
            ->whereNumber('comparison')->middleware('throttle:expensive-page')->name('health-insurance.curve');
        // A thousand simulated years of every plan, asked for by a button — the
        // retirement simulation's shape and its budget.
        Route::get('/health-insurance/{comparison}/simulation', [HealthInsuranceController::class, 'simulation'])
            ->whereNumber('comparison')->middleware('throttle:health-simulation')->name('health-insurance.simulation');
        Route::get('/health-insurance/{comparison}/plans', [HealthInsuranceController::class, 'plans'])
            ->whereNumber('comparison')->name('health-insurance.plans');
        Route::get('/health-insurance/{comparison}/care', [HealthInsuranceController::class, 'care'])
            ->whereNumber('comparison')->name('health-insurance.care');
        Route::post('/health-comparisons', [HealthComparisonController::class, 'store'])->name('health-insurance.comparisons.store');
        Route::put('/health-comparisons/{comparison}', [HealthComparisonController::class, 'update'])->name('health-insurance.comparisons.update');
        Route::put('/health-comparisons/{comparison}/settings', [HealthComparisonController::class, 'updateSettings'])->name('health-insurance.comparisons.settings');
        Route::delete('/health-comparisons/{comparison}', [HealthComparisonController::class, 'destroy'])->name('health-insurance.comparisons.destroy');
        Route::post('/health-comparisons/{comparison}/plans', [HealthPlanController::class, 'store'])->name('health-insurance.plans.store');
        Route::put('/health-plans/{plan}', [HealthPlanController::class, 'update'])->name('health-insurance.plans.update');
        Route::delete('/health-plans/{plan}', [HealthPlanController::class, 'destroy'])->name('health-insurance.plans.destroy');
        Route::post('/health-plans/{plan}/duplicate', [HealthPlanController::class, 'duplicate'])->name('health-insurance.plans.duplicate');
        Route::post('/health-comparisons/{comparison}/coverage-options', [HealthCoverageOptionController::class, 'store'])->name('health-insurance.options.store');
        Route::put('/health-coverage-options/{option}', [HealthCoverageOptionController::class, 'update'])->name('health-insurance.options.update');
        Route::delete('/health-coverage-options/{option}', [HealthCoverageOptionController::class, 'destroy'])->name('health-insurance.options.destroy');
        Route::post('/health-comparisons/{comparison}/members', [HealthMemberController::class, 'store'])->name('health-insurance.members.store');
        // Everyone the situation profile already names, in one press.
        Route::post('/health-comparisons/{comparison}/household', [HealthMemberController::class, 'household'])->name('health-insurance.members.household');
        Route::put('/health-members/{member}', [HealthMemberController::class, 'update'])->name('health-insurance.members.update');
        Route::delete('/health-members/{member}', [HealthMemberController::class, 'destroy'])->name('health-insurance.members.destroy');
        Route::post('/health-comparisons/{comparison}/needs', [HealthCareNeedController::class, 'store'])->name('health-insurance.needs.store');
        Route::put('/health-care-needs/{need}', [HealthCareNeedController::class, 'update'])->name('health-insurance.needs.update');
        Route::delete('/health-care-needs/{need}', [HealthCareNeedController::class, 'destroy'])->name('health-insurance.needs.destroy');
        // JSON only: the care grid's count cells autosave here and repaint from the answer.
        Route::put('/health-care-needs/{need}/counts', [HealthCareNeedController::class, 'counts'])->name('health-insurance.needs.counts');
        Route::post('/health-comparisons/{comparison}/scenarios', [HealthScenarioController::class, 'store'])->name('health-insurance.scenarios.store');
        Route::put('/health-scenarios/{scenario}', [HealthScenarioController::class, 'update'])->name('health-insurance.scenarios.update');
        Route::delete('/health-scenarios/{scenario}', [HealthScenarioController::class, 'destroy'])->name('health-insurance.scenarios.destroy');
    });

    // An optional tool, the insurance groups' arrangement — docs/giving-rules.md.
    Route::middleware('module:giving')->group(function () {
        Route::get('/giving/{year?}', [GivingController::class, 'index'])->whereNumber('year')->name('giving.index');
        Route::get('/giving/{year}/causes', [GivingController::class, 'causes'])->whereNumber('year')->name('giving.causes');
        Route::get('/giving/{year}/amount', [GivingPlanController::class, 'amount'])->whereNumber('year')->name('giving.amount');
        Route::put('/giving/{year}/plan', [GivingPlanController::class, 'update'])->whereNumber('year')->name('giving.plan.update');
        Route::put('/giving/{year}/plan/refresh', [GivingPlanController::class, 'refresh'])->whereNumber('year')->name('giving.plan.refresh');
        // The two over-plan moves. Each is behind a confirm modal rendered up front.
        Route::put('/giving/{year}/plan/raise', [GivingPlanController::class, 'raise'])->whereNumber('year')->name('giving.plan.raise');
        Route::put('/giving/{year}/fit', [GivingPlanController::class, 'fit'])->whereNumber('year')->name('giving.fit');
        Route::post('/giving/{year}/copy', [GivingPlanController::class, 'copy'])->whereNumber('year')->name('giving.copy');
        // The one write outside the tool, and only on a confirmed press (the budget-write rule).
        Route::put('/giving/{year}/budget', [GivingBudgetController::class, 'update'])->whereNumber('year')->name('giving.budget');
        // JSON only: the Causes grid autosaves here and repaints from the answer.
        Route::put('/giving/{year}/allocations/{cause}', [GivingAllocationController::class, 'update'])
            ->whereNumber('year')->name('giving.allocations.update');
        Route::put('/giving/{year}/causes/order', [GivingCauseController::class, 'order'])->whereNumber('year')->name('giving.causes.order');
        Route::post('/giving-causes', [GivingCauseController::class, 'store'])->name('giving.causes.store');
        Route::put('/giving-causes/{cause}', [GivingCauseController::class, 'update'])->name('giving.causes.update');
        Route::delete('/giving-causes/{cause}', [GivingCauseController::class, 'destroy'])->name('giving.causes.destroy');
    });
    // JSON only, for the edit-debt modal's live constraint sentence. POST rather
    // than GET because it answers about a debt being typed rather than a stored
    // one, so the whole form is the input and none of it belongs in a URL.
    Route::post('/debts/requirement', [DebtAccountController::class, 'requirement'])->name('debts.requirement');
    // What a linked card's ledger shows it taking on each month, for the
    // edit-debt modal's charge control. Read-only and account-scoped; behind
    // accounts-enabled because it reads the ledger.
    Route::get('/debts/charge-observation/{account}', [DebtAccountController::class, 'chargeObservation'])
        ->middleware('accounts-enabled')
        ->name('debts.charge-observation');
    Route::post('/debts', [DebtAccountController::class, 'store'])->name('debts.store');
    Route::put('/debts/{debt}', [DebtAccountController::class, 'update'])->name('debts.update');
    Route::delete('/debts/{debt}', [DebtAccountController::class, 'destroy'])->name('debts.destroy');
    // Paid off, and kept. Writes closed_at, which is what finally answers the
    // decision DebtPlanApplier's confirm modal has always handed back.
    Route::get('/debts/{debt}/close/preview', [DebtCloseoutController::class, 'preview'])
        ->name('debts.close.preview');
    Route::post('/debts/{debt}/close', [DebtCloseoutController::class, 'store'])->name('debts.close');
    Route::delete('/debts/{debt}/close', [DebtCloseoutController::class, 'destroy'])->name('debts.reopen');
});
