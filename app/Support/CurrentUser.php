<?php

namespace App\Support;

use App\Enums\BudgetAmountDisplay;
use App\Enums\CashFlowTerms;
use App\Enums\CategorySort;
use App\Models\User;
use App\Modules\ModuleRegistry;
use Illuminate\Auth\AuthenticationException;

/**
 * Thin wrapper around the authenticated user. Domain code (BelongsToUser,
 * controllers, widgets) resolves ownership through here; console commands
 * that need a user call Auth::setUser() before touching domain models.
 */
class CurrentUser
{
    public static function id(): int
    {
        return static::get()->id;
    }

    public static function get(): User
    {
        return auth()->user() ?? throw new AuthenticationException;
    }

    /**
     * Whether this user keeps the account ledger (Settings → General). Off means
     * "hide it", never "delete it": the routes 404, the nav entry and the account
     * pickers disappear, and features that read balances fall back to the same
     * empty-accounts path they already take for a user who has created none.
     */
    public static function accountsEnabled(): bool
    {
        return static::get()->settings->accounts_enabled;
    }

    /**
     * Whether a newcomer's page may say "connect a bank": bank sync is on for
     * this instance (BANK_SYNC_ENABLED, which draws the Accounts page's bank
     * panel) and this user keeps the ledger it fills. The empty worksheet's hint,
     * the setup's accounts step and the planner's arrival banner all ask this,
     * and each drops its mention rather than pointing at a page that will not
     * offer it.
     */
    public static function canConnectBank(): bool
    {
        return (bool) config('finuoso.bank_sync.enabled') && static::accountsEnabled();
    }

    /**
     * Whether an optional tool (App\Modules) is on for this user: offered by the
     * operator *and* enabled by them. Tolerates no user, answering false, since the
     * registries that ask can be reached from guest error pages and the console.
     */
    public static function moduleEnabled(string $key): bool
    {
        return app(ModuleRegistry::class)->isEnabled($key, auth()->user());
    }

    /**
     * Which words this user calls the cash-flow sections (Settings → General).
     * Unlike the rest of this class it tolerates having no user: CashFlow's label
     * methods run from console commands and from the guest error pages too, and a
     * heading is not worth an AuthenticationException.
     */
    public static function cashFlowTerms(): CashFlowTerms
    {
        return auth()->user()?->settings->cash_flow_terms ?? CashFlowTerms::CashInOut;
    }

    /**
     * How every category picker orders its options. Tolerates no user for the
     * same reason cashFlowTerms() does: the picker component is a view, and a
     * view can be rendered from somewhere no one is signed in.
     */
    public static function categorySort(): CategorySort
    {
        return auth()->user()?->settings->category_sort ?? CategorySort::Grouped;
    }

    /**
     * Whether the Budget Planner shows/accepts amounts per year or per month
     * (Settings has no tab for this — it's set from a dropdown on the planner
     * itself). Display-only: budgets.amount is always stored annual.
     *
     * Kept as a named accessor even though it now reads a registry key, because
     * every caller wants the enum and none of them should have to know the key.
     */
    public static function budgetAmountDisplay(): BudgetAmountDisplay
    {
        /** @var BudgetAmountDisplay */
        return ViewPreference::get('budget.amount_display');
    }
}
