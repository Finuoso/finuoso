<?php

namespace App\Guidance\Rules;

use App\Guidance\Cadence;
use App\Guidance\GuidanceRule;
use App\Guidance\Nudge;
use App\Models\DebtAccount;
use App\Models\RetirementAccount;
use App\Models\RetirementMilestone;
use App\Models\RetirementPlan;
use App\Models\User;
use App\Services\PaymentCapacityService;
use App\Services\RetirementProjector;
use Illuminate\Support\Number;

/**
 * There is unassigned income in the budget and the retirement projection is
 * short.
 *
 * This is the retirement leg the catalog's flagship cross-domain rules are
 * missing: §7.1 and §7.2 rank a spare dollar buffer → high-APR debt →
 * retirement gap → goals, and that middle-to-late term did not exist because
 * nothing outside the retirement page ever read the projector's shortfall.
 *
 * **It defers to high-APR debt, and that deference is the point of the rule.**
 * PaymentCapacity is a *budget-layer* answer: the same unallocated surplus is
 * visible to the debt advisor and to this page at once, and both could
 * truthfully report the same dollars. Two nudges each claiming them would be
 * the app talking over itself, and the ladder already says which wins — money
 * costing 15% a year beats money that might earn 7%, and nothing about a
 * decades-long horizon changes that arithmetic. So where such a debt exists
 * this stands down entirely and lets DebtBudgetSurplusRule and
 * HighAprVersusSavingsRule speak.
 *
 * The threshold matches HighAprVersusSavingsRule's deliberately. One number, in
 * two rules, meaning the same thing: if it ever moves it has to move in both,
 * and a comment in each is cheaper than a shared constant that would make one
 * rule depend on another.
 */
class RetirementContributionHeadroomRule extends GuidanceRule
{
    /** Kept in step with HighAprVersusSavingsRule::APR_THRESHOLD on purpose. */
    private const APR_THRESHOLD = 15.0;

    /** Below this the surplus is rounding rather than a decision. */
    private const MIN_SURPLUS = 50.0;

    public function __construct(
        private RetirementProjector $projector,
        private PaymentCapacityService $capacity,
    ) {}

    public function key(): string
    {
        return 'retirement-contribution-headroom';
    }

    public function label(): string
    {
        return 'Spare income while retirement is short';
    }

    public function description(): string
    {
        return 'Income your budget assigns to nothing, while the retirement projection falls short — and no expensive debt with a better claim on it.';
    }

    public function priority(): int
    {
        return 60;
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

        if (RetirementAccount::forUser()->doesntExist()) {
            return 'once you add a retirement account';
        }

        // The deference, expressed as dormancy rather than as a silent null:
        // the guidance page then says *why* this is not speaking, which is a
        // more useful answer than "all clear" for a rule that is standing aside
        // rather than satisfied.
        return DebtAccount::forUser()->open()->where('apr_pct', '>=', self::APR_THRESHOLD)->exists()
            ? 'once your debts above 15% APR are cleared — they have first claim on spare money'
            : null;
    }

    public function evaluate(User $user): ?Nudge
    {
        $plan = RetirementPlan::forUser()->first();

        if ($plan === null) {
            return null;
        }

        $accounts = RetirementAccount::forUser()->get();

        // The same situational milestones retirement-off-track reads, so the
        // two rules cannot quote different gaps for one plan.
        $projection = $this->projector->project(
            $plan,
            $accounts,
            null,
            RetirementMilestone::forUser()->whereNull('strategy_id')->get(),
        );
        $required = $projection['required_monthly_contribution'];

        if ($required === null) {
            return null;
        }

        $current = round((float) $accounts->sum('monthly_contribution'), 2);
        $gap = round($required - $current, 2);

        if ($gap <= 0) {
            return null;
        }

        // Built from the accounts rather than from $current, because the
        // capacity now nets a linked-but-unbudgeted contribution out of the
        // unallocated figure this rule quotes: money already going into a
        // retirement account is not also spare.
        $capacity = $this->capacity->forContributions($accounts);

        // Blind means no budget to read, not a surplus of zero — a rule that
        // cannot see the money must not claim it is there.
        if ($capacity->blind() || $capacity->unallocated === null) {
            return null;
        }

        $spare = round($capacity->unallocated, 2);

        if ($spare < self::MIN_SURPLUS) {
            return null;
        }

        $useful = min($spare, $gap);

        return new Nudge(
            key: $this->key(),
            title: Number::currency($spare).'/mo of your budget could go to retirement',
            body: 'Your '.$capacity->year.' budget leaves '.Number::currency($spare).' a month '
                .'going nowhere in particular, and your retirement is '.Number::currency($gap)
                .' a month short of its target. Moving '.Number::currency($useful).' of it into '
                .'your contributions '
                .($useful >= $gap ? 'closes the gap outright.' : 'covers most of the difference.')
                .' You have no debt above 15% with a better claim on it.',
            ctaLabel: 'See what it would buy',
            ctaUrl: route('retirement.index'),
            context: [
                'unallocated' => $spare,
                'gap' => $gap,
                'useful' => $useful,
            ],
        );
    }
}
