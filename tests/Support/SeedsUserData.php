<?php

namespace Tests\Support;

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

/**
 * Accounts with something in every section of the data export, shared by the
 * export's tests and the restore's.
 */
trait SeedsUserData
{
    /**
     * One record of every kind that points at another, each on a distinctive
     * id, so a test can tell a leaked id from any ordinary number.
     *
     * @return list<int> every id handed out
     */
    private function seedEveryLink(User $user): array
    {
        $n = 70000;
        $id = function () use (&$n, &$ids) {
            return $ids[] = ++$n;
        };
        $ids = [];
        $mine = ['user_id' => $user->id];

        $category = Category::factory()->create($mine + ['id' => $id(), 'name' => 'Groceries', 'payroll_part' => 'deduction']);
        $account = Account::factory()->create($mine + ['id' => $id(), 'name' => 'Everyday']);
        $savings = Account::factory()->create($mine + ['id' => $id(), 'name' => 'Savings']);
        $account->markNotForRetirement(true);

        $parent = Transaction::factory()->create($mine + ['id' => $id(), 'account_id' => $account->id, 'category_id' => $category->id, 'payee' => 'Split parent']);
        TransactionSplit::factory()->create(['id' => $id(), 'transaction_id' => $parent->id, 'category_id' => $category->id]);
        $out = Transaction::factory()->create($mine + ['id' => $id(), 'account_id' => $account->id, 'payee' => 'Transfer out', 'amount' => -50]);
        $in = Transaction::factory()->create($mine + ['id' => $id(), 'account_id' => $savings->id, 'payee' => 'Transfer in', 'amount' => 50, 'transfer_id' => $out->id]);
        $out->forceFill(['transfer_id' => $in->id])->save();

        (new RefusedTransferPair)->forceFill($mine + ['id' => $id(), 'out_transaction_id' => $out->id, 'in_transaction_id' => $in->id])->save();

        $budget = Budget::factory()->create($mine + ['id' => $id(), 'category_id' => $category->id]);
        BudgetItem::factory()->create(['id' => $id(), 'budget_id' => $budget->id]);
        TrackingEntry::factory()->create($mine + ['id' => $id(), 'category_id' => $category->id]);
        (new CategoryAlias)->forceFill($mine + ['id' => $id(), 'category_id' => $category->id, 'alias' => 'Food', 'alias_key' => 'food', 'source' => 'file'])->save();
        CategoryRule::factory()->create($mine + ['id' => $id(), 'category_id' => $category->id]);
        (new DismissedSuggestion)->forceFill($mine + ['id' => $id(), 'category_id' => $category->id, 'merchant_key' => 'corner grocer', 'payee' => 'CORNER GROCER #12'])->save();
        (new ImportLayout)->forceFill($mine + ['id' => $id(), 'account_id' => $account->id, 'signature' => str_repeat('a', 64), 'headers' => ['Date', 'Amount'], 'mapping' => ['date' => 0, 'amount' => 1]])->save();

        DashboardWidget::factory()->create($mine + ['id' => $id(), 'type' => 'account-spotlight', 'settings' => ['account_id' => $account->id]]);
        DashboardWidget::factory()->create($mine + ['id' => $id(), 'type' => 'category-spotlight', 'settings' => ['category_id' => $category->id]]);

        $bill = Bill::factory()->create($mine + ['id' => $id(), 'name' => 'Internet', 'category_id' => $category->id, 'account_id' => $account->id]);
        BillDate::factory()->create($mine + ['id' => $id(), 'bill_id' => $bill->id]);
        BillLine::factory()->create($mine + ['id' => $id(), 'bill_id' => $bill->id, 'category_id' => $category->id]);
        (new RefusedBillSuggestion)->forceFill($mine + ['id' => $id(), 'merchant_key' => 'corner gym', 'direction' => 'out', 'frequency' => 'monthly', 'name' => 'Corner Gym'])->save();

        $debt = DebtAccount::factory()->create($mine + [
            'id' => $id(), 'name' => 'Visa', 'account_id' => $account->id, 'category_id' => $category->id,
            'charge_derivation' => ['basis' => 100, 'pct' => 100, 'stat' => 'median', 'observed_on' => '2026-09-01', 'account_id' => $account->id, 'months' => []],
        ]);
        SavingsGoal::factory()->create($mine + [
            'id' => $id(), 'name' => 'Clear the Visa', 'target_source' => 'debt_balances',
            'target_derivation' => ['source' => 'debt_balances', 'params' => ['debt_ids' => [$debt->id]]],
        ]);

        $plan = (new DebtPlan)->forceFill($mine + ['id' => $id(), 'name' => 'Plan A', 'strategy' => 'avalanche', 'monthly_pool' => 500, 'extra_payment' => 0, 'rollover' => true]);
        $plan->save();
        foreach ([
            'rate_change' => ['debt_id' => $debt->id, 'apr_pct' => 9.9],
            'balance_transfer' => ['sources' => [['debt_id' => $debt->id, 'amount' => 100]], 'fee_pct' => 3, 'promo_months' => 12],
            'lump_sum' => ['targets' => [['debt_id' => $debt->id, 'amount' => 100]]],
        ] as $type => $params) {
            (new DebtPlanAction)->forceFill($mine + ['id' => $id(), 'plan_id' => $plan->id, 'type' => $type, 'params' => $params, 'sort_order' => 0])->save();
        }

        $strategy = RetirementStrategy::factory()->create($mine + ['id' => $id()]);
        $fromAccount = RetirementAccount::factory()->create($mine + ['id' => $id(), 'name' => '401k', 'category_id' => $category->id, 'account_id' => $savings->id]);
        $toAccount = RetirementAccount::factory()->create($mine + ['id' => $id(), 'name' => 'Bonds']);
        RetirementMilestone::factory()->create($mine + [
            'id' => $id(), 'strategy_id' => $strategy->id, 'type' => 'allocation_shift',
            'params' => ['from_account_id' => $fromAccount->id, 'to_account_id' => $toAccount->id, 'percent' => 20],
        ]);

        $insured = InsuredPerson::factory()->create($mine + ['id' => $id()]);
        $policyPlan = InsurancePolicyPlan::factory()->create($mine + ['id' => $id()]);
        $scenario = InsuranceScenario::factory()->create($mine + ['id' => $id(), 'policy_plan_id' => $policyPlan->id, 'insured_id' => $insured->id]);
        $item = InsuranceLineItem::factory()->liability()->create($mine + ['id' => $id(), 'scenario_id' => $scenario->id, 'linked_type' => 'debt_account', 'linked_id' => $debt->id]);
        InsuranceYearOverride::factory()->create($mine + ['id' => $id(), 'line_item_id' => $item->id]);
        InsurancePolicy::factory()->create($mine + ['id' => $id(), 'plan_id' => $policyPlan->id, 'insured_id' => $insured->id]);

        $comparison = HealthComparison::factory()->create($mine + ['id' => $id()]);
        $member = HealthMember::factory()->create($mine + ['id' => $id(), 'comparison_id' => $comparison->id]);
        $healthPlan = HealthPlan::factory()->create($mine + ['id' => $id(), 'comparison_id' => $comparison->id, 'benefits' => ['specialist' => ['rule' => 'copay', 'copay' => 40]]]);
        $need = HealthCareNeed::factory()->create($mine + ['id' => $id(), 'member_id' => $member->id]);
        HealthNeedPrice::factory()->create($mine + ['id' => $id(), 'need_id' => $need->id, 'plan_id' => $healthPlan->id]);
        HealthScenario::factory()->create($mine + ['id' => $id(), 'comparison_id' => $comparison->id, 'member_id' => $member->id, 'chance_pct' => 10]);

        (new EnactmentItem)->forceFill($mine + [
            'id' => $id(), 'source_type' => EnactmentItem::SOURCE_CLOSEOUT, 'source_id' => $debt->id, 'source_label' => 'Visa',
            'kind' => 'pay_lump_sum', 'subject' => 'Visa', 'title' => 'Pay it off', 'sort_order' => 0, 'applied_at' => now(),
        ])->save();
        UserNudge::factory()->create($mine + ['id' => $id(), 'context' => ['debt_ids' => [$debt->id]]]);

        return $ids;
    }

    /**
     * Everything `seedEveryLink()` leaves out, so that together the two leave
     * no section of the export empty: the one-row settings and plans, the
     * tools, assets, giving, histories, an imported transaction, and the bank
     * sync and sign-in sections a restore skips.
     */
    private function seedTheRest(User $user): void
    {
        $mine = ['user_id' => $user->id];
        $account = Account::query()->where('user_id', $user->id)->firstOrFail();
        $category = Category::query()->where('user_id', $user->id)->firstOrFail();
        $debt = DebtAccount::query()->where('user_id', $user->id)->firstOrFail();

        (new UserSetting)->forceFill($mine + ['theme' => 'dark', 'release_emails' => false, 'view_preferences' => ['planner.show_groups' => true]])->save();
        UserModule::query()->where('user_id', $user->id)->delete();
        (new UserModule)->forceFill($mine + ['module' => 'giving', 'enabled_at' => '2026-11-01 09:00:00'])->save();
        (new SocialIdentity)->forceFill($mine + ['provider' => 'google', 'provider_id' => 'g-123', 'email' => $user->email, 'name' => 'Someone'])->save();

        $house = Asset::factory()->create($mine + ['name' => 'House']);
        $debt->forceFill(['asset_id' => $house->id])->save();
        (new DebtBalanceReading)->forceFill($mine + ['debt_account_id' => $debt->id, 'balance' => 1200, 'read_on' => '2026-10-01', 'kind' => 'reported'])->save();
        (new DebtPlanSetting)->forceFill($mine + ['extra_payment' => 50, 'rollover' => true, 'strategy' => 'snowball', 'monthly_pool' => 600])->save();
        RetirementPlan::factory()->create($mine + ['retirement_tax_rate_pct' => 22]);
        Situation::factory()->create($mine + [
            'has_partner' => true, 'child_birth_years' => [2015, 2018], 'employment' => 'employed',
            'income_pattern' => 'variable', 'filing_status' => 'married_joint',
            'federal_rate_pct' => 22, 'state_rate_pct' => 5, 'declined' => ['income_pattern'],
        ]);

        $comparison = HealthComparison::query()->where('user_id', $user->id)->firstOrFail();
        $member = HealthMember::query()->where('user_id', $user->id)->firstOrFail();
        $healthPlan = HealthPlan::query()->where('user_id', $user->id)->firstOrFail();
        $option = HealthCoverageOption::factory()->create($mine + ['comparison_id' => $comparison->id]);
        HealthCoverageAssignment::factory()->create($mine + ['option_id' => $option->id, 'member_id' => $member->id, 'plan_id' => $healthPlan->id]);

        $cause = GivingCause::factory()->create($mine + ['name' => 'Food bank']);
        $givingPlan = GivingPlan::factory()->create($mine + ['year' => 2026]);
        GivingPlanLine::factory()->create($mine + ['giving_plan_id' => $givingPlan->id, 'category_id' => $category->id, 'source' => 'rest', 'amount' => null]);
        $community = Category::factory()->create($mine + ['name' => 'Community']);
        GivingPlanLine::factory()->create($mine + ['giving_plan_id' => $givingPlan->id, 'category_id' => $community->id, 'source' => 'income_share', 'pct' => 2.5, 'amount' => 250]);
        GivingAllocation::factory()->create($mine + ['year' => 2026, 'giving_cause_id' => $cause->id, 'category_id' => $community->id]);

        (new UserPrompt)->forceFill($mine + ['key' => 'welcome', 'occurrence' => '', 'shown_at' => '2026-11-02 10:00:00', 'shown_count' => 1])->save();

        Transaction::factory()->create($mine + [
            'account_id' => $account->id, 'payee' => 'Renamed after import', 'source' => TransactionSource::Import,
            'fingerprint' => str_repeat('b', 64), 'external_id' => 'EXT-9', 'imported_at' => '2026-11-03 08:00:00',
        ]);

        $connection = new BankConnection(['provider' => 'fake']);
        $connection->credentials = ['token' => 'secret'];
        $connection->forceFill($mine)->save();
        $remote = RemoteAccount::query()->forceCreate($mine + [
            'bank_connection_id' => $connection->id, 'account_id' => $account->id, 'external_id' => 'ACT-1', 'name' => 'Checking',
        ]);
        RemoteTransaction::query()->forceCreate($mine + [
            'remote_account_id' => $remote->id, 'external_id' => 'T-1', 'posted_on' => '2026-11-04',
            'amount' => -9.99, 'payee' => 'Streaming Co', 'state' => 'held',
        ]);
        (new BankConsent)->forceFill($mine + [
            'bank_connection_id' => $connection->id, 'provider' => 'fake', 'version' => 1,
            'text_hash' => str_repeat('c', 64), 'accepted_at' => '2026-11-01 08:00:00',
        ])->save();
    }
}
