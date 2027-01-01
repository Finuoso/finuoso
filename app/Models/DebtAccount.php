<?php

namespace App\Models;

use App\Models\Concerns\BelongsToUser;
use App\Support\ChargeDerivation;
use App\Support\PromoGoal;
use App\Support\UserClock;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

class DebtAccount extends Model
{
    use BelongsToUser, HasFactory;

    /**
     * The savings that will pay this card off when its promotional rate ends,
     * when a goal names it. Not a column: App\Support\PromoGoals puts it here
     * for one projection, and a clone (how a plan reshapes a debt) keeps it.
     */
    public ?PromoGoal $promoGoal = null;

    protected $fillable = [
        'category_id', 'account_id', 'asset_id', 'name', 'balance', 'apr_pct', 'promo_apr_pct',
        'promo_ends_on', 'deferred_interest', 'minimum_payment', 'regular_payment_only', 'monthly_charge',
        'charge_derivation', 'balance_target', 'pay_by_date',
        'closed_at', 'closed_balance',
    ];

    protected function casts(): array
    {
        return [
            'balance' => 'decimal:2',
            'apr_pct' => 'decimal:4',
            'promo_apr_pct' => 'decimal:4',
            'promo_ends_on' => 'date',
            'deferred_interest' => 'boolean',
            'minimum_payment' => 'decimal:2',
            'regular_payment_only' => 'boolean',
            'monthly_charge' => 'decimal:2',
            'charge_derivation' => 'array',
            'balance_target' => 'decimal:2',
            'pay_by_date' => 'date',
            'closed_at' => 'datetime',
            'closed_balance' => 'decimal:2',
        ];
    }

    /**
     * Debts still owed. BuildsDebtContext takes this, and that one call is what
     * keeps a paid-off card out of every projection, every budget
     * reconciliation and every capacity tier at once — it hands the same
     * collection to DebtPlanProjector, DebtPayoffCalculator,
     * DebtBudgetReconciler and PaymentCapacityService, all four of which read a
     * passed collection rather than querying.
     *
     * The deliberate exception is life insurance, which keeps reading closed
     * debts — see the migration docblock for why a zeroed payoff schedule is the
     * truthful answer there and a hidden one is not.
     */
    public function scopeOpen(Builder $query): Builder
    {
        return $query->whereNull($query->qualifyColumn('closed_at'));
    }

    /**
     * Debts extra money may go to: everything but a loan kept to its regular
     * payment. What the savings advice asks, since "pay this down first" is no
     * answer for a debt the reader has said they will not pay down early.
     */
    public function scopePayingDown(Builder $query): Builder
    {
        return $query->where($query->qualifyColumn('regular_payment_only'), false);
    }

    /** Paid off, and kept. Only the Finished section asks for these. */
    public function scopeClosed(Builder $query): Builder
    {
        return $query->whereNotNull($query->qualifyColumn('closed_at'));
    }

    public function isClosed(): bool
    {
        return $this->closed_at !== null;
    }

    /** Which budget line pays this debt. Optional; see DebtBudgetReconciler. */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    /**
     * The balance as it stood on each day it was saved, newest first. See
     * DebtBalanceReading and App\Support\DebtProgress.
     */
    public function balanceReadings(): HasMany
    {
        return $this->hasMany(DebtBalanceReading::class)->orderByDesc('read_on');
    }

    /**
     * The ledger account this debt's balance is drawn from, when the two are
     * the same credit card. Optional; see the debt account link rule in
     * docs/debt-rules.md and App\Services\AccountLinkReleaser.
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    /**
     * What this loan paid for, when the reader said: the home behind a
     * mortgage, the car behind a car loan. Optional, and read only for its
     * name — the asset's value counts toward net worth from the asset's own
     * row, which is why closing this debt does not take it away. See the asset
     * rule in docs/asset-rules.md.
     */
    public function asset(): BelongsTo
    {
        return $this->belongsTo(Asset::class);
    }

    /**
     * New spending this card is expected to take on each month, as a plain
     * float for the engine. Zero when nothing is modeled, which is the default
     * and is what every debt read before this column existed.
     */
    public function monthlyCharge(): float
    {
        return round((float) ($this->monthly_charge ?? 0), 2);
    }

    public function chargesOngoing(): bool
    {
        return $this->monthlyCharge() > 0;
    }

    /**
     * How this debt's charge figure was arrived at. Always answers — an absent
     * or malformed blob reads as an empty derivation rather than null, so
     * callers never branch on the storage having been written yet.
     */
    public function chargeDerivation(): ChargeDerivation
    {
        return ChargeDerivation::fromArray($this->charge_derivation);
    }

    /**
     * The minimum, clamped to never exceed the balance it is against — the
     * safeguard the two fields don't otherwise have. Both are typed and
     * maintained separately, so a balance paid down (or a debt frozen at $0 by
     * the debt-plan apply, which keeps its old minimum on purpose — see the
     * debt plans rule's cleared-debt clamp in docs/debt-rules.md) can leave
     * the stored minimum stale and larger than what remains. Used wherever a
     * minimum feeds a live figure — a projected cost, a summed placeholder —
     * never for the stored value itself, which an edit form must still show
     * unclamped so a stale number is something the user can see and fix.
     */
    public function effectiveMinimumPayment(): float
    {
        return min((float) $this->minimum_payment, (float) $this->balance);
    }

    public function hasPromo(): bool
    {
        return $this->promo_apr_pct !== null && $this->promo_ends_on !== null;
    }

    /**
     * The rate this debt is charging today — the promotional one while it runs.
     *
     * Lives here rather than on PlanContext, which is where it was written and
     * where it is still reached from, because a second caller arrived that has
     * no business constructing a debt-planning context: GoalTargetEstimator's
     * debt source asks whether saving cash beside these balances loses money,
     * and that question is answered by this rate. Promoted rather than copied,
     * the RetirementSpendEstimator::groupSpend() move — two surfaces answering
     * "what does this debt cost right now" differently out of one row is the
     * failure worth spending a method to make impossible.
     */
    public function currentApr(?Carbon $today = null): float
    {
        return $this->hasPromo() && ! $this->promoExpired($today)
            ? (float) $this->promo_apr_pct
            : (float) $this->apr_pct;
    }

    /**
     * A promo that only *defers* interest rather than waiving it — the store
     * and medical card product. Meaningful only while a promo is running:
     * without one there is nothing to defer.
     */
    public function defersInterest(?Carbon $today = null): bool
    {
        return (bool) $this->deferred_interest
            && $this->hasPromo()
            && ! $this->promoExpired($today);
    }

    public function promoExpired(?Carbon $today = null): bool
    {
        return $this->hasPromo()
            && $this->promo_ends_on->lt(($today ?? UserClock::today())->startOfDay());
    }
}
