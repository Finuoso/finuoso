<?php

namespace App\Support;

use App\Models\Account;
use App\Models\DebtAccount;
use App\Models\InsurancePolicyPlan;
use App\Models\RetirementAccount;
use App\Models\RetirementPlan;

/**
 * The plan list and the link-resolution pools every insurance projection reads.
 *
 * Lifted out of BuildsInsuranceContext when a second, non-controller caller
 * appeared: GoalTargetEstimator projects a scenario to read its coverage gap,
 * and a service cannot use a controller trait. The four queries are written once
 * here rather than twice, which matters more than it looks — `accounts` is
 * `Account::visible()` and not `forUser()`, so a copy of this list made
 * elsewhere would quietly reach past the accounts-off rule.
 *
 * Fetched once and reused, so projecting a page's worth of scenarios costs the
 * same handful of queries as projecting one — see InsuranceScenarioController's
 * manage screen, which projects every scenario the user owns.
 */
final class InsuranceProjectionPools
{
    /**
     * @return array{plans: mixed, debts: mixed, retirementAccounts: mixed, accounts: mixed, retirementPlan: ?RetirementPlan}
     */
    public static function build(): array
    {
        return [
            'plans' => InsurancePolicyPlan::forUser()->with('policies.insured')->orderBy('name')->get(),
            'debts' => DebtAccount::forUser()->orderBy('name')->get(),
            'retirementAccounts' => RetirementAccount::forUser()->get(),
            'accounts' => Account::visible()->orderBy('name')->get(),
            'retirementPlan' => RetirementPlan::forUser()->first(),
        ];
    }
}
