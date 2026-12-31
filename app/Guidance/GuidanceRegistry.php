<?php

namespace App\Guidance;

use App\Modules\ModuleRegistry;
use App\Support\CurrentUser;
use Illuminate\Contracts\Container\Container;

/**
 * Every guidance scenario the app knows about. Adding one is a class in Rules/
 * and a line in TYPES — the bar App\Dashboard\WidgetRegistry already meets.
 *
 * The behavior is code, not configuration: a rule reads the user's data and
 * decides. Only the user's *answer* is data, and that lives in user_nudges.
 */
class GuidanceRegistry
{
    /** @var array<string, class-string<GuidanceRule>> */
    private const TYPES = [
        'set-up-categories' => Rules\SetUpCategoriesRule::class,
        'create-budget' => Rules\CreateBudgetRule::class,
        // The plan's own two: no income in it, or more out than in. Disjoint by
        // construction, the second stepping aside wherever the first applies.
        'income-not-budgeted' => Rules\IncomeNotBudgetedRule::class,
        'budget-over-allocated' => Rules\BudgetOverAllocatedRule::class,
        'track-last-month' => Rules\TrackLastMonthRule::class,
        'plan-next-year' => Rules\PlanNextYearRule::class,
        'backfill-history' => Rules\BackfillHistoryRule::class,
        'over-budget' => Rules\OverBudgetRule::class,
        'revisit-savings-goal' => Rules\RevisitSavingsGoalRule::class,
        // Disjoint from the rule above by construction — that one skips a goal
        // carrying a target_source, this one requires it — so a goal draws at
        // most one "is this number still right?" nudge.
        'goal-target-drifted' => Rules\GoalTargetDriftedRule::class,
        // The savings family's third, and disjoint from both of the above:
        // revisit-savings-goal owns *ongoing* goals and this owns dated ones,
        // while goal-target-drifted now steps aside for a goal that is fully
        // funded, since re-basing the target of a goal you have finished is a
        // nudge with nothing behind it. Catalog 5.3 — and see the class
        // docblock for why building the close-out means this does **not**
        // become the app's first user of the `done` state after all.
        'goal-reached' => Rules\GoalReachedRule::class,
        // The savings family's fourth: a dated manual goal's saved-so-far left
        // untouched for months. Disjoint from the three above — no ongoing goal,
        // no derived target, no funded goal — and see the class docblock for why
        // it is not folded into debt-balances-stale.
        'goal-balance-stale' => Rules\GoalBalanceStaleRule::class,
        // The fifth: a dated goal behind its own trend, quoting the catch-up
        // figure GoalPace works out. Excludes goal-balance-stale's goals through
        // that rule's own query, so one goal never carries both. Catalog 5.1.
        'goal-behind' => Rules\GoalBehindRule::class,
        'deferred-interest-deadline' => Rules\DeferredInterestDeadlineRule::class,
        'promo-ending' => Rules\PromoRateEndingRule::class,
        'debt-budget-surplus' => Rules\DebtBudgetSurplusRule::class,
        'debt-payment-underbudgeted' => Rules\DebtPaymentUnderbudgetedRule::class,
        'debt-never-pays-off' => Rules\DebtNeverPaysOffRule::class,
        'debt-plan-unapplied' => Rules\DebtPlanUnappliedRule::class,
        // Where DebtPlanApplier's deferred decision lands: it freezes a cleared
        // debt at zero and refuses to remove it because that is the user's call,
        // and this is what finally asks them to make it. The data-backed core of
        // catalog 1.9 and 7.5, neither of which needed the unbuilt extra-payment
        // work after all.
        'debt-paid-off' => Rules\DebtPaidOffRule::class,
        // The two ledger-backed debt rules, and the app's first that genuinely
        // need Accounts on. Disjoint by construction — one requires a null
        // monthly_charge and the other a non-null one — so at most one of them
        // ever fires for a given card, which is what keeps the debt family from
        // growing by two while per-family suppression is still unbuilt.
        'debt-charges-unmodelled' => Rules\DebtChargesUnmodelledRule::class,
        'debt-charges-drifted' => Rules\DebtChargesDriftedRule::class,
        // Disjoint from both charge rules by construction: they require an
        // account_id, this requires its absence. A linked debt needs no nudge
        // to say what it owes — the review reads owedBalance() and offers it.
        'debt-balances-stale' => Rules\DebtBalancesStaleRule::class,
        // The first adoption rule: interest or a loan payment for a debt no
        // DebtAccount points at. Disjoint from the family above, which speaks
        // only about DebtAccounts; see the class docblock.
        'debt-unplanned' => Rules\DebtUnplannedRule::class,
        // The other adoption rules (the adoption rule in docs/guidance-framework.md),
        // one per tool, each speaking only where its tool holds nothing that
        // points at the evidence. See each class docblock for the disjointness.
        'savings-without-goal' => Rules\SavingsWithoutGoalRule::class,
        'retirement-unplanned' => Rules\RetirementUnplannedRule::class,
        'debt-without-asset' => Rules\DebtWithoutAssetRule::class,
        // Two that read the reader's situation (docs/situation-rules.md): the
        // first points at a tool holding nothing, the second at a goal sized
        // for somebody else's pay. Each class docblock argues its disjointness.
        'life-insurance-dependents' => Rules\LifeInsuranceDependentsRule::class,
        'emergency-fund-variable-income' => Rules\EmergencyFundVariableIncomeRule::class,
        'high-apr-vs-savings' => Rules\HighAprVersusSavingsRule::class,
        // The emergency-fund ladder's other two rungs (docs/savings-goal-rules.md):
        // the cushion before the debt, and a goal racing its own debt's deadline.
        'emergency-cushion' => Rules\EmergencyCushionRule::class,
        'debt-goal-deadline' => Rules\DebtGoalDeadlineRule::class,
        // Retirement. Ordered as the user meets them rather than by priority:
        // the two structural gaps, then the assumptions that make a projection
        // wrong, then the things only a drawdown model can notice.
        'retirement-no-plan' => Rules\RetirementNoPlanRule::class,
        'retirement-no-accounts' => Rules\RetirementNoAccountsRule::class,
        // An investment ledger and a retirement account with no link between
        // them, which net worth counts twice if they are one account. Needs a
        // retirement account, so never beside retirement-unplanned.
        'retirement-ledger-unlinked' => Rules\RetirementLedgerUnlinkedRule::class,
        'retirement-return-unset' => Rules\RetirementReturnUnsetRule::class,
        'retirement-return-optimistic' => Rules\RetirementReturnOptimisticRule::class,
        'no-employer-match' => Rules\NoEmployerMatchRule::class,
        'retirement-balances-stale' => Rules\RetirementBalancesStaleRule::class,
        'retirement-age-reached' => Rules\RetirementAgeReachedRule::class,
        'retirement-off-track' => Rules\RetirementOffTrackRule::class,
        'retirement-spend-unset' => Rules\RetirementSpendUnsetRule::class,
        'retirement-spend-stale' => Rules\RetirementSpendStaleRule::class,
        'retirement-pot-depletes' => Rules\RetirementPotDepletesRule::class,
        'retirement-contribution-headroom' => Rules\RetirementContributionHeadroomRule::class,
        'retirement-strategy-unapplied' => Rules\RetirementStrategyUnappliedRule::class,
        // Life insurance. Three rules, and all three disjoint by construction —
        // the first speaks only for a scenario naming nobody (which counts no
        // coverage at all, so the other two must not read it as a shortfall),
        // and of the remaining two one requires a gap today where the other
        // requires none. At most one insurance nudge ever speaks per scenario,
        // which is what lets a family of three land while per-family
        // suppression is still unbuilt.
        'insurance-no-insured' => Rules\InsuranceNoInsuredRule::class,
        'insurance-coverage-runs-out' => Rules\InsuranceCoverageRunsOutRule::class,
        'insurance-underinsured' => Rules\InsuranceUnderinsuredRule::class,
        // Cross-cutting, and deliberately one rule rather than a debt copy and a
        // retirement copy: follow-ups already live in one table and read as one
        // list. It also speaks *before* the two unapplied rules above — those
        // watch an opportunity go unused, this watches records that are already
        // wrong. See the class docblock for why it offers no `done`.
        'enactment-stale' => Rules\EnactmentStaleRule::class,
        // Bank sync (0.3.0): a connection stopped until its owner reconnects it.
        'bank-connection-attention' => Rules\BankConnectionAttentionRule::class,
        // …and rows a sync held back as possible duplicates, waiting for an answer.
        'bank-held-review' => Rules\BankHeldReviewRule::class,
        // …and synced rows that have waited over a month uncategorized or unseen.
        'ledger-review-overdue' => Rules\LedgerReviewOverdueRule::class,
        // Bills the reader saved. A bill is in one of the three at most: BillWatch.
        'bill-reminder' => Rules\BillReminderRule::class,
        'bill-not-seen' => Rules\BillNotSeenRule::class,
        'bill-price-rose' => Rules\BillPriceRoseRule::class,
        // A widget for data the reader has, one rule per type so each keeps its
        // own answer. They take turns; see WidgetSuggestionRule.
        'widget-debt-payoff' => Rules\SuggestDebtPayoffWidgetRule::class,
        'widget-net-worth' => Rules\SuggestNetWorthWidgetRule::class,
        'widget-monthly-cash-flow' => Rules\SuggestCashFlowWidgetRule::class,
    ];

    /** @var array<string, GuidanceRule> */
    private array $resolved = [];

    public function __construct(private Container $container) {}

    /** @return list<string> */
    public function keys(): array
    {
        return array_keys(self::TYPES);
    }

    public function has(string $key): bool
    {
        return array_key_exists($key, self::TYPES);
    }

    public function get(string $key): GuidanceRule
    {
        return $this->resolved[$key] ??= $this->container->make(self::TYPES[$key]);
    }

    /** @return array<string, GuidanceRule> */
    public function all(): array
    {
        foreach ($this->keys() as $key) {
            $this->get($key);
        }

        return $this->resolved;
    }

    /**
     * The rules that may speak for this user. keys()/get()/all() stay complete on
     * purpose, exactly as WidgetRegistry's do: a user who has turned Accounts off
     * may still own a user_nudges row for an account-only rule, and GuidanceController
     * has to keep resolving that key rather than fataling on an unguarded lookup.
     *
     * Never remove a key from TYPES to hide a rule — filter here instead.
     *
     * @return array<string, GuidanceRule>
     */
    public function available(): array
    {
        $accounts = CurrentUser::accountsEnabled();
        $modules = app(ModuleRegistry::class);

        // A module's surfaces follow that module (docs/module-rules.md), the
        // same filter-never-delete arrangement as the accounts one.
        return array_filter($this->all(), fn (GuidanceRule $rule) => ($accounts || ! $rule->requiresAccounts())
            && ($rule->module() === null || CurrentUser::moduleEnabled($rule->module()))
            && ($rule->suggestsModule() === null || $modules->isOffered($rule->suggestsModule())));
    }
}
