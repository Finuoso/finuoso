<?php

namespace App\Models;

use App\Enums\RetirementTaxTreatment;
use App\Enums\RiskProfile;
use App\Models\Concerns\BelongsToUser;
use App\Support\MarketAssumptions;
use App\Support\PortfolioAllocation;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RetirementAccount extends Model
{
    use BelongsToUser, HasFactory;

    /** The column's default, so an account not yet saved is taxed the same way. */
    protected $attributes = ['tax_treatment' => 'pre_tax', 'employer_match_rate_pct' => '100.00'];

    protected $fillable = [
        'category_id', 'account_id', 'name', 'balance', 'monthly_contribution',
        'employer_match_monthly', 'employer_match_rate_pct', 'expected_return_pct', 'allocation', 'tax_treatment',
    ];

    protected function casts(): array
    {
        return [
            'balance' => 'decimal:2',
            'monthly_contribution' => 'decimal:2',
            'employer_match_monthly' => 'decimal:2',
            'employer_match_rate_pct' => 'decimal:2',
            'expected_return_pct' => 'decimal:4',
            'allocation' => 'array',
            'tax_treatment' => RetirementTaxTreatment::class,
        ];
    }

    protected static function booted(): void
    {
        // Linking a ledger takes back "not for retirement", whichever form did
        // it, so an account never says both.
        static::saved(function (self $account): void {
            if ($account->account_id !== null && ($account->wasRecentlyCreated || $account->wasChanged('account_id'))) {
                $account->account()->first()?->markNotForRetirement(false);
            }
        });
    }

    /**
     * What the employer adds on a monthly contribution: the match rate times
     * the contribution, never more than the cap employer_match_monthly states.
     * Defaults to the account's own contribution. The engine's copy of this is
     * ProjectionState::matchAt(); see the match rule in docs/retirement-rules.md.
     */
    public function matchOn(?float $contribution = null): float
    {
        $contribution ??= (float) $this->monthly_contribution;
        $rate = max(0.0, (float) ($this->employer_match_rate_pct ?? 100)) / 100;

        return min($rate * max(0.0, $contribution), max(0.0, (float) $this->employer_match_monthly));
    }

    /**
     * The monthly contribution that collects the whole match, or null when the
     * account has no match to collect.
     */
    public function matchThreshold(): ?float
    {
        $rate = (float) ($this->employer_match_rate_pct ?? 100) / 100;
        $cap = (float) $this->employer_match_monthly;

        return $rate > 0 && $cap > 0 ? $cap / $rate : null;
    }

    /** The match left unclaimed each month at the current contribution. */
    public function matchUnclaimed(): float
    {
        return $this->matchThreshold() === null
            ? 0.0
            : round(max(0.0, (float) $this->employer_match_monthly - $this->matchOn()), 2);
    }

    /**
     * What a dollar in this account is worth once withdrawn: 1 − the plan's
     * retirement tax rate if it is pre-tax, 1 otherwise. The same factor
     * ProjectionState applies when the accounts merge.
     */
    public function spendableShare(RetirementPlan $plan): float
    {
        return ($this->tax_treatment ?? RetirementTaxTreatment::PreTax)->taxedOnWithdrawal()
            ? 1 - max(0.0, min(100.0, (float) $plan->retirement_tax_rate_pct)) / 100
            : 1.0;
    }

    /**
     * What this account holds, or null if its owner has never said.
     */
    protected function mix(): Attribute
    {
        return Attribute::get(fn () => PortfolioAllocation::fromArray($this->allocation));
    }

    /**
     * The nominal annual return this account is projected at.
     *
     * **The one place either investment column is read.** Everything that
     * compounds a balance goes through here — ProjectionState::seed(),
     * RetirementProjector::valueAt() and blendedReturn(), the Monte Carlo
     * fingerprint — so the two columns can never be resolved two ways. This is
     * the same "every nullable column means inherit, resolved in exactly one
     * place" rule the strategy getters follow.
     *
     * A stored rate wins over a stated mix, and the order matters: it is what
     * makes the allocation migration a no-op for every existing account, since
     * everyone already has a rate. Null means the user asked for the mix to
     * answer, which is the state a derived account is left in.
     *
     * Zero is the last resort and stays reachable, because a zero rate is a
     * legitimate thing to have typed and RetirementReturnUnsetRule exists to
     * argue with it. An account with neither a rate nor a mix cannot be created
     * — validation refuses it — so this branch is for a row that predates the
     * rule or was written by a factory.
     */
    public function resolvedReturn(): float
    {
        if ($this->expected_return_pct !== null) {
            return (float) $this->expected_return_pct;
        }

        return $this->mix ? MarketAssumptions::returnFor($this->mix) : 0.0;
    }

    /**
     * How much this account is expected to bounce, for a simulated path.
     *
     * A stated mix answers directly; anything else falls back to the curve
     * RiskProfile interpolates off its own presets, which is exactly what every
     * account did before allocations existed. So an account that states nothing
     * new behaves as it always has.
     */
    public function resolvedVolatility(): float
    {
        return $this->mix
            ? MarketAssumptions::volatilityFor($this->mix)
            : RiskProfile::volatilityForReturn($this->resolvedReturn());
    }

    /**
     * Whether the stored rate is an override of what the mix would have said.
     *
     * Only true when the account states both and they disagree — which is the
     * case the account table flags and RetirementReturnOptimisticRule reads. An
     * account with no mix has nothing to override, so it is not one.
     */
    public function overridesAllocation(): bool
    {
        if ($this->expected_return_pct === null || ! $this->mix) {
            return false;
        }

        return abs((float) $this->expected_return_pct - MarketAssumptions::returnFor($this->mix)) > 0.005;
    }

    /**
     * The budget line that funds this account's contribution, or null when the
     * budget cannot see it at all — a pre-tax payroll deduction is the ordinary
     * case for that. Only an input to RetirementBudgetReconciler and a label on
     * a row; it never overrides monthly_contribution.
     */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    /**
     * The ledger account this one's balance is drawn from, when the user tracks
     * the same account in both places. Optional, and read on save rather than
     * live; see the ledger link rule in docs/retirement-rules.md.
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }
}
