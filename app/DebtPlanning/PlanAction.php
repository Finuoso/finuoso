<?php

namespace App\DebtPlanning;

use App\Enactment\EnactmentAction;
use App\Models\DebtAccount;
use Illuminate\Support\Collection;

/**
 * One kind of move a payoff plan can make.
 *
 * A subclass says what it is called, what it needs, and how it changes a set of
 * debts. It never touches the database and never sees a request: the projector
 * hands it a *cloned* debt collection and its own stored params, so an action
 * is a pure function of those two and is unit-testable on its own.
 *
 * Actions all apply at month 0, before the simulation runs. That covers the
 * moves people actually make against an offer in front of them — transfer this
 * balance, throw the bonus at that card — and needs nothing from the
 * simulation loop. Timed events (a lump sum in month 6) want an $events
 * parameter in DebtPayoffCalculator and are deliberately not here yet.
 *
 * A missing target degrades rather than throwing, the rule the insurance
 * projector's morph-lite links follow: a plan referencing a debt the user has
 * since deleted is a plan whose action does nothing, not a 500.
 */
abstract class PlanAction
{
    /** Stable key stored in debt_plan_actions.type. Never change one in place. */
    abstract public function key(): string;

    abstract public function label(): string;

    /** What this action is for, shown under the picker. */
    abstract public function description(): string;

    /**
     * Validation for this action's params, keyed without the `params.` prefix.
     *
     * @return array<string, mixed>
     */
    abstract public function rules(): array;

    /**
     * Messages for this action's own rules, keyed without the `params.` prefix.
     *
     * The multi-debt rows are the reason it exists: their requirement lands on
     * `sources`/`targets`, which is an array rather than a control, so the
     * default sentence names a field the reader cannot see. An unmatched key
     * goes to the summary alert atop the modal (the modal form rule), and that
     * summary should read like English.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [];
    }

    /**
     * Apply the move. $debts is already a clone — mutate it freely.
     *
     * @param  Collection<int, DebtAccount>  $debts
     * @param  array<string, mixed>  $params
     * @return Collection<int, DebtAccount>
     */
    abstract public function apply(Collection $debts, array $params, PlanContext $context): Collection;

    /**
     * One-time cost this action incurs, in dollars. Fees are reported
     * separately from interest so a plan's total cost can be honest about
     * money that never appears in a payment schedule.
     *
     * @param  Collection<int, DebtAccount>  $debts
     * @param  array<string, mixed>  $params
     */
    public function fee(Collection $debts, array $params): float
    {
        return 0.0;
    }

    /** One-line summary of a configured instance, for the plan card. */
    abstract public function summary(Collection $debts, array $params): string;

    /**
     * What actually happens when this action runs against *these* debts, where
     * that differs from what was typed — the excess of an over-large lump sum,
     * a transfer whose source an earlier action already emptied.
     *
     * Advisory and nothing else: the arithmetic still clamps and spills on its
     * own, and a notice never blocks a save. It exists because the plan card
     * used to render every action's summary against the *stored* balances, so
     * three $2,000 payments on a $2,000 card all read alike and the second and
     * third looked ignored. Ask it with the same collection summary() gets —
     * the one the preceding actions have already reshaped.
     *
     * @param  Collection<int, DebtAccount>  $debts
     * @param  array<string, mixed>  $params
     * @return list<string>
     */
    public function notices(Collection $debts, array $params, PlanContext $context): array
    {
        return [];
    }

    /**
     * How this action divides a payment between an old debt and a new one, or
     * null when it does not. Asked with the collection summary() gets.
     *
     * @param  Collection<int, DebtAccount>  $debts
     * @param  array<string, mixed>  $params
     */
    public function payments(Collection $debts, array $params, PlanContext $context): ?TransferPayments
    {
        return null;
    }

    /**
     * What the reader has to go and do *in the world* for this action to be
     * true, once the plan has been applied and the writes have landed.
     *
     * The seam is here rather than over DebtPlanApplier::preview()'s diff rows
     * because an action knows the *cause* and a diff row does not: a balance
     * that fell by $4,000 is a transfer or a lump sum depending on which action
     * moved it, and those are two different things to go and do. Emitting from
     * both sources is also how the same instruction appears twice.
     *
     * Ask it with the same collection summary() and notices() get — the one the
     * preceding actions have already reshaped — for the reason the action
     * narration rule gives. An instruction that reads against the *stored*
     * balances tells the reader to move money that an earlier action in the
     * same plan already moved.
     *
     * Defaulting to `[]` is what makes a new action kind, or a stored row whose
     * type this build does not know, produce no follow-up rather than a 500 —
     * the same degradation the class docblock describes for a missing target.
     * A kind with no real-world twin (there are several: every settings-only
     * change) simply never overrides it.
     *
     * @param  Collection<int, DebtAccount>  $debts
     * @param  array<string, mixed>  $params
     * @return list<EnactmentAction>
     */
    public function enactment(Collection $debts, array $params, PlanContext $context): array
    {
        return [];
    }

    /**
     * Derived debts carry negative ids so they can never collide with a stored
     * row's id in the schedule, and so a reader can tell at a glance that a
     * line in the payoff table is hypothetical.
     *
     * @param  Collection<int, DebtAccount>  $debts
     */
    protected function nextDerivedId(Collection $debts): int
    {
        return min(0, (int) $debts->min('id')) - 1;
    }
}
