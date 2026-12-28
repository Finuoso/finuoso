<?php

namespace App\Models;

use App\Enums\GoalTargetSource;
use App\Enums\SavingsGoalStatus;
use App\Models\Concerns\BelongsToUser;
use App\Support\GoalTargetDerivation;
use App\Support\UserClock;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Carbon;

class SavingsGoal extends Model
{
    use BelongsToUser, HasFactory;

    /** How far behind the elapsed-time expectation still counts as on track. */
    private const TOLERANCE = 0.05;

    protected $fillable = [
        'name', 'category_id', 'target_amount', 'target_source', 'target_derivation',
        'target_date', 'current_amount', 'started_on',
        'closed_at', 'closed_spent', 'closed_note',
    ];

    /**
     * Memo for the linked-accounts branch of currentAmount(), which is a SUM
     * query *per linked account*. One savings card asks for it through
     * status(), progressSegments() and its own money readout, and again from
     * the page's roll-up — four to six round trips where there used to be two.
     *
     * Deliberately only that branch: the manual branch is a cast attribute read
     * and costs nothing, and memoizing it would make an in-memory write to
     * current_amount invisible to the next call.
     */
    private ?float $linkedBalanceMemo = null;

    protected function casts(): array
    {
        return [
            'target_amount' => 'decimal:2',
            'target_source' => GoalTargetSource::class,
            'target_derivation' => 'array',
            'current_amount' => 'decimal:2',
            'target_date' => 'date',
            'started_on' => 'date',
            'closed_at' => 'datetime',
            'closed_spent' => 'decimal:2',
        ];
    }

    /**
     * Goals still being saved for. Every live reader takes this — the roll-up
     * sentence, the payment axis's savings stock, GoalSeeds, all three guidance
     * rules — because a finished goal is history rather than something the user
     * has.
     *
     * Named for enactment_items' own open()/done() pair, which is the same
     * nullable-timestamp shape. `closed()` is only ever the Finished section.
     */
    public function scopeOpen(Builder $query): Builder
    {
        return $query->whereNull($query->qualifyColumn('closed_at'));
    }

    /** Finished, and kept. Never deleted by anything. */
    public function scopeClosed(Builder $query): Builder
    {
        return $query->whereNotNull($query->qualifyColumn('closed_at'));
    }

    public function isClosed(): bool
    {
        return $this->closed_at !== null;
    }

    /**
     * The budget line that pays into this goal, the twin of a debt's and a
     * retirement account's funding link. Only an input to
     * GoalBudgetReconciler, never an override of what the goal needs.
     */
    public function fundingLine(): BelongsTo
    {
        return $this->belongsTo(Category::class, 'category_id');
    }

    /**
     * What a closed goal had left over the amount it was closed against.
     *
     * Derived rather than stored, for the reason GoalTargetDerivation::amount()
     * and ChargeDerivation::figure() are both recomputed: a stored total can
     * disagree with its own working. `current_amount` *is* the leftover after a
     * close-out, so this is only a name for it — but it is the name the Finished
     * card and the guidance copy both want, and asking for `current_amount` on a
     * goal that is no longer being funded reads as a live figure.
     */
    public function closedLeftover(): float
    {
        return $this->isClosed() ? round((float) $this->current_amount, 2) : 0.0;
    }

    public function accounts(): BelongsToMany
    {
        return $this->belongsToMany(Account::class);
    }

    /**
     * Dated goals first, soonest first; ongoing ones after them, by name.
     *
     * `orderBy('target_date')` alone sorts NULLs *first* in both SQLite and
     * MySQL, which floats every deadline-less goal above the ones with a
     * deadline. The raw predicate yields 0/1 in both drivers, so it needs no
     * per-driver branch. The name is the tiebreaker the ongoing goals need —
     * they all tie at NULL and would otherwise come back in whatever order the
     * table felt like.
     */
    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderByRaw('target_date is null')->orderBy('target_date')->orderBy('name');
    }

    /** No target date: a goal that tracks a balance with no deadline. */
    public function isOngoing(): bool
    {
        return $this->target_date === null;
    }

    /**
     * Whether the target came from a recipe rather than from the user's own hand.
     *
     * Reads the **column**, not the blob, and the division is deliberate:
     * `target_source` is the queryable flag (it is what lets a rule ask which
     * goal is the emergency fund), while `target_derivation` is the working
     * behind the figure. The controller writes the pair together, so they agree;
     * where a blob has gone bad the goal is still derived and the card offers a
     * recalculation rather than pretending the user typed the number.
     */
    public function isDerived(): bool
    {
        return $this->target_source !== null;
    }

    /**
     * How the target was worked out — always answers, reading an absent or
     * malformed blob as empty, the RetirementPlan::spendDerivation() shape. The
     * source itself is the cast column, `$goal->target_source`.
     */
    public function targetDerivation(): GoalTargetDerivation
    {
        return GoalTargetDerivation::fromArray($this->target_derivation);
    }

    /** Saved so far: the linked accounts' combined live balance, or the manually stored amount. */
    public function currentAmount(): float
    {
        if ($this->accounts->isEmpty()) {
            return (float) $this->current_amount;
        }

        return $this->linkedBalanceMemo ??= round(
            $this->accounts->sum(fn (Account $account) => $account->currentBalance()), 2,
        );
    }

    /** Reloading the row reloads its accounts, so the memo over them must go with it. */
    public function refresh(): static
    {
        $this->linkedBalanceMemo = null;

        return parent::refresh();
    }

    /** Fraction of the goal actually funded, 0..1 (uncapped above 1). */
    public function actualProgress(): float
    {
        if ((float) $this->target_amount <= 0) {
            return 0.0;
        }

        return $this->currentAmount() / (float) $this->target_amount;
    }

    /**
     * Fraction of the savings window elapsed, clamped 0..1 — null for an
     * ongoing goal, which has no window. Null rather than 0.0 or 1.0 because
     * both of those are real answers a dated goal can give, so every caller has
     * to branch on "there is no expectation" rather than paint one.
     */
    public function expectedProgress(?Carbon $today = null): ?float
    {
        if ($this->isOngoing()) {
            return null;
        }

        $today ??= UserClock::today();
        $totalDays = $this->started_on->diffInDays($this->target_date, false);

        if ($totalDays <= 0) {
            return 1.0;
        }

        $elapsed = $this->started_on->diffInDays($today, false);

        return max(0.0, min(1.0, $elapsed / $totalDays));
    }

    /**
     * Funded once the saved amount has reached the target *to the cent*.
     * Compared as integer cents rather than as floats: currentAmount() is a
     * rounded sum of account balances while target_amount arrives from a
     * decimal:2 cast as a string, so a goal saved to exactly its target lands a
     * hair under it often enough that a raw >= prints "Behind" over a bar
     * reading 100%. The round-both-sides rule the live-totals rule states.
     */
    public function isFullyFunded(): bool
    {
        if ((float) $this->target_amount <= 0) {
            return false; // actualProgress() answers 0.0 here; the two must agree
        }

        return (int) round($this->currentAmount() * 100)
            >= (int) round((float) $this->target_amount * 100);
    }

    /**
     * What is saved here *past* the target — the part of this balance the goal
     * no longer has a claim on.
     *
     * The savings half of the payment-capacity split: a goal $3,000 over target
     * is holding $3,000 that funding it does not need, and the debt and
     * retirement axes band that money differently from the money still doing a
     * job. Its twin is committedAmount(), and the pair is defined so that
     * **committedAmount() + pastTargetAmount() === currentAmount() exactly**,
     * for every goal, in cents. That invariant is what keeps the split a
     * subdivision of the existing savings total rather than a new figure that
     * can disagree with it; PaymentCapacity leans on it directly.
     *
     * A goal with **no target amount** has nothing past its target, and the
     * whole balance is committed. The naive max(0, current - 0) would call all
     * of it spare, which is backwards — money set aside with no stated finish
     * line is not money the goal is done with. It is also the reading that
     * agrees with the rest of the model: actualProgress() answers 0.0 and
     * isFullyFunded() answers false for exactly this case.
     */
    public function pastTargetAmount(): float
    {
        $target = (float) $this->target_amount;

        if ($target <= 0) {
            return 0.0;
        }

        return round(max(0.0, $this->currentAmount() - $target), 2);
    }

    /** What is still to save, in cents-exact dollars; 0.0 once funded. */
    public function remainingAmount(): float
    {
        return max(0.0, round((float) $this->target_amount - $this->currentAmount(), 2));
    }

    /** What is saved here toward the target and still doing its job. */
    public function committedAmount(): float
    {
        return round($this->currentAmount() - $this->pastTargetAmount(), 2);
    }

    /**
     * The one definition of what a goal is doing. Fully funded outranks
     * everything — a finished goal is not "behind" because its deadline is
     * close — and an ongoing goal that is not funded is NotFullyFunded, never
     * Behind, because with no window there is no trend to be behind.
     */
    public function status(?Carbon $today = null): SavingsGoalStatus
    {
        if ($this->isFullyFunded()) {
            return SavingsGoalStatus::FullyFunded;
        }

        $expected = $this->expectedProgress($today);

        if ($expected === null) {
            return SavingsGoalStatus::NotFullyFunded;
        }

        return $this->actualProgress() >= $expected - self::TOLERANCE
            ? SavingsGoalStatus::OnTrack
            : SavingsGoalStatus::Behind;
    }

    /**
     * The progress bar's segments, as percentages of the full track.
     *
     * Under the line there is one segment and its width *is* the label, so the
     * printed figure and the paint can never disagree by a rounding step.
     *
     * At or over it the bar is full and splits at the target: the segments are
     * shares of *what has been saved*, not of the target, or the bar would run
     * off the end of its track. At 127% the funded part is 10000/127 = 78.7% of
     * the width and the overage takes the remaining 21.3%, while `percent`
     * stays the real 127 the label prints.
     *
     * The overage is 100 minus the rounded funded width rather than its own
     * rounding, so the pair sums to exactly 100.0 — rounded independently they
     * can land at 99.9 and leave a sliver of empty track inside a bar whose
     * whole point is that it is full.
     *
     * The split appears only once `percent` exceeds 100, i.e. once the overage
     * is at least half a point wide. A goal 0.4% past its target draws one full
     * bar labeled 100%, which is what isFullyFunded() says about it too.
     *
     * @return array{percent: int, funded: float, overage: float}
     */
    public function progressSegments(): array
    {
        $percent = (int) round(max(0.0, $this->actualProgress()) * 100);

        if ($percent <= 100) {
            return ['percent' => $percent, 'funded' => (float) $percent, 'overage' => 0.0];
        }

        $funded = round(10000 / $percent, 1);

        return ['percent' => $percent, 'funded' => $funded, 'overage' => round(100 - $funded, 1)];
    }
}
