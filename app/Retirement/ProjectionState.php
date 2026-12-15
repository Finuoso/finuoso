<?php

namespace App\Retirement;

use App\Enums\RetirementTaxTreatment;
use App\Models\RetirementAccount;
use App\Support\RetirementAssumptions;
use Illuminate\Support\Collection;

/**
 * The mutable trajectory a milestone changes, in the one shape both engine
 * entry points can drive.
 *
 * This class is what stops a milestone having to be written twice. The
 * projector has two walks and they must stay independent — RetirementProjector
 * ::simulate() walks money month by month and basis() accumulates the affine
 * coefficients, and RetirementDrawdownTest proves nothing at all if one is
 * derived from the other. But a milestone only ever performs **affine
 * operations**: scale a balance, move a fraction of one account into another,
 * add a constant, set a rate. Every one of those is expressible on the pair
 * (a, b) where `balance_i = a_i + C * b_i`, and every one of them degenerates
 * correctly to plain money when b is left at zero.
 *
 * So simulate() seeds `a` with the real balances and never touches `b`; basis()
 * seeds `a` with the balances and accrues one dollar of contribution into `b`.
 * The handlers in Milestones/ see only this object and cannot tell which walk
 * is driving them.
 *
 * The parameters below the accumulators — rates, weights, the match, drawdownRate,
 * spendFactor, spendDelta, incomes — are the *knobs*: a milestone turns one, and
 * whichever walk is running reads it on the following month. The accumulators
 * are the walk's own business.
 *
 * Accounts are addressed by **index**, not by id, because a milestone may add
 * one (an allocation shift into a fund that does not exist yet) and a derived
 * account has no id. `indexOf()` is the only place an id is resolved, and it
 * answers null for a deleted account so the handler can degrade quietly — the
 * rule the debt registry and the insurance morph-lite links both follow.
 */
final class ProjectionState
{
    /** @var array<int, float> Per account: the contribution-independent term. */
    public array $a = [];

    /** @var array<int, float> Per account: the coefficient on $1/mo of contribution. */
    public array $b = [];

    /** @var array<int, float> Per account: the monthly rate of return. */
    public array $rates = [];

    /** @var array<int, float> Per account: its share of one dollar of contribution. */
    public array $weights = [];

    /** @var array<int, float> Per account: the employer match per dollar contributed (1.0 = dollar for dollar). */
    public array $matchRate = [];

    /** @var array<int, float> Per account: the most the employer adds in a month. */
    public array $matchCap = [];

    /**
     * @var array<int, float> Per account: what a dollar in it is worth once it
     *                        is spent, 1 − the retirement tax rate for a pre-tax account and 1 for any
     *                        other. Applied at merge(), see there.
     */
    public array $keep = [];

    /** @var array<int, string> Per account: its name, for a milestone's own summary copy. */
    public array $names = [];

    /** @var array<int, int|null> Per account: the stored id, or null for a derived one. */
    public array $ids = [];

    /** The pot after the accounts merge at retirement — see merge(). */
    public float $poolA = 0.0;

    public float $poolB = 0.0;

    public float $poolD = 0.0;

    /**
     * What $1 held at the retirement date is worth now: zero while still
     * contributing, 1.0 the moment the accounts merge, and carried by the
     * drawdown rate thereafter.
     *
     * The fourth affine coefficient, and the one that lets the planner answer
     * *how big must the pot be* rather than only *how big will it be*. A
     * shortfall measured at the horizon divides by this to come back to a
     * figure at the retirement date. It needs no handling in credit() or
     * moveFraction(): a constant sum belongs to `a`, and after the merge there
     * is only one pot to move money within. setRate() reaches it for free,
     * through the drawdownRate the walk multiplies it by.
     */
    public float $poolK = 0.0;

    /** The monthly rate the merged pot earns. A step function once milestones move it. */
    public float $drawdownRate;

    /**
     * A multiplier on the stated retirement spend, **absolute rather than
     * cumulative**: two spend changes of 0.85 and 0.70 leave the factor at 0.70,
     * not 0.595. "From 85, spend 70% of what I planned" is what a reader means,
     * and a cumulative reading makes the second milestone's effect depend on
     * whether the first one is still in the list.
     */
    public float $spendFactor = 1.0;

    /** A flat monthly addition to spending, in today's dollars. Rides the spend inflator. */
    public float $spendDelta = 0.0;

    /**
     * A multiplier on the monthly contribution — the slider's figure — **absolute
     * rather than cumulative**, for the spendFactor reason: "from 50, contribute
     * 150%" then "from 60, stop" leaves it at 0, not at 0 × 1.5.
     *
     * It scales what each month *adds*, never `weights`: credit() splits an
     * unnamed one-off by those weights, and a stop that zeroed them would make a
     * later inheritance vanish. Because the factor does not depend on the
     * contribution itself, basis() can carry it as `b += weight × factor` and
     * the trajectory stays affine in C. See the milestone rule in
     * docs/retirement-rules.md.
     */
    public float $contributionFactor = 1.0;

    /** @var list<array{amount: float, growth: float, from: int, until: int|null}> */
    public array $incomes = [];

    /** True once the accounts have merged; the far side of the retirement date. */
    public bool $retired = false;

    private function __construct(float $drawdownRate)
    {
        $this->drawdownRate = $drawdownRate;
    }

    /**
     * Seed the state from the accounts as they stand.
     *
     * `$assumptions->returnPct` overrides every account's own rate when a
     * strategy states one — the pre-existing behavior, kept here so there is
     * still exactly one place that decides it.
     *
     * @param  Collection<int, RetirementAccount>  $accounts
     * @param  array<int, float>  $weights
     */
    public static function seed(
        Collection $accounts,
        RetirementAssumptions $assumptions,
        array $weights,
    ): self {
        $state = new self($assumptions->postRetirementReturnPct / 100 / 12);

        foreach ($accounts->values() as $idx => $account) {
            $state->a[$idx] = (float) $account->balance;
            $state->b[$idx] = 0.0;
            $state->rates[$idx] = ($assumptions->returnPct ?? $account->resolvedReturn()) / 100 / 12;
            $state->weights[$idx] = $weights[$idx] ?? 0.0;
            $state->matchRate[$idx] = max(0.0, (float) ($account->employer_match_rate_pct ?? 100)) / 100;
            $state->matchCap[$idx] = max(0.0, (float) $account->employer_match_monthly);
            $state->keep[$idx] = ($account->tax_treatment ?? RetirementTaxTreatment::PreTax)->taxedOnWithdrawal()
                ? 1 - $assumptions->retirementTaxPct / 100
                : 1.0;
            $state->names[$idx] = (string) $account->name;
            $state->ids[$idx] = $account->id === null ? null : (int) $account->id;
        }

        return $state;
    }

    /**
     * What one more dollar of the slider's contribution adds in employer match
     * to this account this month, while the match is under its cap: the rate,
     * times the account's share of the dollar, times the contribution factor.
     * A cut lowers it, a raise lifts it, a stop zeroes it.
     */
    public function matchSlope(int $i): float
    {
        return ($this->matchRate[$i] ?? 0.0) * ($this->weights[$i] ?? 0.0) * $this->contributionFactor;
    }

    /**
     * The employer match this month at a monthly contribution of C:
     * min(slope × C, cap). The money walk's figure. min() is not affine, so
     * basis() cannot carry it as one line; it carries one line per piece
     * instead, split at C = cap ÷ slope (the match rule in
     * docs/retirement-rules.md).
     */
    public function matchAt(int $i, float $contribution): float
    {
        return min($this->matchSlope($i) * max(0.0, $contribution), $this->matchCap[$i] ?? 0.0);
    }

    /**
     * Whether this account's match is at its cap this month for any
     * contribution inside the piece that $pieceAt sits in. basis() asks this
     * at a point strictly inside a piece, so the answer holds for the whole
     * piece.
     */
    public function matchCapped(int $i, float $pieceAt): bool
    {
        return $this->matchSlope($i) * $pieceAt >= ($this->matchCap[$i] ?? 0.0);
    }

    /**
     * The contributions at which an account's match reaches its cap this
     * month: one per matched account, cap ÷ slope.
     *
     * @return list<float>
     */
    public function matchBreakpoints(): array
    {
        $points = [];

        foreach ($this->indexes() as $i) {
            $slope = $this->matchSlope($i);

            if ($slope > 0 && ($this->matchCap[$i] ?? 0.0) > 0) {
                $points[] = $this->matchCap[$i] / $slope;
            }
        }

        return $points;
    }

    /** The index holding this stored account id, or null if it is not in the plan. */
    public function indexOf(?int $accountId): ?int
    {
        if ($accountId === null) {
            return null;
        }

        $idx = array_search($accountId, $this->ids, strict: true);

        return $idx === false ? null : (int) $idx;
    }

    /** @return list<int> */
    public function indexes(): array
    {
        return array_keys($this->a);
    }

    /**
     * A fund the plan did not have — the destination of an allocation shift into
     * something new. It receives no contribution and no match: a reallocation
     * moves money that is already there, and redirecting *new* money is a
     * different statement the user has not made.
     */
    public function addAccount(string $name, float $annualReturnPct, float $keep = 1.0): int
    {
        $idx = $this->a === [] ? 0 : max(array_keys($this->a)) + 1;

        $this->a[$idx] = 0.0;
        $this->b[$idx] = 0.0;
        $this->rates[$idx] = $annualReturnPct / 100 / 12;
        $this->weights[$idx] = 0.0;
        $this->matchRate[$idx] = 0.0;
        $this->matchCap[$idx] = 0.0;
        $this->keep[$idx] = $keep;
        $this->names[$idx] = $name;
        $this->ids[$idx] = null;

        return $idx;
    }

    /**
     * Move a fraction of one account into another.
     *
     * Both terms move, which is the whole reason a reallocation is stated as a
     * percentage rather than as a dollar figure: 40% of whatever is there is
     * always available, so nothing has to be clamped, and `min()` is the one
     * operation that would cost the affine identity the two live sliders rest
     * on. See the affine-basis rule in docs/retirement-rules.md.
     */
    public function moveFraction(int $from, int $to, float $fraction): void
    {
        if (! isset($this->a[$from], $this->a[$to]) || $from === $to) {
            return;
        }

        $fraction = max(0.0, min(1.0, $fraction));

        $movedA = $this->a[$from] * $fraction;
        $movedB = $this->b[$from] * $fraction;

        $this->a[$from] -= $movedA;
        $this->b[$from] -= $movedB;
        $this->a[$to] += $movedA;
        $this->b[$to] += $movedB;
    }

    /**
     * Add (or, negative, remove) a constant sum.
     *
     * After retirement it lands on the pot, which is the only balance there is.
     * Before it, a named account takes it whole and an unnamed one is split by
     * the same contribution weights new money already follows — the shape the
     * user has chosen, rather than a second opinion about it.
     */
    public function credit(float $amount, ?int $index = null): void
    {
        if ($this->retired) {
            $this->poolA += $amount;

            return;
        }

        if ($index !== null && isset($this->a[$index])) {
            $this->a[$index] += $amount;

            return;
        }

        if ($this->a === []) {
            return;
        }

        foreach ($this->indexes() as $idx) {
            $this->a[$idx] += $amount * $this->weights[$idx];
        }
    }

    /**
     * Set a rate of return, as a nominal annual percentage.
     *
     * After retirement the accounts no longer exist separately, so this always
     * moves the pot's own rate and $index is ignored — the one-pot rule the
     * drawdown has always followed. Before it, a null index means every account.
     */
    public function setRate(?int $index, float $annualPct): void
    {
        if ($this->retired) {
            $this->drawdownRate = $annualPct / 100 / 12;

            return;
        }

        if ($index !== null) {
            if (isset($this->rates[$index])) {
                $this->rates[$index] = $annualPct / 100 / 12;
            }

            return;
        }

        foreach ($this->indexes() as $idx) {
            $this->rates[$idx] = $annualPct / 100 / 12;
        }
    }

    /**
     * Retirement: the accounts stop being separate.
     *
     * A withdrawal order across accounts is a tax question this app does not
     * model, and inventing one would make the figure look more precise than it
     * is. What a milestone *can* do on this side is move the pot's rate, which
     * is what expresses "I shifted to something safer at 75" without claiming to
     * know which dollars were sold.
     *
     * Each account enters the pot at what it is worth once spent: a pre-tax
     * account scaled by 1 − the retirement tax rate. Drawn pro rata, that is
     * exactly the need grossed up for the share paid from pre-tax money
     * (W ÷ (1 − s·t) out of the whole pot is W out of the pot after the
     * haircut), and a scale is affine where a gross-up by a C-dependent share
     * is not (the retirement-tax rule in docs/retirement-rules.md).
     */
    public function merge(): void
    {
        if ($this->retired) {
            return;
        }

        $this->poolA = 0.0;
        $this->poolB = 0.0;
        foreach ($this->indexes() as $i) {
            $this->poolA += $this->a[$i] * ($this->keep[$i] ?? 1.0);
            $this->poolB += $this->b[$i] * ($this->keep[$i] ?? 1.0);
        }
        $this->poolD = 0.0;
        // A dollar standing here is worth exactly itself; every later month
        // compounds it, which is what makes poolK the exchange rate between a
        // shortfall at the horizon and a target at the retirement date.
        $this->poolK = 1.0;
        $this->retired = true;
    }

    /** The contribution-independent term of the whole portfolio, either side of the merge. */
    public function portfolioA(): float
    {
        return $this->retired ? $this->poolA : array_sum($this->a);
    }

    /** The coefficient on $1/mo of contribution across the whole portfolio. */
    public function portfolioB(): float
    {
        return $this->retired ? $this->poolB : array_sum($this->b);
    }

    /**
     * Recurring income in force at this month, in today's dollars grown to it.
     *
     * A stream's own growth runs from **today**, not from the month it starts,
     * so the figure typed into the form is read the same way the retirement
     * spend figure is: what it is worth now. A stream that has not started, or
     * has ended, contributes nothing.
     */
    public function incomeAt(int $month): float
    {
        $total = 0.0;

        foreach ($this->incomes as $income) {
            if ($month < $income['from'] || ($income['until'] !== null && $month > $income['until'])) {
                continue;
            }

            $total += $income['amount'] * pow(1 + $income['growth'], $month / 12);
        }

        return $total;
    }
}
