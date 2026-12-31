<?php

namespace App\Support;

use App\Enums\GoalTargetSource;
use Illuminate\Support\Carbon;

/**
 * How a savings goal's target amount was arrived at.
 *
 * Stored as JSON on savings_goals.target_derivation beside the figure itself —
 * the figure-plus-working pair retirement spend (RetirementSpendDerivation) and
 * the debt charge forecast (ChargeDerivation) both use. The number alone would
 * support neither of the two things this feature needs: it could not be aged,
 * so nothing could notice the user's expenses had moved away from it, and it
 * could not be revised without re-deriving from scratch and losing what the
 * user had chosen.
 *
 * **The basis is stored, and re-basing is an explicit act** — the charge-basis
 * rule, one level up. `basis` is what the budget or the tracked year read at
 * commit time, `params` is what the user chose of it, and `amount()` is their
 * product. Re-opening the goal shows the stored basis and the stored months, so
 * pressing Save again writes the same number it read. Nothing recomputes on its
 * own; the world drifting away from `basis` is what `goal-target-drifted`
 * exists to mention.
 *
 * **`amount()` is the drift baseline, not `savings_goals.target_amount`.** The
 * two are usually equal and are allowed to differ: a user who rounds $18,402 up
 * to $19,000 has not made their goal stale, and comparing a fresh recommendation
 * against the stored target would nag them about their own rounding forever.
 * Drift means the world moved, which is the only thing worth a nudge.
 *
 * **Read-tolerant by construction**, in the manner of ChargeDerivation and
 * GuidanceSnapshot::fromArray() — unknown keys dropped, an unrecognized source
 * reading as no derivation at all, a malformed blob reading as empty. A blob
 * written by one release is read by the next, and the goal card that renders
 * this must never 500 because an older shape is on disk. That tolerance is also
 * what lets a later source land without a migration.
 */
final class GoalTargetDerivation
{
    /**
     * @param  array<string, mixed>  $params
     */
    private function __construct(
        public readonly ?GoalTargetSource $source,
        public readonly array $params,
        public readonly float $basis,
        public readonly ?string $computedAt,
    ) {}

    /**
     * @param  array<string, mixed>  $params
     */
    public static function make(
        GoalTargetSource $source,
        array $params,
        float $basis,
        ?string $computedAt = null,
    ): self {
        return new self($source, self::cleanParams($source, $params), round($basis, 2), $computedAt);
    }

    public static function empty(): self
    {
        return new self(null, [], 0.0, null);
    }

    /**
     * @param  array<string, mixed>|null  $data
     */
    public static function fromArray(?array $data): self
    {
        if (! is_array($data)) {
            return self::empty();
        }

        $source = GoalTargetSource::tryFrom((string) ($data['source'] ?? ''));

        // An unrecognized source is not a derivation. Falling back to some
        // default source would put a recipe on screen the user never chose, and
        // would let a drift nudge fire about arithmetic nobody asked for.
        if ($source === null) {
            return self::empty();
        }

        return new self(
            source: $source,
            params: self::cleanParams($source, is_array($data['params'] ?? null) ? $data['params'] : []),
            basis: round((float) ($data['basis'] ?? 0), 2),
            computedAt: isset($data['computed_at']) ? (string) $data['computed_at'] : null,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'source' => $this->source?->value,
            'params' => $this->params,
            'basis' => round($this->basis, 2),
            'computed_at' => $this->computedAt,
        ];
    }

    /**
     * The target this derivation resolves to.
     *
     * Recomputed from the basis and the parameters rather than stored a second
     * time, for the reason ChargeDerivation::figure() and
     * RetirementSpendDerivation::total() both recompute: a stored total can
     * disagree with its own working, and then the goal card shows a number that
     * nothing beside it adds up to.
     */
    public function amount(): float
    {
        return match ($this->source) {
            GoalTargetSource::MonthsOfExpenses => round($this->basis * $this->months(), 2),
            // Every other source's target *is* its basis. The default arm is
            // deliberate rather than lazy: a source added later is a whole
            // figure unless it says otherwise, and multiplied() is the one place
            // that exception is declared.
            null => 0.0,
            default => round($this->basis, 2),
        };
    }

    /** How many months of cover this recipe asks for; 0 for a source that does not multiply. */
    public function months(): int
    {
        return (int) ($this->params['months'] ?? 0);
    }

    /**
     * The expense groups the basis was narrowed to, empty for "all of them".
     *
     * @return list<string>
     */
    public function groups(): array
    {
        $groups = $this->params['groups'] ?? [];

        return is_array($groups) ? array_values(array_map('strval', $groups)) : [];
    }

    /**
     * The starter cushion the user chose to keep while expensive debt is paid
     * down — Level 1 of the emergency-fund ladder. Null means *not decided*,
     * never zero: the app does not invent the figure (the seed-never-invent
     * rule), so a fund with no cushion is one the ladder cannot place yet.
     * Only an emergency fund carries one. See the emergency-fund ladder rule
     * in docs/savings-goal-rules.md.
     */
    public function cushion(): ?float
    {
        if ($this->source !== GoalTargetSource::MonthsOfExpenses || ! isset($this->params['cushion'])) {
            return null;
        }

        return round((float) $this->params['cushion'], 2);
    }

    /**
     * Level 2: whether the user chose to hold a month of these expenses, rather
     * than only the cushion, while expensive debt is paid down. The month is
     * the stored basis, so it is a month of whatever groups the fund counts.
     */
    public function holdsMonth(): bool
    {
        return $this->source === GoalTargetSource::MonthsOfExpenses && ($this->params['hold_month'] ?? false) === true;
    }

    /** The bill's due date this target was set for, or null for every other source. */
    public function dueOn(): ?Carbon
    {
        return isset($this->params['due_on']) ? Carbon::parse($this->params['due_on']) : null;
    }

    /** Whether the user chose to leave tax on income out of a month of expenses. */
    public function skipsIncomeTax(): bool
    {
        return $this->source === GoalTargetSource::MonthsOfExpenses && ($this->params['skip_income_tax'] ?? false) === true;
    }

    public function isDerived(): bool
    {
        return $this->source !== null;
    }

    public function isEmpty(): bool
    {
        return $this->source === null;
    }

    /**
     * How many days old the reading behind this figure is. Null when there is
     * no date to age — a hand-typed target is not stale, it is just a figure.
     */
    public function ageInDays(?Carbon $today = null): ?int
    {
        if ($this->computedAt === null) {
            return null;
        }

        $today ??= UserClock::today();

        return max(0, (int) floor(
            Carbon::parse($this->computedAt)->startOfDay()->diffInDays($today->copy()->startOfDay()),
        ));
    }

    /**
     * Keep only the parameters this source actually takes, coerced to the
     * shapes amount() and the estimator expect.
     *
     * Clamped rather than trusted, the way ChargeDerivation clamps its
     * percentage: the target is the basis times this, so a blob claiming 900
     * months would put a number on screen that no control in the app could have
     * produced.
     *
     * @param  array<string, mixed>  $params
     * @return array<string, mixed>
     */
    private static function cleanParams(GoalTargetSource $source, array $params): array
    {
        return match ($source) {
            GoalTargetSource::MonthsOfExpenses => array_filter([
                'months' => max(1, min(36, (int) ($params['months'] ?? 1))),
                'groups' => is_array($params['groups'] ?? null)
                    ? array_values(array_map('strval', $params['groups']))
                    : null,
                // The emergency-fund ladder's two choices. Absent is meaningful
                // for the cushion — "not decided yet" — so a zero or a junk
                // value drops out rather than being stored as a decision.
                'cushion' => is_numeric($params['cushion'] ?? null) && (float) $params['cushion'] > 0
                    ? round(min((float) $params['cushion'], 999999999.0), 2)
                    : null,
                'hold_month' => filter_var($params['hold_month'] ?? false, FILTER_VALIDATE_BOOLEAN) ? true : null,
                'skip_income_tax' => filter_var($params['skip_income_tax'] ?? false, FILTER_VALIDATE_BOOLEAN) ? true : null,
            ], fn ($value) => $value !== null && $value !== []),
            GoalTargetSource::AnnualBudget => array_filter([
                'category_id' => is_numeric($params['category_id'] ?? null)
                    ? (int) $params['category_id']
                    : null,
                'group_name' => isset($params['group_name']) && $params['group_name'] !== ''
                    ? (string) $params['group_name']
                    : null,
            ], fn ($value) => $value !== null),
            GoalTargetSource::NextBill => array_filter([
                'bill_id' => is_numeric($params['bill_id'] ?? null) ? (int) $params['bill_id'] : null,
                // The day it was due when the target was set, so that the goal can
                // tell when the bill has moved on to its next one.
                'due_on' => is_string($params['due_on'] ?? null) && Carbon::hasFormat($params['due_on'], 'Y-m-d') ? $params['due_on'] : null,
            ], fn ($value) => $value !== null),
            GoalTargetSource::DebtBalances => array_filter([
                'debt_ids' => is_array($params['debt_ids'] ?? null)
                    ? array_values(array_map('intval', $params['debt_ids']))
                    : null,
            ], fn ($value) => $value !== null && $value !== []),
            GoalTargetSource::InsuranceGap => array_filter([
                'scenario_id' => is_numeric($params['scenario_id'] ?? null)
                    ? (int) $params['scenario_id']
                    : null,
            ], fn ($value) => $value !== null),
        };
    }
}
