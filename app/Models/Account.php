<?php

namespace App\Models;

use App\Enums\AccountType;
use App\Enums\RemoteTransactionState;
use App\Enums\TransactionSource;
use App\Enums\TransactionStatus;
use App\Models\Concerns\BelongsToUser;
use App\Support\CurrentUser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Account extends Model
{
    use BelongsToUser, HasFactory;

    protected $fillable = [
        'name', 'type', 'institution', 'starting_balance', 'started_on', 'active',
        'show_in_menu',
    ];

    protected function casts(): array
    {
        return [
            'type' => AccountType::class,
            'categories_reviewed_at' => 'datetime',
            'starting_balance' => 'decimal:2',
            'started_on' => 'date',
            'active' => 'boolean',
            'show_in_menu' => 'boolean',
        ];
    }

    /**
     * Accounts as the rest of the app should see them: forUser(), but empty when
     * this user has turned the ledger off in Settings → General. Features that
     * merely *read* balances — savings-goal links, the insurance projector's link
     * pool, the net-worth widget — scope through here, so they take the same
     * empty-accounts path they already take for a user who has created none,
     * rather than each re-checking the flag. The ledger's own controllers keep
     * using forUser(); their routes are behind the accounts-enabled middleware.
     */
    public function scopeVisible(Builder $query): Builder
    {
        // whereIn on an empty list is the portable "match nothing" — it compiles
        // to 0 = 1 rather than invalid `in ()` SQL.
        return CurrentUser::accountsEnabled()
            ? $query->forUser()
            : $query->whereIn($query->qualifyColumn('id'), []);
    }

    /**
     * The accounts the navbar's Accounts menu lists, in ledger-switcher order.
     * A closed account drops out for the same reason it drops out of that
     * switcher: it is history, not somewhere you are still posting.
     */
    public function scopeInMenu(Builder $query): Builder
    {
        return $query->visible()
            ->where('active', true)
            ->where('show_in_menu', true)
            ->orderBy('name');
    }

    protected static function booted(): void
    {
        // Goals whose only linked account this is fall back to manual tracking at
        // its final balance (clamped at 0 — a negative "saved so far" is
        // meaningless); goals with other links just lose this one.
        static::deleting(function (self $account): void {
            $balance = max(0, $account->currentBalance());
            foreach ($account->savingsGoals()->get() as $goal) {
                if ($goal->accounts()->whereKeyNot($account->id)->doesntExist()) {
                    $goal->update(['current_amount' => $balance]);
                }
            }
            $account->savingsGoals()->detach();

            // The ledger-deletion rule (docs/bank-sync-rules.md): a bank feed's rows
            // in this ledger go back to staging rather than staying Written. The
            // cascade would otherwise leave them Written with no transaction —
            // exactly how one deleted synced row is kept deleted — and linking the
            // bank account to another ledger could never bring them back. Done here
            // because after the cascade the two cases look the same.
            RemoteTransaction::query()
                ->where('state', RemoteTransactionState::Written)
                ->whereIn('transaction_id', $account->transactions()->where('source', TransactionSource::Sync)->select('id'))
                ->update(['state' => RemoteTransactionState::Staged, 'transaction_id' => null]);
        });
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(Transaction::class);
    }

    public function savingsGoals(): BelongsToMany
    {
        return $this->belongsToMany(SavingsGoal::class);
    }

    /** The debt this account's balance backs, if any — see DebtAccount::account(). */
    public function debtAccount(): HasOne
    {
        return $this->hasOne(DebtAccount::class);
    }

    public function currentBalance(): float
    {
        return round((float) $this->starting_balance + (float) $this->transactions()->sum('amount'), 2);
    }

    /**
     * What is owed on this account, for a debt or liability reading it —
     * a liability account's balance is negative, so this is its negation,
     * floored at 0. Mirrors the non-asset branch of
     * InsuranceLineItem::accountValue(), which reads the same account the
     * same way for the same reason and predates this method.
     */
    public function owedBalance(): float
    {
        return round(max(0.0, -$this->currentBalance()), 2);
    }

    public function clearedBalance(): float
    {
        return round(
            (float) $this->starting_balance
            + (float) $this->transactions()->where('status', TransactionStatus::Cleared)->sum('amount'),
            2,
        );
    }
}
