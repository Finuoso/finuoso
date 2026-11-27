<?php

namespace App\Models;

use App\Enums\RiskProfile;
use App\Models\Concerns\BelongsToUser;
use App\Support\MarketAssumptions;
use App\Support\PortfolioAllocation;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One named answer to "how should I invest and when should I stop".
 *
 * The retirement analogue of DebtPlan, and shaped on it: a library of proposals
 * measured against the user's actual situation (RetirementPlan), with no active
 * pointer. A strategy becomes real by being *applied* — see
 * RetirementStrategyApplier — which writes its figures onto the accounts and the
 * situation and stamps applied_at, leaving the strategy itself editable and
 * still in the comparison.
 *
 * Unlike a debt plan it carries no action list, because its whole content is
 * declarative: a risk profile, optionally an investment mix or a return of its
 * own, optionally a different retirement age, optionally a suggested
 * contribution. A handful of columns say what an ordered action registry would
 * have modeled.
 *
 * **Risk is stated as a mix, the same way an account states it.** A strategy
 * used to carry a `return_spread_pct` instead — a half-width around its return,
 * left over from the band the Monte Carlo fan replaced — and volatility() turned
 * it into a σ by multiplying by 3.3. That made the app speak two risk languages
 * at once, and the quieter of them derived the number a simulation actually used
 * from a number the form described as something else. Both are gone; see the
 * allocation rule in docs/retirement-rules.md.
 *
 * **Every getter below resolves inheritance in one place.** A null column means
 * "ask the risk profile", and the risk profile answers null only for Custom,
 * where the column is required. Callers must go through these rather than
 * reading the columns, or the fallback chain acquires a second, quieter copy.
 */
class RetirementStrategy extends Model
{
    use BelongsToUser, HasFactory;

    protected $fillable = [
        'name', 'risk_profile', 'expected_return_pct', 'allocation',
        'post_retirement_return_pct', 'post_retirement_allocation',
        'retirement_age', 'monthly_contribution', 'note', 'applied_at',
    ];

    protected function casts(): array
    {
        return [
            'risk_profile' => RiskProfile::class,
            'expected_return_pct' => 'decimal:4',
            'allocation' => 'array',
            'post_retirement_return_pct' => 'decimal:4',
            'post_retirement_allocation' => 'array',
            'retirement_age' => 'integer',
            'monthly_contribution' => 'decimal:2',
            'applied_at' => 'datetime',
            'applied_snapshot' => 'array',
        ];
    }

    /**
     * What this strategy proposes holding while contributing, or null if it
     * states only a rate.
     *
     * Custom-only in practice: a preset owns its numbers, so the controller
     * discards anything typed into the custom fields, and RiskProfile::allocation()
     * is where a preset's own mix lives.
     */
    protected function mix(): Attribute
    {
        return Attribute::get(fn () => PortfolioAllocation::fromArray($this->allocation));
    }

    /**
     * What the pot moves into at retirement under this strategy, or null to
     * inherit whatever the situation says.
     */
    protected function drawdownMix(): Attribute
    {
        return Attribute::get(fn () => PortfolioAllocation::fromArray($this->post_retirement_allocation));
    }

    /**
     * The nominal annual return this strategy assumes while contributing,
     * `$years` from the retirement date it plans for.
     *
     * **A stored rate wins over a stated mix**, the same order
     * RetirementAccount::resolvedReturn() uses and for the same reason: a typed
     * figure is a deliberate override, and letting the mix win would silently
     * re-rate a strategy the moment its owner described it.
     *
     * Falls back to the profile's own mix at that horizon. Returns null only if
     * a Custom strategy states neither a rate nor a mix, which validation
     * forbids — callers treat null as "use the accounts' own rates", the
     * pre-strategy behavior.
     *
     * **$years has no default, deliberately.** Zero is a real and plausible
     * horizon — it means "retiring now" — so a default would not fail loudly, it
     * would quietly hand a thirty-year-old a sixty-five-year-old's portfolio.
     * That is the exact defect this whole change exists to remove, and it should
     * not be reachable by forgetting an argument. Every caller has a plan in
     * scope; Glidepath::yearsToRetirement() turns one into this.
     */
    public function expectedReturn(float $years): ?float
    {
        if ($this->expected_return_pct !== null) {
            return (float) $this->expected_return_pct;
        }

        $mix = $this->mix ?? $this->risk_profile->allocation($years);

        return $mix ? MarketAssumptions::returnFor($mix) : null;
    }

    /**
     * The annual standard deviation of returns a simulated path is drawn
     * against, in percentage points.
     *
     * **A stated mix answers directly**, through the same blend
     * RetirementAccount::resolvedVolatility() uses, so a strategy that describes
     * itself as 90/10/0 and an account that does are drawn against the same σ.
     * Note this is the mirror image of expectedReturn()'s order: there a typed
     * rate wins because it is an override of a number the mix would otherwise
     * derive, while here there is no competing input at all — nothing on a
     * strategy has ever let the user state a σ directly.
     *
     * A preset reads the glide path at this horizon, which is the same mix its
     * return came from, so the two can never disagree about which way risk went.
     * That is what deleting RiskProfile's σ table bought. A Custom strategy with
     * only a typed rate has no mix at all and falls through to the curve, so it
     * gets a σ consistent with its return rather than a zero that would draw a
     * fan with no width and quietly claim certainty.
     */
    public function volatility(float $years): float
    {
        $mix = $this->mix ?? $this->risk_profile->allocation($years);

        if ($mix) {
            return MarketAssumptions::volatilityFor($mix);
        }

        return RiskProfile::volatilityForReturn($this->expectedReturn($years) ?? 0.0);
    }

    /**
     * The σ the pot is drawn against after retirement.
     *
     * A stated drawdown mix answers directly, then the profile's landing point
     * on the glide path. Only a Custom strategy stating neither falls through to
     * the curve, which is an inference rather than a fact and the reason the mix
     * exists: the curve cannot tell a bond-heavy pot from a stock-heavy one that
     * happens to be assumed at the same rate.
     *
     * The situation's own drawdown mix is *not* consulted here, and that is
     * deliberate rather than an omission: a strategy is a whole investment
     * proposal, and half-inheriting one — this strategy's accumulation mix with
     * the situation's drawdown mix — would describe a plan nobody stated. A
     * strategy that means to keep the situation's drawdown allocation says so by
     * storing it, which is what the applier writes.
     */
    public function drawdownVolatility(float $years): float
    {
        $mix = $this->drawdownMix ?? $this->risk_profile->drawdownAllocation();

        if ($mix) {
            return MarketAssumptions::volatilityFor($mix);
        }

        return RiskProfile::volatilityForReturn($this->postRetirementReturn($years) ?? 0.0);
    }

    /**
     * The return assumed after the retirement date.
     *
     * A stored rate first, then a stated drawdown mix — the same override order
     * expectedReturn() uses on the accumulation side. Then the profile's landing
     * point, and finally — for a Custom strategy that says nothing about the
     * drawdown at all — the accumulation figure. That last fallback is the
     * honest one: it assumes the person does not change their allocation, which
     * is a real choice and a common one, rather than inventing a glide they
     * never asked for. A *preset* now always states one, because sitting on the
     * path is what choosing a preset means.
     */
    public function postRetirementReturn(float $years): ?float
    {
        if ($this->post_retirement_return_pct !== null) {
            return (float) $this->post_retirement_return_pct;
        }

        $mix = $this->drawdownMix ?? $this->risk_profile->drawdownAllocation();

        return $mix
            ? MarketAssumptions::returnFor($mix)
            : $this->expectedReturn($years);
    }

    /**
     * The age this strategy retires at, falling back to the situation's own.
     */
    public function retirementAge(RetirementPlan $plan): int
    {
        return $this->retirement_age ?? (int) $plan->target_retirement_age;
    }

    /**
     * The contribution this strategy suggests, or null to say nothing.
     *
     * Rendered as a marker on the contribution axis, never as a lock on the
     * series: every course is drawn at the same monthly figure, which is the
     * only thing that makes two of them comparable. The same invariant as the
     * payment axis rule's "every course is paid the same each month".
     */
    public function suggestedContribution(): ?float
    {
        return $this->monthly_contribution === null ? null : (float) $this->monthly_contribution;
    }

    /**
     * This strategy's own proposed changes along the way.
     *
     * Ordering is baked into the relationship, the DebtPlan::actions()
     * precedent, so no consumer has to remember to ask for it — two milestones
     * on one date are applied in this order and the card lists them in it.
     *
     * These are *proposals*. The situation's own milestones (strategy_id null)
     * are facts and are inherited by every course including this one; see the
     * milestone rule in docs/retirement-rules.md.
     */
    public function milestones(): HasMany
    {
        return $this->hasMany(RetirementMilestone::class, 'strategy_id')
            ->orderBy('sort_order')
            ->orderBy('id');
    }

    public function isApplied(): bool
    {
        return $this->applied_at !== null;
    }

    /**
     * The fields applying actually writes onto the accounts and the plan —
     * what "matches what was applied" means. `RetirementStrategyApplier`
     * freezes this shape into `applied_snapshot` at apply time;
     * `driftedSinceApplied()` compares the same shape against it.
     *
     * Deliberately excludes `name`, `note` and the post-retirement columns —
     * see the `applied_snapshot` migration for why.
     *
     * @return array{risk_profile: string, expected_return_pct: ?float, allocation: ?array, retirement_age: ?int, monthly_contribution: ?float}
     */
    public function appliedFields(): array
    {
        return [
            'risk_profile' => $this->risk_profile->value,
            'expected_return_pct' => $this->expected_return_pct === null ? null : (float) $this->expected_return_pct,
            'allocation' => $this->allocation,
            'retirement_age' => $this->retirement_age,
            'monthly_contribution' => $this->monthly_contribution === null ? null : (float) $this->monthly_contribution,
        ];
    }

    /**
     * Whether this strategy still says what it said the last time it was
     * applied.
     *
     * Compares against the frozen `applied_snapshot` rather than the live
     * accounts, deliberately: a preset's mix is resolved from the glide path
     * at the strategy's horizon, which moves every month with zero edits, so
     * a live comparison would flag drift for everyone, constantly, for
     * reasons that have nothing to do with editing. This asks only whether
     * the strategy row itself has changed since applying — which is also why
     * renaming a strategy or editing its note never flips this.
     *
     * False for a strategy applied before this existed (no snapshot yet):
     * there is nothing to compare against, so it reads as matching until the
     * next apply captures one, rather than guessing.
     */
    public function driftedSinceApplied(): bool
    {
        if (! $this->isApplied() || $this->applied_snapshot === null) {
            return false;
        }

        $now = $this->appliedFields();
        $then = $this->applied_snapshot;

        if ($now['risk_profile'] !== ($then['risk_profile'] ?? null)) {
            return true;
        }

        if ($now['retirement_age'] !== ($then['retirement_age'] ?? null)) {
            return true;
        }

        if (! $this->sameOrBothNull($now['expected_return_pct'], $then['expected_return_pct'] ?? null)) {
            return true;
        }

        if (! $this->sameOrBothNull($now['monthly_contribution'], $then['monthly_contribution'] ?? null)) {
            return true;
        }

        $nowMix = PortfolioAllocation::fromArray($now['allocation']);
        $thenMix = PortfolioAllocation::fromArray($then['allocation'] ?? null);

        return ! ($nowMix === null ? $thenMix === null : $nowMix->equals($thenMix));
    }

    private function sameOrBothNull(?float $a, ?float $b): bool
    {
        if ($a === null || $b === null) {
            return $a === $b;
        }

        return abs($a - $b) < 0.005;
    }
}
