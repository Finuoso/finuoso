<?php

namespace App\Support;

use App\Enums\InsuranceLineItemLink;
use App\Enums\TransactionSource;
use App\Models\Account;
use App\Models\Asset;
use App\Models\BankConnection;
use App\Models\BankConsent;
use App\Models\Bill;
use App\Models\BillDate;
use App\Models\BillLine;
use App\Models\Budget;
use App\Models\BudgetItem;
use App\Models\Category;
use App\Models\CategoryAlias;
use App\Models\CategoryRule;
use App\Models\DashboardWidget;
use App\Models\DebtAccount;
use App\Models\DebtBalanceReading;
use App\Models\DebtPlan;
use App\Models\DebtPlanAction;
use App\Models\DebtPlanSetting;
use App\Models\DismissedSuggestion;
use App\Models\EnactmentItem;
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
use App\Models\ImportLayout;
use App\Models\InsuranceLineItem;
use App\Models\InsurancePolicy;
use App\Models\InsurancePolicyPlan;
use App\Models\InsuranceScenario;
use App\Models\InsuranceYearOverride;
use App\Models\InsuredPerson;
use App\Models\RefusedBillSuggestion;
use App\Models\RefusedTransferPair;
use App\Models\RemoteAccount;
use App\Models\RemoteTransaction;
use App\Models\RetirementAccount;
use App\Models\RetirementMilestone;
use App\Models\RetirementPlan;
use App\Models\RetirementStrategy;
use App\Models\SavingsGoal;
use App\Models\Situation;
use App\Models\SocialIdentity;
use App\Models\TrackingEntry;
use App\Models\Transaction;
use App\Models\TransactionSplit;
use App\Models\User;
use App\Models\UserModule;
use App\Models\UserNudge;
use App\Models\UserPrompt;
use App\Models\UserSetting;
use Illuminate\Database\Eloquent\Builder;

/**
 * What "a user's data" *is*, stated once, and what it looks like once it leaves.
 *
 * Both export formats read this and nothing else, which is the whole point:
 * a CSV bundle and a JSON document that each decided for themselves what to
 * include would drift, and the drift would be invisible — nobody compares two
 * exports of the same account. `UserDataExportTest` also holds it against the
 * schema, so a table added later fails a test rather than quietly going
 * unexported.
 *
 * **An export is the user's records, not a copy of our tables.** It used to take
 * every column straight from the schema, which shipped every primary key (a
 * global counter, so a transaction id told the reader how much the whole
 * platform holds), every foreign key, and ids buried inside JSON settings. None
 * of that helps anyone rebuild the account: an import has to create new rows
 * and new joins whatever the file says. So records point at each other by
 * **ref** instead — `category-3`, numbered within this export (`UserDataRefs`)
 * — and every column is declared here as kept, a ref, remapped, derived or
 * omitted with a reason (`UserDataSection`).
 *
 * The declaration keeps what reading the schema was for. A column added next
 * year is omitted by default, which cannot leak an id, and
 * `UserDataExportTest` fails until somebody classifies it — which the old rule
 * could not do for a new foreign key, since that simply went out as a number.
 */
final class UserDataManifest
{
    /**
     * Ordered roughly as the app presents them — the person, then the ledger,
     * then each planning surface — because this ordering is what a reader of
     * the archive sees. Every query is scoped to one user; the two child tables
     * at the end carry no `user_id` of their own and are scoped through their
     * parent, the way a delete cascade reaches them.
     *
     * @return array<string, UserDataSection>
     */
    public static function sections(User $user): array
    {
        $own = fn (string $model) => $model::query()->where('user_id', $user->id);

        $derived = 'derived: rebuilt from the other columns on import';

        $sections = [
            new UserDataSection('profile', 'profile', User::query()->whereKey($user->id),
                keep: ['name', 'email'],
                omit: [
                    'password' => 'credential',
                    'remember_token' => 'credential',
                    'two_factor_secret' => 'credential',
                    'two_factor_recovery_codes' => 'credential',
                    'two_factor_confirmed_at' => 'credential: 2FA cannot be restored without its secret',
                    'email_verified_at' => 'platform: verification is re-established, not restored',
                    // Never the user's to carry to another account: restoring it
                    // would be a privilege escalation by file upload.
                    'is_admin' => 'platform: a role granted by the operator',
                    'suspended_at' => 'platform: the operator\'s lever',
                    'bank_sync_provider' => 'platform: which bank sync provider the operator assigned, which another instance may not offer',
                    'last_sign_in_at' => 'platform: when this instance last saw a sign-in, which a restored account has not had',
                ]),
            new UserDataSection('settings', 'settings', $own(UserSetting::class),
                keep: ['landing_page', 'accounts_enabled', 'theme', 'density', 'category_sort', 'tool_order', 'cash_flow_terms', 'timezone', 'view_preferences', 'release_emails', 'bank_emails', 'digest_emails', 'dashboard_seeded_at', 'dashboard_hint_dismissed_at', 'removed_widgets']),
            new UserDataSection('tools', 'tool', $own(UserModule::class),
                keep: ['module', 'enabled_at']),
            new UserDataSection('linked-sign-in-methods', 'sign-in', $own(SocialIdentity::class),
                keep: ['provider', 'email', 'name'],
                omit: [
                    // The provider's own account number. A restored account
                    // re-links by signing in, which is the only way a link
                    // should ever be made.
                    'provider_id' => 'platform: the provider\'s identifier, re-established by signing in',
                    'avatar_url' => 'platform: a provider URL, refreshed on sign-in',
                ]),
            new UserDataSection('dashboard-widgets', 'widget', $own(DashboardWidget::class),
                keep: ['type', 'sort_order'],
                json: ['settings' => [
                    'account_id' => 'accounts',
                    'category_id' => 'categories',
                    'savings_goal_id' => 'savings-goals',
                ]]),

            new UserDataSection('categories', 'category', $own(Category::class),
                keep: ['name', 'group_name', 'cash_flow', 'show_as', 'irregular', 'payroll_part', 'sort_order']),
            new UserDataSection('category-import-aliases', 'alias', $own(CategoryAlias::class),
                keep: ['alias', 'source'],
                refs: ['category_id' => 'categories'],
                omit: ['alias_key' => $derived]),
            new UserDataSection('category-rules', 'rule', $own(CategoryRule::class),
                keep: ['pattern', 'match_field', 'sort_order'],
                refs: ['category_id' => 'categories']),
            // The key is kept, unlike an alias's: it is what the dismissal *is*,
            // and `payee` is only the spelling the Settings list prints.
            new UserDataSection('dismissed-suggestions', 'dismissed-suggestion', $own(DismissedSuggestion::class),
                keep: ['merchant_key', 'payee', 'kind'],
                refs: ['category_id' => 'categories']),
            new UserDataSection('import-layouts', 'layout', $own(ImportLayout::class),
                keep: ['headers', 'mapping'],
                refs: ['account_id' => 'accounts'],
                omit: ['signature' => $derived]),

            new UserDataSection('budgets', 'budget', $own(Budget::class),
                keep: ['year', 'amount', 'note', 'placeholder'],
                refs: ['category_id' => 'categories']),
            new UserDataSection('tracking-entries', 'tracking', $own(TrackingEntry::class),
                keep: ['year', 'month', 'amount', 'note', 'source'],
                refs: ['category_id' => 'categories']),

            new UserDataSection('accounts', 'account', $own(Account::class),
                keep: ['name', 'type', 'institution', 'starting_balance', 'started_on', 'balance_as_of', 'active', 'show_in_menu', 'sort_order', 'categories_reviewed_at', 'not_for_retirement_at']),
            new UserDataSection('transactions', 'transaction', $own(Transaction::class),
                keep: ['date', 'payee', 'memo', 'amount', 'status', 'source', 'external_id', 'imported_at', 'in_opening'],
                refs: [
                    'account_id' => 'accounts',
                    'category_id' => 'categories',
                    'transfer_id' => 'transactions',
                ],
                derived: [
                    // Only an imported or synced row's fingerprint is worth
                    // carrying: it is frozen on the bank's payee at import and
                    // cannot be worked out again once the row has been renamed,
                    // while a manual row's is recomputed on every save anyway. It
                    // is a hash of the user's own figures, not of anything of ours.
                    'fingerprint' => [
                        'columns' => ['fingerprint'],
                        'using' => fn (Transaction $t) => in_array($t->source, [TransactionSource::Import, TransactionSource::Sync], true) ? $t->fingerprint : null,
                        // Carried when the file has one; otherwise the saving
                        // hook works it out, as it does for every manual row.
                        'restore' => fn (mixed $value) => is_string($value) && preg_match('/^[0-9a-f]{64}$/', $value) === 1
                            ? ['fingerprint' => $value]
                            : [],
                    ],
                ]),
            new UserDataSection('refused-transfer-pairs', 'refused-pair', $own(RefusedTransferPair::class),
                refs: ['out_transaction_id' => 'transactions', 'in_transaction_id' => 'transactions']),
            new UserDataSection('bank-connections', 'bank-connection', $own(BankConnection::class),
                keep: ['provider', 'label', 'status', 'last_synced_at', 'fetched_from', 'last_error', 'last_error_at', 'failing_since', 'attention_mailed_at'],
                omit: [
                    // A live credential to the user's bank feed. An export is a
                    // file that gets emailed and left in Downloads; a restored
                    // account reconnects, which is the only way a credential
                    // should ever be made.
                    'credentials' => 'platform: a live credential, re-established by reconnecting',
                ]),
            new UserDataSection('bank-accounts', 'bank-account', $own(RemoteAccount::class),
                keep: ['external_id', 'name', 'institution', 'currency', 'balance', 'available_balance', 'balance_as_of', 'account_type', 'sync_from', 'last_warning'],
                refs: ['bank_connection_id' => 'bank-connections', 'account_id' => 'accounts']),
            new UserDataSection('bank-transactions', 'bank-transaction', $own(RemoteTransaction::class),
                keep: ['external_id', 'posted_on', 'transacted_on', 'amount', 'payee', 'memo', 'category_hint', 'suggested_via', 'resolved_via', 'state', 'last_seen_at'],
                refs: [
                    'remote_account_id' => 'bank-accounts',
                    'suggested_category_id' => 'categories',
                    'transaction_id' => 'transactions',
                    'matched_transaction_id' => 'transactions',
                ]),
            // What the user agreed to before each bank connection, as a record of
            // it: the wording by version and hash, when, and from where.
            new UserDataSection('bank-consents', 'bank-consent', $own(BankConsent::class),
                keep: ['provider', 'version', 'text_hash', 'source', 'ip_address', 'user_agent', 'accepted_at', 'withdrawn_at'],
                refs: ['bank_connection_id' => 'bank-connections']),

            new UserDataSection('bills', 'bill', $own(Bill::class),
                keep: ['name', 'merchant_key', 'direction', 'amount', 'amount_varies', 'frequency', 'anchor_on', 'second_day', 'trial', 'remind_days', 'active_from', 'ends_on', 'paused_at', 'note'],
                refs: ['category_id' => 'categories', 'account_id' => 'accounts']),
            new UserDataSection('bill-dates', 'bill-date', $own(BillDate::class),
                keep: ['due_on', 'status', 'moved_to', 'amount', 'paid_on', 'by_hand'],
                refs: ['bill_id' => 'bills', 'transaction_id' => 'transactions']),
            new UserDataSection('bill-lines', 'bill-line', $own(BillLine::class),
                keep: ['amount', 'sort_order'],
                refs: ['bill_id' => 'bills', 'category_id' => 'categories']),
            new UserDataSection('refused-bill-suggestions', 'refused-bill', $own(RefusedBillSuggestion::class),
                keep: ['merchant_key', 'direction', 'frequency', 'name', 'until']),

            new UserDataSection('savings-goals', 'goal', $own(SavingsGoal::class),
                keep: ['name', 'target_amount', 'target_date', 'current_amount', 'started_on', 'target_source', 'closed_at', 'closed_spent', 'closed_note'],
                refs: ['category_id' => 'categories'],
                json: ['target_derivation' => [
                    'category_id' => 'categories',
                    'debt_ids' => 'debts',
                    'bill_id' => 'bills',
                    'scenario_id' => 'insurance-scenarios',
                ]]),

            new UserDataSection('assets', 'asset', $own(Asset::class),
                keep: ['name', 'kind', 'value', 'valued_on']),
            new UserDataSection('debts', 'debt', $own(DebtAccount::class),
                keep: ['name', 'balance', 'apr_pct', 'minimum_payment', 'regular_payment_only', 'promo_apr_pct', 'promo_ends_on', 'balance_target', 'pay_by_date', 'deferred_interest', 'monthly_charge', 'closed_at', 'closed_balance'],
                refs: ['category_id' => 'categories', 'account_id' => 'accounts', 'asset_id' => 'assets'],
                json: ['charge_derivation' => ['account_id' => 'accounts']]),
            new UserDataSection('debt-balance-readings', 'debt-reading', $own(DebtBalanceReading::class),
                keep: ['balance', 'read_on', 'kind'],
                refs: ['debt_account_id' => 'debts']),
            new UserDataSection('debt-plans', 'debt-plan', $own(DebtPlan::class),
                keep: ['name', 'strategy', 'monthly_pool', 'extra_payment', 'rollover', 'min_cascade_apr', 'note', 'applied_at']),
            new UserDataSection('debt-plan-actions', 'debt-plan-action', $own(DebtPlanAction::class),
                keep: ['type', 'sort_order', 'note'],
                refs: ['plan_id' => 'debt-plans'],
                // Each action type's own rules() name these: RateChange and
                // LumpSum a debt_id (LumpSum also targets[].debt_id),
                // BalanceTransfer a from_debt_id or sources[].debt_id.
                json: ['params' => ['debt_id' => 'debts', 'from_debt_id' => 'debts']]),
            new UserDataSection('debt-settings', 'debt-settings', $own(DebtPlanSetting::class),
                keep: ['extra_payment', 'rollover', 'min_cascade_apr', 'high_interest_apr', 'strategy', 'monthly_pool']),

            new UserDataSection('situation', 'situation', $own(Situation::class),
                keep: ['birth_date', 'has_partner', 'child_birth_years', 'employment', 'income_pattern', 'filing_status', 'federal_rate_pct', 'state_rate_pct', 'declined']),
            new UserDataSection('retirement-plan', 'retirement-plan', $own(RetirementPlan::class),
                keep: ['birth_date', 'target_retirement_age', 'target_amount', 'life_expectancy', 'retirement_spend_monthly', 'spend_growth_pct', 'retirement_tax_rate_pct', 'spend_derivation', 'post_retirement_allocation']),
            new UserDataSection('retirement-accounts', 'retirement-account', $own(RetirementAccount::class),
                keep: ['name', 'balance', 'monthly_contribution', 'employer_match_monthly', 'employer_match_rate_pct', 'expected_return_pct', 'allocation', 'tax_treatment'],
                refs: ['category_id' => 'categories', 'account_id' => 'accounts']),
            new UserDataSection('retirement-strategies', 'retirement-strategy', $own(RetirementStrategy::class),
                keep: ['name', 'risk_profile', 'expected_return_pct', 'post_retirement_return_pct', 'retirement_age', 'monthly_contribution', 'note', 'applied_at', 'allocation', 'post_retirement_allocation', 'applied_snapshot']),
            new UserDataSection('retirement-milestones', 'milestone', $own(RetirementMilestone::class),
                keep: ['type', 'anchor', 'anchor_offset', 'sort_order', 'note'],
                // Null is a fact on the situation rather than a strategy's
                // proposal, and stays null.
                refs: ['strategy_id' => 'retirement-strategies'],
                // Retirement accounts, not ledger ones: OneOff, ReturnChange and
                // AllocationShift all move money between the accounts on the
                // Accounts tab.
                json: ['params' => [
                    'account_id' => 'retirement-accounts',
                    'from_account_id' => 'retirement-accounts',
                    'to_account_id' => 'retirement-accounts',
                ]]),

            new UserDataSection('insurance-scenarios', 'scenario', $own(InsuranceScenario::class),
                keep: ['name', 'start_year', 'end_year', 'payout_return_pct', 'note'],
                refs: ['policy_plan_id' => 'insurance-policy-plans', 'insured_id' => 'insured-people']),
            new UserDataSection('insurance-line-items', 'line-item', $own(InsuranceLineItem::class),
                keep: ['name', 'kind', 'base_amount', 'growth_pct', 'sort_order', 'note', 'apr_pct', 'monthly_payment', 'withdrawal_pct', 'start_year', 'end_year'],
                refs: ['scenario_id' => 'insurance-scenarios'],
                derived: [
                    'linked' => [
                        'columns' => ['linked_type', 'linked_id'],
                        'using' => fn (InsuranceLineItem $item, UserDataRefs $refs) => $item->linked_type === null ? null : [
                            'type' => $item->linked_type->value,
                            'ref' => match ($item->linked_type) {
                                InsuranceLineItemLink::DebtAccount => $refs->for('debts', $item->linked_id),
                                InsuranceLineItemLink::Account => $refs->for('accounts', $item->linked_id),
                                default => null,
                            },
                        ],
                        'restore' => function (mixed $value, UserDataRestoreRefs $refs): array {
                            if ($value === null) {
                                return ['linked_type' => null, 'linked_id' => null];
                            }

                            $type = is_array($value) && is_string($value['type'] ?? null)
                                ? InsuranceLineItemLink::tryFrom($value['type'])
                                : null;

                            if ($type === null) {
                                throw new UserDataRestoreRefused('An insurance line item is linked to something this version of Finuoso does not know.');
                            }

                            return ['linked_type' => $type, 'linked_id' => match ($type) {
                                InsuranceLineItemLink::DebtAccount => $refs->id('debts', $value['ref'] ?? null),
                                InsuranceLineItemLink::Account => $refs->id('accounts', $value['ref'] ?? null),
                                default => null,
                            }];
                        },
                        'points_at' => ['debts', 'accounts'],
                    ],
                ]),
            new UserDataSection('insurance-year-overrides', 'override', $own(InsuranceYearOverride::class),
                keep: ['year', 'amount', 'note'],
                refs: ['line_item_id' => 'insurance-line-items']),
            new UserDataSection('insurance-policy-plans', 'policy-plan', $own(InsurancePolicyPlan::class),
                keep: ['name', 'note']),
            new UserDataSection('insurance-policies', 'policy', $own(InsurancePolicy::class),
                keep: ['name', 'coverage_amount', 'start_year', 'end_year', 'annual_premium', 'note', 'type', 'annual_increase_pct', 'coverage_as_of_year'],
                refs: ['plan_id' => 'insurance-policy-plans', 'insured_id' => 'insured-people']),
            new UserDataSection('insured-people', 'insured', $own(InsuredPerson::class),
                keep: ['name']),

            new UserDataSection('health-comparisons', 'health-comparison', $own(HealthComparison::class),
                keep: ['name', 'plan_year', 'federal_rate_pct', 'state_rate_pct', 'fica_applies', 'pay_periods', 'hsa_catch_up', 'hsa_allocation', 'note']),
            new UserDataSection('health-members', 'health-member', $own(HealthMember::class),
                keep: ['name', 'role', 'sort_order'],
                refs: ['comparison_id' => 'health-comparisons']),
            new UserDataSection('health-plans', 'health-plan', $own(HealthPlan::class),
                keep: [
                    'name', 'plan_type', 'premium_per_period', 'premium_employee_spouse', 'premium_employee_children',
                    'premium_family', 'spousal_surcharge_per_period', 'premium_period', 'premium_pre_tax', 'hsa_eligible',
                    'deductible_individual', 'deductible_family', 'deductible_embedded', 'deductible_embedded_individual',
                    'oop_max_individual', 'oop_max_family', 'coinsurance_pct',
                    'oon_deductible_individual', 'oon_deductible_family',
                    'oon_oop_max_individual', 'oon_oop_max_family', 'oon_coinsurance_pct',
                    'hsa_employee', 'hsa_employer', 'hsa_via_payroll',
                    'fsa_kind', 'fsa_election', 'fsa_employer', 'fsa_carryover', 'hra_amount',
                    'benefits', 'sort_order', 'note',
                ],
                refs: ['comparison_id' => 'health-comparisons', 'sponsor_member_id' => 'health-members']),
            new UserDataSection('health-care-needs', 'health-need', $own(HealthCareNeed::class),
                keep: ['name', 'service', 'unit_cost', 'low_count', 'medium_count', 'high_count', 'sort_order', 'note'],
                refs: ['member_id' => 'health-members']),
            new UserDataSection('health-need-prices', 'health-price', $own(HealthNeedPrice::class),
                keep: ['unit_cost'],
                refs: ['need_id' => 'health-care-needs', 'plan_id' => 'health-plans']),
            new UserDataSection('health-scenarios', 'health-what-if', $own(HealthScenario::class),
                keep: ['name', 'items', 'chance_pct', 'sort_order', 'note'],
                refs: ['comparison_id' => 'health-comparisons', 'member_id' => 'health-members']),
            new UserDataSection('health-coverage-options', 'health-option', $own(HealthCoverageOption::class),
                keep: ['name', 'sort_order', 'note'],
                refs: ['comparison_id' => 'health-comparisons']),
            new UserDataSection('health-coverage-assignments', 'health-assignment', $own(HealthCoverageAssignment::class),
                refs: ['option_id' => 'health-coverage-options', 'member_id' => 'health-members', 'plan_id' => 'health-plans']),

            new UserDataSection('giving-causes', 'giving-cause', $own(GivingCause::class),
                keep: ['name', 'kind', 'note', 'sort_order', 'archived_at']),
            new UserDataSection('giving-plans', 'giving-plan', $own(GivingPlan::class),
                keep: ['year', 'pool_amount', 'pool_source', 'pool_derivation'],
                omit: ['category_id' => 'the one budget line a plan had before 0.6; giving-plan-lines holds them now']),
            new UserDataSection('giving-plan-lines', 'giving-plan-line', $own(GivingPlanLine::class),
                keep: ['source', 'pct', 'amount'],
                refs: ['giving_plan_id' => 'giving-plans', 'category_id' => 'categories']),
            new UserDataSection('giving-allocations', 'giving-allocation', $own(GivingAllocation::class),
                keep: ['year', 'mode', 'value', 'cadence'],
                refs: ['giving_cause_id' => 'giving-causes', 'category_id' => 'categories']),

            new UserDataSection('follow-ups', 'follow-up', $own(EnactmentItem::class),
                keep: ['source_label', 'kind', 'subject', 'title', 'detail', 'due_on', 'sort_order', 'applied_at', 'completed_at'],
                derived: [
                    'source' => [
                        'columns' => ['source_type', 'source_id'],
                        'using' => fn (EnactmentItem $item, UserDataRefs $refs) => [
                            'kind' => $item->source_type,
                            'ref' => match ($item->source_type) {
                                EnactmentItem::SOURCE_DEBT_PLAN => $refs->for('debt-plans', $item->source_id),
                                EnactmentItem::SOURCE_RETIREMENT_STRATEGY => $refs->for('retirement-strategies', $item->source_id),
                                EnactmentItem::SOURCE_CLOSEOUT => $refs->for('debts', $item->source_id),
                                default => null,
                            },
                        ],
                        'restore' => function (mixed $value, UserDataRestoreRefs $refs): array {
                            $kind = is_array($value) ? ($value['kind'] ?? null) : null;

                            if (! is_string($kind) || $kind === '') {
                                throw new UserDataRestoreRefused('A follow-up does not say where it came from.');
                            }

                            return ['source_type' => $kind, 'source_id' => match ($kind) {
                                EnactmentItem::SOURCE_DEBT_PLAN => $refs->id('debt-plans', $value['ref'] ?? null),
                                EnactmentItem::SOURCE_RETIREMENT_STRATEGY => $refs->id('retirement-strategies', $value['ref'] ?? null),
                                EnactmentItem::SOURCE_CLOSEOUT => $refs->id('debts', $value['ref'] ?? null),
                                default => null,
                            }];
                        },
                        'points_at' => ['debt-plans', 'retirement-strategies', 'debts'],
                    ],
                ]),
            new UserDataSection('suggestion-history', 'suggestion', $own(UserNudge::class),
                keep: ['key', 'state', 'snoozed_until', 'last_shown_at', 'shown_count', 'emailed_at'],
                omit: ['context' => 'derived: which records set the rule off, worked out again on the next evaluation']),
            new UserDataSection('prompt-history', 'prompt', $own(UserPrompt::class),
                keep: ['key', 'occurrence', 'shown_at', 'shown_count', 'remind_at', 'answer', 'answered_at', 'emailed_at']),

            new UserDataSection('budget-items', 'budget-item', BudgetItem::query()->whereIn(
                'budget_id',
                Budget::query()->where('user_id', $user->id)->select('id')
            ),
                keep: ['name', 'amount', 'note', 'sort_order'],
                refs: ['budget_id' => 'budgets', 'bill_id' => 'bills']),
            new UserDataSection('transaction-splits', 'split', TransactionSplit::query()->whereIn(
                'transaction_id',
                Transaction::query()->where('user_id', $user->id)->select('id')
            ),
                keep: ['amount', 'memo', 'sort_order'],
                refs: ['transaction_id' => 'transactions', 'category_id' => 'categories']),
        ];

        return collect($sections)->keyBy('name')->all();
    }

    /**
     * Each section's query, for the callers that only need to know which
     * records are the user's (the deletion test, the page's list of sections).
     *
     * @return array<string, Builder>
     */
    public static function queries(User $user): array
    {
        return array_map(fn (UserDataSection $section) => $section->query, self::sections($user));
    }
}
