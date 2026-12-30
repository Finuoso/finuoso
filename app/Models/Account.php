<?php

namespace App\Models;

use App\Enums\AccountType;
use App\Enums\RemoteTransactionState;
use App\Enums\TransactionSource;
use App\Enums\TransactionStatus;
use App\Models\Concerns\BelongsToUser;
use App\Support\CurrentUser;
use Carbon\CarbonImmutable;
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
        'name', 'type', 'institution', 'starting_balance', 'started_on', 'balance_as_of',
        'active', 'show_in_menu',
    ];

    protected function casts(): array
    {
        return [
            'type' => AccountType::class,
            'categories_reviewed_at' => 'datetime',
            'not_for_retirement_at' => 'datetime',
            'starting_balance' => 'decimal:2',
            'started_on' => 'date',
            'balance_as_of' => 'date',
            'active' => 'boolean',
            'show_in_menu' => 'boolean',
            'sort_order' => 'integer',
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
     * The reader's own order, from dragging the Accounts page: what every menu,
     * picker and list of accounts uses. Null is "never placed" and goes last, A–Z,
     * so an account list nobody has dragged is alphabetical and a new account
     * joins the end of one somebody has. `is null` first because the two database
     * drivers do not agree on where a null sorts.
     */
    public function scopeOrdered(Builder $query): Builder
    {
        $column = $query->getQuery()->getGrammar()->wrap($query->qualifyColumn('sort_order'));

        return $query->orderByRaw("{$column} is null")
            ->orderBy($query->qualifyColumn('sort_order'))
            ->orderBy($query->qualifyColumn('name'));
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
            ->ordered();
    }

    /**
     * Ledgers that hold invested money, which is what a retirement account may
     * draw its balance from. Investment alone: Other can be an HSA or an old
     * home equity line, and a brokerage or 401(k) is typed Investment by name
     * and by feed (AccountType::guessFromName()).
     */
    public function scopeInvestment(Builder $query): Builder
    {
        return $query->where($query->qualifyColumn('type'), AccountType::Investment);
    }

    /**
     * Investment ledgers the reader has not said are something other than
     * retirement money: what the planner may ask about or offer. The picker
     * still lists the rest, since linking one takes the answer back.
     */
    public function scopeMaybeRetirement(Builder $query): Builder
    {
        return $query->investment()->whereNull($query->qualifyColumn('not_for_retirement_at'));
    }

    protected static function booted(): void
    {
        // Closing gives up its place, so closed accounts always list after the open
        // ones and one opened again joins the end.
        static::saving(function (self $account): void {
            if (! $account->active && $account->isDirty('active')) {
                $account->sort_order = null;
            }
        });

        // Goals whose only linked account this is fall back to manual tracking at
        // its final balance (clamped at 0 — a negative "saved so far" is
        // meaningless); goals with other links just lose this one.
        static::deleting(function (self $account): void {
            $balance = $account->heldBalance();
            foreach ($account->savingsGoals()->get() as $goal) {
                if ($goal->accounts()->whereKeyNot($account->id)->doesntExist()) {
                    $goal->update(['current_amount' => $balance]);
                }
            }
            $account->savingsGoals()->detach();

            // A retirement account drawn from this ledger outlives it at the same
            // final balance; the foreign key drops the link itself.
            $account->retirementAccount()->first()?->update(['balance' => $balance]);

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

    /** The retirement account this ledger's balance feeds, if any: RetirementAccount::account(). */
    /** The bank account whose feed writes here. At most one (remote_accounts.account_id is unique). */
    public function bankFeed(): HasOne
    {
        return $this->hasOne(RemoteAccount::class);
    }

    public function retirementAccount(): HasOne
    {
        return $this->hasOne(RetirementAccount::class);
    }

    /**
     * Record or take back "not for retirement". Not fillable, so an ordinary
     * save of the account cannot answer for the reader.
     */
    public function markNotForRetirement(bool $not): void
    {
        if ($not !== ($this->not_for_retirement_at !== null)) {
            $this->forceFill(['not_for_retirement_at' => $not ? now() : null])->save();
        }
    }

    /**
     * The day the starting balance was stated for. `started_on` is where the
     * history begins, and moves back past it as older rows arrive: the
     * opening-balance rule in docs/bank-sync-rules.md. Null, on a ledger
     * restored from an export older than the column, means the two are one.
     */
    public function balanceStatedOn(): CarbonImmutable
    {
        return CarbonImmutable::instance($this->balance_as_of ?? $this->started_on);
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

    /**
     * What this account holds, for a goal or a retirement account reading it as
     * money saved: owedBalance()'s other side, floored at 0 because a negative
     * "saved" means nothing.
     */
    public function heldBalance(): float
    {
        return round(max(0.0, $this->currentBalance()), 2);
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
