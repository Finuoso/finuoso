<?php

namespace App\Guidance\Rules;

use App\Guidance\Cadence;
use App\Guidance\GuidanceRule;
use App\Guidance\Nudge;
use App\Guidance\Severity;
use App\Models\SavingsGoal;
use App\Models\User;
use App\Services\GoalTargetEstimator;
use App\Support\GoalTargetNotice;

/**
 * A derived savings target no longer matches what its own recipe produces.
 *
 * The hygiene half of derived targets, and the thing that closes their loop —
 * the shape DebtChargesDriftedRule already has for the charge forecast. Nothing
 * recomputes a stored target on its own, because re-basing has to be an act the
 * user takes (see the derived-target rule in docs/savings-goal-rules.md), so
 * something has to notice when the world has moved away from it. This is that
 * something.
 *
 * It compares against the **derivation's** own amount rather than
 * `savings_goals.target_amount`. Those two are allowed to differ: a reader who
 * rounded a suggested $18,402 up to $19,000 has not made their goal stale, and
 * comparing against the stored target would nag them about their own rounding
 * forever. Drift here means the world moved, which is the only thing worth a
 * nudge.
 *
 * Disjoint from RevisitSavingsGoalRule by construction: that rule now skips
 * goals carrying a source, because "is this number still right?" is exactly what
 * this one answers, with an actual figure instead of a prompt to go and look.
 * Two rules asking the same question of one goal is the volume problem
 * the volume rule in docs/guidance-framework.md warns about, and here it was avoidable.
 */
class GoalTargetDriftedRule extends GuidanceRule
{
    public function __construct(private GoalTargetEstimator $estimator) {}

    public function key(): string
    {
        return 'goal-target-drifted';
    }

    public function label(): string
    {
        return 'Savings target out of step with your figures';
    }

    public function helpKey(): ?string
    {
        return 'savings-goals';
    }

    public function description(): string
    {
        return 'Whether a goal worked out from your own spending or budget still matches them.';
    }

    public function priority(): int
    {
        return 60;
    }

    public function cadence(): Cadence
    {
        return Cadence::Annually;
    }

    /**
     * Cheap pre-gate, per the convention: one exists() answers "has this user
     * any derived goal at all" before anything runs a recipe. It reads the
     * column rather than the JSON blob, which is the reason target_source is a
     * column at all.
     */
    public function dormantReason(User $user): ?string
    {
        return SavingsGoal::forUser()->open()->whereNotNull('target_source')->doesntExist()
            ? 'once a goal has the app work out its target'
            : null;
    }

    public function evaluate(User $user): ?Nudge
    {
        foreach (SavingsGoal::forUser()->open()->whereNotNull('target_source')->with('accounts')->ordered()->get() as $goal) {
            // A fully funded *dated* goal belongs to GoalReachedRule, and this
            // one steps aside rather than adding a second nudge to it — the
            // disjointness this rule and RevisitSavingsGoalRule already keep,
            // extended to the third member of the family. Re-basing the target
            // of a goal the reader has finished saving for is a recommendation
            // with nothing behind it: the question has stopped being "is this
            // number right" and become "what did you do with the money", which
            // is the other rule's.
            //
            // **Dated, and the qualifier is load-bearing.** A fully funded
            // *ongoing* goal must keep drifting here, because nothing else would
            // pick it up: GoalReachedRule is dated-only (an emergency fund has no
            // moment at which the app can say "you are done"), and
            // RevisitSavingsGoalRule skips every goal carrying a target_source.
            // Skipping it here would leave a whole class of goal watched by
            // nobody — and RevisitSavingsGoalRule's own docblock says being past
            // a target you set two years ago is "if anything the stronger case"
            // for asking whether the number is still right.
            //
            // In memory rather than in the query, because isFullyFunded() is
            // cents-exact for a reason the status rule records: a goal saved to
            // exactly its target lands a hair under in SQL.
            if (! $goal->isOngoing() && $goal->isFullyFunded()) {
                continue;
            }

            $drift = $this->estimator->drift($goal);

            if ($drift === null || ! GoalTargetEstimator::meaningful($drift)) {
                continue;
            }

            $notice = GoalTargetNotice::forDrift($goal->name, $drift);

            return new Nudge(
                key: $this->key(),
                title: $notice->title,
                body: $notice->text,
                ctaLabel: 'Review '.$goal->name,
                ctaUrl: route('savings-goals.index'),
                severity: $drift['delta'] > 0 ? Severity::Warning : Severity::Info,
                context: [
                    'goal' => $goal->name,
                    'was' => $drift['was'],
                    'now' => $drift['now'],
                ],
            );
        }

        return null;
    }
}
