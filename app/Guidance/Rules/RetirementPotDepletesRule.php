<?php

namespace App\Guidance\Rules;

use App\Enums\LifeStage;
use App\Guidance\Cadence;
use App\Guidance\GuidanceRule;
use App\Guidance\Nudge;
use App\Guidance\Severity;
use App\Models\RetirementAccount;
use App\Models\RetirementMilestone;
use App\Models\RetirementPlan;
use App\Models\User;
use App\Services\RetirementProjector;
use App\Support\UserClock;
use Illuminate\Support\Number;

/**
 * The money runs out before the plan does.
 *
 * The headline retirement rule, and the one that could not exist before this
 * build: until there was a drawdown model and a life-expectancy horizon, the
 * app compounded a pot forever and never asked whether anything was taken out
 * of it. A projection that reaches its target and then runs dry at 79 is the
 * single most consequential thing the planner can now say. It used to be
 * invisible from the health score, which read 100% in exactly that case
 * because the typed target was met; that is the defect the required-pot rule
 * closed, and this rule is what made it impossible to keep ignoring.
 *
 * The copy branches on life stage rather than the rule forking, the same weaker
 * mechanism App\Enums\LifeStage documents for the page itself. Someone with
 * decades left is being told about a lever they still hold; someone already
 * drawing is being told about arithmetic that is already running.
 *
 * It **stays a rule of its own** now that the health score reads the drawdown
 * too. The score says how far short the pot lands; this names the year the
 * money is gone and the age the reader will be, which is the fact that makes
 * anyone act. RetirementOutlook demotes a depleting plan out of on_track, so
 * the two can no longer contradict each other — they are the same finding at
 * two volumes.
 *
 * Warning, always — the two facts it needs (a depletion year, and that year
 * being inside the horizon) are both certain given the inputs. Annually,
 * because nothing anyone does moves this inside a month.
 */
class RetirementPotDepletesRule extends GuidanceRule
{
    public function __construct(private RetirementProjector $projector) {}

    public function key(): string
    {
        return 'retirement-pot-depletes';
    }

    public function label(): string
    {
        return 'Retirement savings run out early';
    }

    public function description(): string
    {
        return 'A retirement pot that empties before the age you are planning to.';
    }

    public function priority(): int
    {
        return 25;
    }

    public function cadence(): Cadence
    {
        return Cadence::Annually;
    }

    public function dormantReason(User $user): ?string
    {
        $plan = RetirementPlan::forUser()->first();

        if ($plan === null) {
            return 'once you set your retirement situation';
        }

        if (RetirementAccount::forUser()->doesntExist()) {
            return 'once you add a retirement account';
        }

        // Nothing coming out means nothing to run out of. This is the rule that
        // makes the spend figure worth asking for, so it waits for one rather
        // than assuming a number the user never gave.
        return $plan->retirement_spend_monthly === null
            ? 'once you say what retirement will cost you'
            : null;
    }

    public function evaluate(User $user): ?Nudge
    {
        $plan = RetirementPlan::forUser()->first();

        if ($plan === null || $plan->retirement_spend_monthly === null) {
            return null;
        }

        $accounts = RetirementAccount::forUser()->get();

        // One call, and the same one the Overview's badge and the chart's own
        // curve come through — so this rule cannot fire on a page that says the
        // money lasts, nor stay quiet on one that says it does not. It used to
        // build a whole second axis to reach the same figure.
        $outlook = $this->projector->outlook(
            $plan,
            $accounts,
            // Situational milestones only, since this reads the current course
            // and a strategy's proposals are not what the reader is on. Leaving
            // them out entirely would be the wrong answer rather than a partial
            // one: a pension starting at 67 is exactly the fact that decides
            // whether the pot runs dry, and this rule exists to say that.
            RetirementMilestone::forUser()->whereNull('strategy_id')->get(),
        );

        // Nothing saved yet is not a pot that empties; the page says that itself.
        if ($outlook->depletedIndex === null || ! $outlook->funded) {
            return null;
        }

        $year = UserClock::today()->year + $outlook->depletedIndex;
        $stage = $this->projector->lifeStage($plan);
        $age = $year - $plan->birth_date->year;

        return new Nudge(
            key: $this->key(),
            title: 'Your retirement savings run out in '.$year,
            // "in today's money" because that is what the column holds and what
            // the projector inflates from — see the spend rule. A figure named
            // without its unit is how a retirement-year number ended up on a
            // today's-dollars axis once already.
            body: 'Spending '.Number::currency((float) $plan->retirement_spend_monthly)
                ." a month in today's money, "
                .'the money is gone around age '.$age.' — and your plan runs to '
                .$plan->life_expectancy.'. '
                .match ($stage) {
                    LifeStage::Retired => 'Lowering what you draw is the lever that is still live; '
                        .'the spend slider shows exactly how many more years each reduction buys.',
                    LifeStage::Approaching => 'You are close enough that the balance on the day '
                        .'matters more than the years of contributions left, so this is mostly a '
                        .'question about what you plan to spend.',
                    LifeStage::Accumulating => 'You have years of contributions ahead, which is the '
                        .'cheapest time to fix this — the two sliders show what paying in more, or '
                        .'spending less, each does to that date.',
                },
            ctaLabel: 'See how long it lasts',
            ctaUrl: route('retirement.index'),
            severity: Severity::Warning,
            context: [
                'depleted_year' => $year,
                'age' => $age,
                'life_expectancy' => (int) $plan->life_expectancy,
                'stage' => $stage->value,
            ],
        );
    }
}
