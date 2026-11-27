<?php

namespace App\Guidance\Rules;

use App\Guidance\Cadence;
use App\Guidance\GuidanceRule;
use App\Guidance\Nudge;
use App\Guidance\Severity;
use App\Models\EnactmentItem;
use App\Models\User;

/**
 * A plan was applied and the things only the user could do are still not done.
 *
 * The sibling of DebtPlanUnappliedRule and RetirementStrategyUnappliedRule, and
 * more urgent than either: those two watch an opportunity going unused, while
 * this one watches records that are **already wrong**. Applying writes 4.9%
 * onto a card the issuer may still be charging 22.9% on, and every projection
 * downstream treats that as fact until somebody makes the call.
 *
 * **One rule for both features**, unlike the unapplied pair. The items already
 * live in one table and read as one list to the user, so splitting it would be
 * two nudges saying the same sentence — and would grow the debt family by one
 * more while per-family suppression is still unbuilt (see the registry's own
 * comment about exactly that).
 *
 * ## Why this rule offers no `done`
 *
 * The `done` answer is fully built, routed and tested, and **nothing in the app
 * has ever sent it**. This rule looks like the place to finally reach it and is
 * not, for a reason worth writing down before someone "fixes" the missing
 * button:
 *
 * - Making `done` *also tick the items* would have PUT /guidance/{key} mutate
 *   domain data, against the framework's foundation — the behavior is code,
 *   and only the user's answer is data.
 * - Making it a nicer-worded dismiss is all it mechanically is today, since
 *   GuidanceEvaluator treats STATE_DONE and STATE_DISMISSED identically. The
 *   Suggestions page would then print "Marked done" over a list of items that
 *   are demonstrably not done — precisely the confident wrong answer this whole
 *   feature exists to remove.
 *
 * So: dismiss and snooze only. When the last item is ticked, dormantReason()
 * returns non-null and the rule goes quiet on its own — which is the condition
 * GuidanceRule's own docblock says `done` is **not** for ("a rule whose
 * completion cannot be read back out of the data is what the `done` state is
 * for"). The per-item tick is the completion the framework wanted, at a grain
 * the registry could not express. The rule that would genuinely reach `done` is
 * one with no data behind it at all — catalog §5.3 `goal-reached` names it.
 *
 * One consequence of that dormancy: it outranks a stored answer, so when the
 * list empties this reports Waiting with its user_nudges row untouched, and a
 * dismissal made about last month's batch still stands when the next apply
 * wakes it. That is the framework's stated behavior and is right here — the
 * user said "stop telling me about this kind of thing" — but it reads like a
 * bug if you meet it without warning.
 */
class EnactmentStaleRule extends GuidanceRule
{
    public function key(): string
    {
        return 'enactment-stale';
    }

    public function label(): string
    {
        return 'Changes you have not made yet';
    }

    public function description(): string
    {
        return 'Steps to take outside Finuoso from a plan you applied, still not ticked off.';
    }

    /**
     * Ahead of debt-plan-unapplied's 65: that one is an opportunity missed,
     * this one is a set of figures already resting on something untrue.
     */
    public function priority(): int
    {
        return 60;
    }

    public function cadence(): Cadence
    {
        return Cadence::Monthly;
    }

    /**
     * One exists() — the cheap pre-gate the framework asks for, with the dated
     * read left to evaluate().
     */
    public function dormantReason(User $user): ?string
    {
        return EnactmentItem::forUser()->open()->doesntExist()
            ? 'once you apply a plan that needs something doing outside Finuoso'
            : null;
    }

    public function evaluate(User $user): ?Nudge
    {
        $oldest = EnactmentItem::forUser()->open()->orderBy('applied_at')->first();

        if ($oldest === null) {
            return null;
        }

        // Freshly applied is not stale. Somebody who applied a plan this
        // morning is most likely on the phone about it, and a nudge saying so
        // would be the app talking over them.
        $staleAfter = (int) config('finuoso.enactment.stale_after_days', 7);

        if ($oldest->applied_at->greaterThan(now()->subDays($staleAfter))) {
            return null;
        }

        $open = EnactmentItem::forUser()->open()->count();

        return new Nudge(
            key: $this->key(),
            title: sprintf(
                '“%s” is in your records, but %s still not done',
                $oldest->source_label,
                $open === 1 ? 'one of its changes is' : $open.' of its changes are',
            ),
            body: 'Applying it changed what Finuoso holds, not what your bank or your payroll '
                .'holds. Until these are arranged, the figures on your plan are running ahead of '
                .'what has actually happened.',
            ctaLabel: 'See what is left',
            ctaUrl: route('enactment.index'),
            severity: Severity::Warning,
            context: [
                'open' => $open,
                'oldest_applied_at' => $oldest->applied_at->toDateString(),
                'source' => $oldest->source_label,
            ],
        );
    }
}
