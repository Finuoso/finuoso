<?php

namespace App\Services;

use App\Dashboard\WidgetRegistry;
use App\Dashboard\WidgetType;
use App\Models\Account;
use App\Models\BankConnection;
use App\Models\BankConsent;
use App\Models\CategoryRule;
use App\Models\DashboardWidget;
use App\Models\DismissedSuggestion;
use App\Models\Transaction;
use App\Support\CurrentUser;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * The step after turning Accounts off: actually deleting what the switch only hid.
 *
 * The switch itself stays visibility-only (the accounts-off rule) — a user who
 * turns the ledger off by accident must get everything back by turning it on —
 * so deleting is a separate, explicit act on the General tab, offered only while
 * the ledger is already hidden.
 *
 * What counts as ledger data is everything that exists *only* for the ledger:
 *
 * - every account, and through the database's own cascades its transactions,
 *   their splits, its remembered import layouts and its savings-goal links
 *   (a debt's or a retirement account's `account_id` nulls itself);
 * - the user's payee rules, which only the ledger importer reads;
 * - dashboard widget rows of an account-only type, which would otherwise come
 *   back as empty cards over a ledger that no longer exists;
 * - parked ledger uploads — the files directly under `imports/{id}`, and *not*
 *   the tracking importer's `imports/{id}/tracking/` beside them;
 * - bank sync connections, and through their cascades every remote account
 *   and transaction, each credential revoked at its provider where the
 *   provider allows it (docs/bank-sync-rules.md).
 *
 * Category aliases are kept, both kinds: a file alias is shared with the
 * tracking importer, and a merchant alias is the user's own decision about a
 * name that costs nothing to keep and is tedious to make again.
 *
 * Nothing needs releasing first. Turning Accounts off already froze every goal,
 * insurance item, debt and retirement account that read from an account
 * (AccountLinkReleaser), and while the feature is off no new link can be made.
 */
class LedgerDataPurger
{
    public function __construct(private WidgetRegistry $widgets) {}

    /** Whether there is anything to offer deleting. A transaction needs an account, so accounts answer it. */
    public function hasData(): bool
    {
        return Account::forUser()->exists() || BankConnection::forUser()->exists();
    }

    /**
     * What a purge would remove, for the General tab's note and its confirm modal.
     *
     * @return array{accounts: int, transactions: int, rules: int, widgets: int, connections: int}
     */
    public function summary(): array
    {
        return [
            'accounts' => Account::forUser()->count(),
            'connections' => BankConnection::forUser()->count(),
            'transactions' => Transaction::forUser()->count(),
            'rules' => CategoryRule::forUser()->count(),
            'widgets' => $this->ledgerWidgets()->count(),
        ];
    }

    public function purge(): void
    {
        $connections = BankConnection::forUser()->get();

        DB::transaction(function (): void {
            // One statement for every transaction first, so a transfer's
            // self-reference never has to be untangled account by account.
            Transaction::forUser()->delete();

            // One at a time so Account::deleting still runs; the links it
            // tends were released when Accounts was turned off, so it finds
            // nothing, but it stays the one way an account leaves.
            Account::forUser()->get()->each->delete();

            CategoryRule::forUser()->delete();
            DismissedSuggestion::forUser()->delete();
            $this->ledgerWidgets()->delete();
            // Every connection goes, so every agreement ends with it.
            BankConsent::withdraw(BankConsent::query()->where('user_id', CurrentUser::id()));
            BankConnection::forUser()->delete();
        });

        // Outbound calls after the commit, for the same reason as the files.
        $connections->each->removeAtProvider();

        // Files after the commit: a rolled-back purge must not have taken them.
        // files() is not recursive, which is what spares imports/{id}/tracking/.
        Storage::delete(Storage::files('imports/'.CurrentUser::id()));
    }

    private function ledgerWidgets()
    {
        $types = array_keys(array_filter(
            $this->widgets->all(),
            fn (WidgetType $type) => $type->requiresAccounts(),
        ));

        return DashboardWidget::forUser()->whereIn('type', $types);
    }
}
