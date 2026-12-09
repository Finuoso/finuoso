<?php

namespace App\Guidance\Rules;

use App\Guidance\Arrival;
use App\Guidance\Cadence;
use App\Guidance\GuidanceRule;
use App\Guidance\Nudge;
use App\Models\SavingsGoal;
use App\Models\User;
use Illuminate\Support\Number;

/**
 * A dated savings goal that is fully funded and still open.
 *
 * Catalog item 5.3, and the one entry in §5 the catalog calls a celebration:
 * "the contribution that was funding it is now free". It is also the rule the
 * catalog said could not be built — *"Needs `done` state to retire it, since the
 * condition stays true forever"* — and that is no longer true, which is worth
 * recording because it settles an open question elsewhere.
 *
 * ## Why this does not reach `done`, after all
 *
 * App\Guidance\Rules\EnactmentStaleRule's docblock notes that UserNudge's `done`
 * answer is fully built, routed and tested and that nothing in the app has ever
 * sent it, and nominates *this* rule as the one that finally would. The close-out
 * feature makes that unnecessary, which is the better outcome: finishing the goal
 * sets savings_goals.closed_at, open() stops matching it, evaluate() returns null
 * and the rule goes quiet on its own. That is precisely what GuidanceRule's own
 * docblock says the ordinary path is, and `done` is for a rule "whose completion
 * cannot be read back out of the data". This one's completion now can be.
 *
 * So `done` stays unreached, and the catalog's note against 5.3 is struck rather
 * than honoured. The general lesson is the one that feature already learned at a
 * different grain: the answer to "the condition stays true for ever" is usually a
 * missing verb in the domain, not a missing state in the registry.
 *
 * ## Why dated only
 *
 * Disjointness, by construction, the same way RevisitSavingsGoalRule and
 * GoalTargetDriftedRule are kept apart. That rule owns *ongoing* goals — it fires
 * on a fully funded one too, and leads with exactly that — so overlapping here
 * would put two nudges on one goal, which is the volume problem
 * the volume rule in docs/guidance-framework.md warns about. An ongoing goal also has no moment:
 * it is a balance somebody keeps, and "you are done" is not something the app can
 * say about an emergency fund.
 */
class GoalReachedRule extends GuidanceRule
{
    public function key(): string
    {
        return 'goal-reached';
    }

    public function label(): string
    {
        return 'A savings goal has been reached';
    }

    public function description(): string
    {
        return 'Goals with a target date that are fully funded and not yet finished.';
    }

    /**
     * Below the housekeeping band and above nothing much. It is good news and it
     * frees money, so it should not be buried under the annual "is this figure
     * still right?" rules — but it is also never urgent, and a plan contradiction
     * or a deadline must always outrank it.
     */
    public function priority(): int
    {
        return 58;
    }

    /**
     * Monthly rather than Annually: the freed contribution is worth re-asking
     * about while it is still loose, and unlike the hygiene rules this one stops
     * on its own the moment the reader acts, so a shorter cadence cannot nag.
     */
    public function cadence(): Cadence
    {
        return Cadence::Monthly;
    }

    public function dormantReason(User $user): ?string
    {
        return $this->candidates()->doesntExist()
            ? 'once you have a savings goal with a target date'
            : null;
    }

    public function evaluate(User $user): ?Nudge
    {
        // isFullyFunded() is cents-exact and lives on the model, so this cannot
        // be a where() — a goal saved to exactly its target lands a hair under
        // in SQL, which is the rounding bug the status rule already records.
        // The set is small and already scoped to dated, open goals.
        $reached = $this->candidates()->with('accounts')->ordered()->get()
            ->filter(fn (SavingsGoal $goal) => $goal->isFullyFunded());

        if ($reached->isEmpty()) {
            return null;
        }

        $count = $reached->count();

        if ($count > 1) {
            return new Nudge(
                key: $this->key(),
                title: "{$count} savings goals are fully funded",
                body: "{$count} of your goals have hit their target and are still open. Finishing one "
                    .'records what the money went to and frees whatever was funding it.',
                ctaLabel: 'Finish them',
                ctaUrl: Arrival::url(route('savings-goals.index'), $this->key()),
                context: $this->context($reached->pluck('id')->all()),
            );
        }

        $goal = $reached->first();

        return new Nudge(
            key: $this->key(),
            title: "{$goal->name} is fully funded",
            body: sprintf(
                'You have %s against a %s target%s. Finishing it records what the money went to — '
                .'including paying off a debt with it — and stops Finuoso counting it as savings you '
                .'are still building.',
                Number::currency($goal->currentAmount()),
                Number::currency((float) $goal->target_amount),
                // Only said where it is true, and it is the sharper half of the
                // news: hitting a target early is a different fact from hitting
                // it on time, and the reader already knows which one they did.
                $goal->target_date->isFuture() ? ', ahead of its date' : '',
            ),
            ctaLabel: "Finish {$goal->name}",
            ctaUrl: Arrival::url(route('savings-goals.index'), $this->key(), $goal->id, 'finish'),
            context: $this->context([$goal->id]),
        );
    }

    /** @param  list<int>  $goalIds */
    private function context(array $goalIds): array
    {
        return ['goal_ids' => $goalIds];
    }

    /**
     * Dated, open goals. Shared by the gate and the evaluation so the two can
     * never disagree about which goals this rule owns — RevisitSavingsGoalRule's
     * own arrangement, and the reason its split exists.
     */
    private function candidates()
    {
        return SavingsGoal::forUser()->open()->whereNotNull('target_date');
    }
}
