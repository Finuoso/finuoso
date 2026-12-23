<?php

namespace App\Explain\Explainers;

use App\Explain\Explainer;
use App\Models\RetirementAccount;
use App\Models\RetirementMilestone;
use App\Models\RetirementPlan;
use App\Services\RetirementProjector;
use App\Support\RetirementOutlook;
use App\Support\UserClock;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Shared footing for the three explainers that read the Overview's Outlook card.
 *
 * All three describe the course **as stored**, never wherever the sliders happen
 * to be standing, and that is not a simplification — it is what the card itself
 * does. `retirement/index.blade.php` says so in as many words above the figures
 * these explain. So none of them takes a handle position, and an explanation
 * opened mid-drag still matches the number the reader clicked beside.
 *
 * The outlook is fetched through RetirementProjector::outlook(), which the page,
 * the dashboard widget and four guidance rules also come through — the single
 * place the app asks whether the money lasts. Passing **situational milestones
 * only** mirrors BuildsRetirementContext exactly: a strategy's milestones are
 * that strategy's proposals, not facts about the course being described.
 */
abstract class RetirementExplainer extends Explainer
{
    public function __construct(protected RetirementProjector $projector) {}

    /**
     * The stored course, or null when there is nothing to explain.
     *
     * Null is the ordinary answer for a user who has never opened the retirement
     * page — the category-onboarding rule's first-run experience reaches here
     * too — and for one who has never said what retirement costs, since every
     * figure these explainers describe is null in that state.
     *
     * @return array{plan: RetirementPlan, outlook: RetirementOutlook, today: Carbon, accounts: Collection<int, RetirementAccount>, milestones: Collection<int, RetirementMilestone>}|null
     */
    protected function situation(): ?array
    {
        $plan = RetirementPlan::forUser()->first();

        if ($plan === null) {
            return null;
        }

        $accounts = RetirementAccount::forUser()->orderBy('name')->get();

        $milestones = RetirementMilestone::forUser()
            ->whereNull('strategy_id')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get();

        $today = UserClock::today();

        return [
            'plan' => $plan,
            'outlook' => $this->projector->outlook($plan, $accounts, $milestones, $today),
            'today' => $today,
            // Both handed back rather than re-fetched by the one explainer that
            // needs them: ProjectedPotExplainer has to name what rides inside
            // the outlook's savedGrowth term, and a second query for the same
            // rows is a second chance for the two to disagree about which ones
            // the outlook was built from.
            'accounts' => $accounts,
            'milestones' => $milestones,
        ];
    }

    /** How many years the pot has to carry, retirement to life expectancy. */
    protected function drawdownYears(RetirementPlan $plan): int
    {
        return max(0, (int) $plan->life_expectancy - (int) $plan->target_retirement_age);
    }
}
