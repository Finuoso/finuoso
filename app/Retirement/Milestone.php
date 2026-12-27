<?php

namespace App\Retirement;

use App\Models\RetirementAccount;
use Illuminate\Support\Collection;

/**
 * One kind of change a retirement plan can make to itself along the way.
 *
 * A subclass says what it is called, what it needs, and how it turns one of
 * ProjectionState's knobs. It never touches the database and never sees a
 * request: the projector hands it the running state and its own stored params,
 * so a milestone is a pure function of those two and is unit-testable alone.
 *
 * **This is the timed model App\DebtPlanning deferred.** Every DebtPlanAction
 * applies at month 0 — its own docblock records that timed events "want an
 * $events parameter and are deliberately not here yet". A retirement trajectory
 * is nothing *but* timing, so the two registries are siblings rather than one
 * shared base class: the shape is copied deliberately (a stable key, JSON
 * params, append-only TYPES, quiet degradation) and none of the code is.
 *
 * **Every operation must be affine.** The chart's two live sliders rest on
 * `balance(t) = a[t] + C*b[t] - W*d[t]` being exact, so a handler may scale,
 * move a fraction, add a constant or set a rate, and may not clamp, take a
 * min/max of two state values, or branch on a balance. See the affine-basis
 * rule in docs/retirement-rules.md, and RetirementDrawdownTest, which fails
 * loudly rather than letting the chart go quietly wrong.
 *
 * A missing target degrades rather than throwing, the rule the insurance
 * projector's morph-lite links follow: a milestone naming an account the user
 * has since deleted is a milestone that does nothing, not a 500.
 */
abstract class Milestone
{
    /** Stable key stored in retirement_milestones.type. Never change one in place. */
    abstract public function key(): string;

    abstract public function label(): string;

    /** What this milestone is for, shown under the picker. */
    abstract public function description(): string;

    /**
     * Validation for this milestone's params, keyed without the `params.` prefix.
     *
     * @return array<string, mixed>
     */
    abstract public function rules(): array;

    /**
     * Messages for this milestone's own rules, keyed without the `params.` prefix.
     *
     * An unmatched key goes to the summary alert atop the modal (the modal form
     * rule in docs/frontend-rules.md), and that summary should read like English.
     *
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [];
    }

    /**
     * Turn the knob. $state is the running trajectory — mutate it freely.
     *
     * @param  array<string, mixed>  $params
     */
    abstract public function apply(ProjectionState $state, array $params, MilestoneContext $context): void;

    /**
     * One-line summary of a configured instance, for the card.
     *
     * It describes only the *what*; the when-clause is rendered from the
     * milestone row's own anchor and offset, which the handler never sees.
     *
     * Note what this signature does **not** take: a running state. A debt
     * action's summary has to be narrated against balances the preceding
     * actions already moved, because three $2,000 lump sums on a $2,000 card
     * all read alike otherwise. A milestone states percentages and rates, which
     * mean the same thing wherever they land, so the stored accounts are enough
     * and there is no narrate() walk here to keep in step.
     *
     * @param  Collection<int, RetirementAccount>  $accounts
     * @param  array<string, mixed>  $params
     */
    abstract public function summary(Collection $accounts, array $params): string;

    /**
     * What actually happens when this milestone fires, where that differs from
     * what was typed — a shift that lands after the accounts have merged, a
     * stream that starts before there is anything to draw down.
     *
     * Advisory and nothing else: the arithmetic degrades on its own and a
     * notice never blocks a save, the footing account-number-hint.js stands on.
     *
     * @param  Collection<int, RetirementAccount>  $accounts
     * @param  array<string, mixed>  $params
     * @return list<string>
     */
    public function notices(Collection $accounts, array $params, MilestoneContext $context): array
    {
        return [];
    }

    /**
     * A question an older row leaves open because its form never asked it, with
     * the params each answer would store, or null when there is none. The list
     * draws one button per answer, so a figure is only ever moved by the reader.
     *
     * @return array{question: string, choices: list<array{label: string, params: array<string, mixed>}>}|null
     */
    public function unsettled(array $params): ?array
    {
        return null;
    }

    /** A percentage rendered without trailing zeros — "6.5", not "6.5000". */
    protected function pct(mixed $value): string
    {
        return rtrim(rtrim(number_format((float) $value, 2), '0'), '.');
    }

    /**
     * The name of the account this id refers to, or null if it no longer exists.
     *
     * @param  Collection<int, RetirementAccount>  $accounts
     */
    protected function accountName(Collection $accounts, mixed $id): ?string
    {
        if ($id === null) {
            return null;
        }

        $account = $accounts->firstWhere('id', (int) $id);

        return $account === null ? null : (string) $account->name;
    }
}
