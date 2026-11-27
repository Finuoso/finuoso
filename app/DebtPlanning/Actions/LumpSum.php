<?php

namespace App\DebtPlanning\Actions;

use App\DebtPlanning\PlanAction;
use App\DebtPlanning\PlanContext;
use App\Enactment\EnactmentAction;
use App\Enactment\EnactmentKind;
use App\Models\DebtAccount;
use Illuminate\Support\Collection;
use Illuminate\Support\Number;

/**
 * Put a one-time payment against one or more debts — a bonus, a tax refund,
 * money moved out of savings.
 *
 * When it comes from a savings goal the amount is *captured*, not linked: the
 * user types (or accepts a seeded) figure and the plan remembers that number.
 * A live link would make the debt projector model the goal's funding schedule
 * and would owe AccountLinkReleaser a release path, for an answer that does not
 * change once the money has moved.
 *
 * Two things it learned when plans grew several actions per debt:
 *
 * - **Several targets in one action**, because one windfall split across three
 *   cards is one decision, and spelling it as three actions made each of them
 *   describe itself against balances the others had already changed.
 * - **The excess spills** rather than evaporating. Paying $5,000 at a $2,000
 *   card used to clamp to $2,000 and silently drop $3,000, which is money the
 *   reader still has. It now cascades over the remaining debts in the plan's
 *   own strategy order — the same order the simulation would have sent it in
 *   the following month, so spilling costs the projection nothing it would not
 *   otherwise have found.
 */
class LumpSum extends PlanAction
{
    public function key(): string
    {
        return 'lump_sum';
    }

    public function label(): string
    {
        return 'Lump sum payment';
    }

    public function description(): string
    {
        return 'Put a one-time amount against one or more debts before the plan starts.';
    }

    public function rules(): array
    {
        return [
            'debt_id' => ['required_without:params.targets', 'nullable', 'integer'],
            'amount' => ['required_without:params.targets', 'nullable', 'numeric', 'gt:0', 'max:99999999'],
            'targets' => ['sometimes', 'array', 'min:1', 'max:12'],
            'targets.*.debt_id' => ['required', 'integer'],
            'targets.*.amount' => ['required', 'numeric', 'gt:0', 'max:99999999'],
        ];
    }

    public function messages(): array
    {
        return [
            'debt_id.required_without' => 'Tick at least one debt to pay.',
            'amount.required_without' => 'Tick at least one debt to pay.',
            'targets.min' => 'Tick at least one debt to pay.',
            'targets.*.amount.required' => 'Give an amount for every debt you ticked.',
        ];
    }

    public function apply(Collection $debts, array $params, PlanContext $context): Collection
    {
        $spare = 0.0;

        foreach ($this->requested($params) as $target) {
            $debt = $debts->firstWhere('id', $target['debt_id']);

            // A target that no longer exists degrades quietly and takes no
            // money anywhere — the rule the insurance projector's morph-lite
            // links follow. Spilling it would have a plan that names a deleted
            // debt silently pay a different one instead, which is a surprise
            // rather than a degradation.
            if ($debt === null) {
                continue;
            }

            $applied = min($target['amount'], $this->available($debt));

            if ($applied > 0) {
                $debt->balance = round((float) $debt->balance - $applied, 2);
            }

            $spare += $target['amount'] - max(0.0, $applied);
        }

        $this->spill($debts, $params, $context, $spare);

        return $debts;
    }

    public function summary(Collection $debts, array $params): string
    {
        $targets = $this->requested($params);

        if ($targets === []) {
            return 'Lump sum with nothing to pay — this action does nothing.';
        }

        $clauses = [];

        foreach ($targets as $target) {
            $debt = $debts->firstWhere('id', $target['debt_id']);
            $clauses[] = sprintf(
                '%s against %s',
                Number::currency($target['amount']),
                $debt->name ?? 'a debt that no longer exists',
            );
        }

        return sprintf('Pay %s up front.', $this->join($clauses));
    }

    /**
     * One payment per target, never one item for the whole action.
     *
     * Three debts paid from one bonus is three transfers on three different
     * days, and the reader ticks them off as they make them. Amounts are what
     * *actually* moves against the debts as they stand at this point in the
     * plan (`available()` clamps to the debt's own endpoint), not what was
     * typed — the action narration rule, and the reason this asks the running
     * collection rather than the stored balances.
     *
     * A target that resolves to nothing is silently absent rather than
     * present as a $0 errand; notices() is where that is already reported.
     *
     * **The spill is included, and has to be.** An over-large lump sum cascades
     * onto the other debts rather than evaporating, so the money the plan just
     * spent on the reader's behalf is larger than the targets they typed.
     * Emitting only the named targets would hand back a list that adds up to
     * less than what the projection assumes has left their account — the exact
     * shortfall this feature exists to close.
     *
     * `pay_by_date` is the one place in the app that supplies a real date for
     * a follow-up, so it is carried through where the debt has one.
     */
    public function enactment(Collection $debts, array $params, PlanContext $context): array
    {
        $items = [];
        $spare = 0.0;

        foreach ($this->requested($params) as $target) {
            $debt = $debts->firstWhere('id', $target['debt_id']);

            if ($debt === null) {
                continue;
            }

            $amount = min($target['amount'], $this->available($debt));
            $spare += $target['amount'] - max(0.0, $amount);

            if ($amount > 0) {
                $items[] = $this->payment($debt, $amount);
            }
        }

        foreach ($this->spillPlan($debts, $params, $context, $spare) as $hit) {
            $items[] = $this->payment($hit['debt'], $hit['amount']);
        }

        return $items;
    }

    private function payment(DebtAccount $debt, float $amount): EnactmentAction
    {
        return new EnactmentAction(
            kind: EnactmentKind::PayLumpSum,
            subject: $debt->name,
            title: sprintf('Pay %s against %s.', Number::currency(round($amount, 2)), $debt->name),
            detail: sprintf(
                'Finuoso now shows %s at %s. It is still %s until the payment goes out.',
                $debt->name,
                Number::currency(round((float) $debt->balance - $amount, 2)),
                Number::currency((float) $debt->balance),
            ),
            dueOn: $debt->pay_by_date,
        );
    }

    public function notices(Collection $debts, array $params, PlanContext $context): array
    {
        $notices = [];
        $spare = 0.0;

        foreach ($this->requested($params) as $target) {
            $debt = $debts->firstWhere('id', $target['debt_id']);

            if ($debt === null) {
                $notices[] = sprintf(
                    '%s was aimed at a debt that no longer exists — it is not spent.',
                    Number::currency($target['amount']),
                );

                continue;
            }

            $available = $this->available($debt);
            $over = round($target['amount'] - $available, 2);

            if ($available <= 0) {
                $spare += $target['amount'];
                $notices[] = sprintf('%s is already cleared by this point in the plan.', $debt->name);
            } elseif ($over > 0) {
                $spare += $over;
                $notices[] = sprintf(
                    'Only %s of the %s reaches %s — that clears it.',
                    Number::currency($available),
                    Number::currency($target['amount']),
                    $debt->name,
                );
            }
        }

        if ($spare > 0) {
            // Ask a copy: naming where the money lands must not move it.
            $copy = $debts->map(fn (DebtAccount $d) => clone $d)->values();
            $landed = $this->spill($copy, $params, $context, $spare);

            $notices[] = $landed === []
                ? sprintf('%s has nothing left to pay and is not spent.', Number::currency($spare))
                : sprintf('%s spills to %s.', Number::currency($spare), $this->join($landed));
        }

        return $notices;
    }

    /**
     * Cascade leftover money over the debts this action did not name, in the
     * plan's strategy order.
     *
     * @param  Collection<int, DebtAccount>  $debts
     * @return list<string> what it paid, in order, for notices()
     */
    private function spill(Collection $debts, array $params, PlanContext $context, float $spare): array
    {
        $landed = [];

        foreach ($this->spillPlan($debts, $params, $context, $spare) as $hit) {
            $hit['debt']->balance = round((float) $hit['debt']->balance - $hit['amount'], 2);
            $landed[] = sprintf('%s (%s)', $hit['debt']->name, Number::currency($hit['amount']));
        }

        return $landed;
    }

    /**
     * Where the excess *would* land, without moving anything.
     *
     * Split out from spill() so enactment() can ask the same question — a
     * spilled dollar is a payment the reader has to actually make, and telling
     * them only about the named targets would understate what the plan just
     * spent on their behalf. Computing the whole walk before mutating is
     * equivalent to mutating as it goes, because each debt is visited once.
     *
     * @param  Collection<int, DebtAccount>  $debts
     * @return list<array{debt: DebtAccount, amount: float}>
     */
    private function spillPlan(Collection $debts, array $params, PlanContext $context, float $spare): array
    {
        if ($spare <= 0) {
            return [];
        }

        $named = array_column($this->requested($params), 'debt_id');
        $hits = [];

        foreach ($context->order($debts) as $debt) {
            if ($spare <= 0) {
                break;
            }

            // A named target is skipped even when it still owes something: it
            // was named with an amount, and quietly paying it more would make
            // the typed figure a lie.
            if (in_array((int) $debt->id, $named, true)) {
                continue;
            }

            $applied = min($spare, $this->available($debt));

            if ($applied <= 0) {
                continue;
            }

            $spare = round($spare - $applied, 2);
            $hits[] = ['debt' => $debt, 'amount' => round($applied, 2)];
        }

        return $hits;
    }

    /**
     * What was asked for, in one shape. A missing `targets` list falls back to
     * the scalar pair the offer analyzer and every stored row still write.
     *
     * @return list<array{debt_id: int, amount: float}>
     */
    private function requested(array $params): array
    {
        $targets = $params['targets'] ?? null;

        if (! is_array($targets) || $targets === []) {
            return isset($params['debt_id'], $params['amount'])
                ? [['debt_id' => (int) $params['debt_id'], 'amount' => (float) $params['amount']]]
                : [];
        }

        return array_values(array_map(fn (array $t) => [
            'debt_id' => (int) ($t['debt_id'] ?? 0),
            'amount' => (float) ($t['amount'] ?? 0),
        ], array_filter($targets, 'is_array')));
    }

    /** Balance above the debt's own endpoint — a target of $500 is not $0. */
    private function available(DebtAccount $debt): float
    {
        return max(0.0, (float) $debt->balance - (float) ($debt->balance_target ?? 0));
    }

    /** @param  list<string>  $parts */
    private function join(array $parts): string
    {
        return count($parts) === 1 ? $parts[0] : implode(', ', array_slice($parts, 0, -1)).' and '.end($parts);
    }
}
