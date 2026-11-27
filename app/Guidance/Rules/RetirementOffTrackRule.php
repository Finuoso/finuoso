<?php

namespace App\Guidance\Rules;

use App\Guidance\Cadence;
use App\Guidance\GuidanceRule;
use App\Guidance\Nudge;
use App\Guidance\Severity;
use App\Models\RetirementAccount;
use App\Models\RetirementMilestone;
use App\Models\RetirementPlan;
use App\Models\User;
use App\Services\RetirementProjector;
use Illuminate\Support\Number;

/**
 * The projection lands short of what the drawdown needs.
 *
 * **One rule for both severities, not two keys.** The catalog lists off_track
 * and at_risk separately and then says to fold them together, and it is right:
 * the registry does not need two keys for one question, and a user who dismisses
 * "you are off track" has answered the at-risk version too. The status only
 * picks the wording and the severity.
 *
 * The nudge quotes a **dollars-per-month gap**, not the health score. A score of
 * 62% is a fact about a formula; "another $340 a month" is the only form of this
 * anyone can act on, and it is what the projector already computes.
 *
 * What it is short *of* is the pot the money needs to reach life expectancy —
 * not a target amount the user typed. That distinction is the whole of the
 * required-pot rule: a figure someone invented can be hit while the pot still
 * runs dry, and a nudge that congratulated them for hitting it would be the
 * loudest possible version of that defect.
 *
 * Annually, because this is a slow fact — a monthly reminder that retirement is
 * underfunded is nagging, and nothing the user can do changes the answer inside
 * a month.
 */
class RetirementOffTrackRule extends GuidanceRule
{
    /** Below this the gap is noise against a decades-long projection. */
    private const MIN_GAP = 10.0;

    public function __construct(private RetirementProjector $projector) {}

    public function key(): string
    {
        return 'retirement-off-track';
    }

    public function label(): string
    {
        return 'Retirement projection short of what it needs';
    }

    public function description(): string
    {
        return 'A projected retirement balance that falls short of what the drawdown needs, and what it would take to close the gap.';
    }

    public function priority(): int
    {
        return 35;
    }

    public function cadence(): Cadence
    {
        return Cadence::Annually;
    }

    public function dormantReason(User $user): ?string
    {
        if (RetirementPlan::forUser()->doesntExist()) {
            return 'once you set your retirement situation';
        }

        return RetirementAccount::forUser()->doesntExist()
            ? 'once you add a retirement account'
            : null;
    }

    public function evaluate(User $user): ?Nudge
    {
        $plan = RetirementPlan::forUser()->first();

        if ($plan === null) {
            return null;
        }

        $accounts = RetirementAccount::forUser()->get();

        // Situational milestones only: this reads the current course, and a
        // strategy's proposals are not what the reader is on. Leaving them out
        // would be the wrong answer rather than a partial one — a pension
        // starting at 67 is exactly the fact that decides whether there is a
        // gap at all.
        $projection = $this->projector->project(
            $plan,
            $accounts,
            null,
            RetirementMilestone::forUser()->whereNull('strategy_id')->get(),
        );

        if (! in_array($projection['status'], ['off_track', 'at_risk'], true)) {
            return null;
        }

        $required = $projection['required_monthly_contribution'];

        // Null once the retirement date has passed — there are no contributing
        // months left to spread a shortfall over. RetirementAgeReachedRule owns
        // that case and says something useful about it; this one stands down
        // rather than reporting a gap it cannot quantify.
        if ($required === null || $projection['required_pot'] === null) {
            return null;
        }

        $current = round((float) $accounts->sum('monthly_contribution'), 2);
        $gap = round($required - $current, 2);

        if ($gap < self::MIN_GAP) {
            return null;
        }

        $offTrack = $projection['status'] === 'off_track';

        return new Nudge(
            key: $this->key(),
            title: $offTrack
                ? 'Your retirement is '.Number::currency($gap).'/mo short'
                : 'Your retirement is close, but '.Number::currency($gap).'/mo short',
            body: 'At '.Number::currency($current).' a month you are projected to reach '
                .Number::currency($projection['projected_total']).' by '
                .$projection['retirement_year'].', against the '
                .Number::currency($projection['required_pot'])
                .' it takes to keep paying you to '.$plan->life_expectancy.'. Contributing '
                .Number::currency($required).' a month closes it'
                .($offTrack
                    ? ' — and the earlier that starts, the less of it compounding has to make up.'
                    : '. You are within reach, so a modest increase now is likely enough.'),
            ctaLabel: 'See what more would buy',
            ctaUrl: route('retirement.index'),
            severity: $offTrack ? Severity::Warning : Severity::Info,
            context: [
                'status' => $projection['status'],
                'gap' => $gap,
                'required' => round($required, 2),
                'current' => $current,
            ],
        );
    }
}
