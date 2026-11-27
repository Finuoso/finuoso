<?php

namespace App\Explain\Explainers;

use App\Explain\ExplainContext;
use App\Explain\Explainer;
use App\Explain\Explanation;
use App\Explain\ExplanationKind;
use App\Explain\ExplanationRow;
use App\Models\RetirementAccount;
use App\Models\RetirementMilestone;
use App\Models\RetirementPlan;
use App\Models\RetirementStrategy;
use App\Services\RetirementAxis;
use App\Services\RetirementMonteCarlo;
use App\Services\RetirementProjector;
use App\Support\Glidepath;
use App\Support\MarketAssumptions;
use Illuminate\Support\Carbon;

/**
 * What the shaded fan on the retirement chart actually is.
 *
 * The one explainer on the page that carries **no formula**, and the only one
 * where that is a statement about the world rather than a stylistic choice: a
 * sampled percentile is not the output of an equation. Printing one beside it
 * would be a falsehood in the app's most credible-looking typeface.
 *
 * It re-asks RetirementMonteCarlo::run() with the same inputs the chart used
 * rather than taking the success rate from the browser. That is not a
 * recomputation in the sense the framework forbids: the run is seeded
 * deterministically and cached on a key built from those same inputs, so this
 * call lands on the very entry the fan was drawn from and cannot answer
 * differently. Trusting a client-supplied percentage would have been the
 * cheaper path and would let a crafted request put any number it liked into a
 * sentence the app appears to vouch for.
 *
 * The two things readers most reliably get wrong about a fan are what a
 * percentile band is not — the p10 line is not one bad future, it is the tenth
 * worst point of each year taken separately — and that the bands and the success
 * rate answer different questions. Both are said outright.
 */
class MonteCarloExplainer extends Explainer
{
    public function __construct(
        private RetirementProjector $projector,
        private RetirementAxis $axis,
        private RetirementMonteCarlo $monteCarlo,
    ) {}

    public function key(): string
    {
        return 'retirement.simulation';
    }

    public function title(): string
    {
        return 'How the simulation works';
    }

    public function kind(): ExplanationKind
    {
        return ExplanationKind::Method;
    }

    public function related(): array
    {
        return ['retirement.health', 'retirement.sustainable-spend', 'retirement.allocation'];
    }

    /**
     * The same three rules RetirementController@simulation validates, and they
     * must stay the same three: a modal that accepted a handle position the
     * chart would have rejected could describe a course that cannot be drawn.
     */
    public function rules(): array
    {
        return [
            'course' => ['required', 'string', 'max:64'],
            'monthly_contribution' => ['nullable', 'numeric', 'min:0', 'max:9999999999'],
            'retirement_spend_monthly' => ['required', 'numeric', 'min:0', 'max:9999999999'],
        ];
    }

    public function explain(ExplainContext $context): ?Explanation
    {
        $plan = RetirementPlan::forUser()->first();

        if ($plan === null) {
            return null;
        }

        $accounts = RetirementAccount::forUser()->orderBy('name')->get();
        $strategies = RetirementStrategy::forUser()->orderBy('name')->get();
        $milestones = RetirementMilestone::forUser()->orderBy('sort_order')->orderBy('id')->get();

        $today = Carbon::today();

        $course = $this->axis->course(
            (string) $context->string('course'),
            $plan,
            $accounts,
            $strategies,
            $milestones,
            $this->projector->monthsToRetirement($plan, $today),
            $this->projector->monthsToDeath($plan, $today),
            $today,
        );

        if ($course === null) {
            return null;
        }

        $contribution = $context->float('monthly_contribution')
            ?? round((float) $accounts->sum('monthly_contribution'), 2);
        $spendMonthly = $context->float('retirement_spend_monthly') ?? 0.0;

        $outcome = $this->monteCarlo->run($course, $accounts, $contribution, round($spendMonthly * 12, 2), $today->year);

        $successPct = (int) round($outcome->successRate * 100);

        $rows = [
            new ExplanationRow(
                label: 'Futures we tried',
                value: number_format($outcome->trials),
                note: 'The same plan, lived through '.number_format($outcome->trials).' different runs of market luck.',
            ),
            new ExplanationRow(
                label: 'What we varied',
                value: $this->percent($course->volatility).' either way, most years',
                note: $course->mix === null
                    ? 'Taken from the return this course assumes, since it does not say how it is invested.'
                    : 'Taken from how this course is invested: '.$course->mix->shorthand().'.',
            ),
            new ExplanationRow(
                label: 'And after you retire',
                value: $this->percent($course->drawdownVolatility).' either way',
                note: $course->drawdownMix === null
                    ? 'A safer mix after retiring earns less and bounces less.'
                    : 'From the mix this course holds in retirement: '.$course->drawdownMix->shorthand().'.',
            ),
            new ExplanationRow(
                label: 'What stayed fixed',
                value: $this->money($contribution).' a month in, '.$this->money($spendMonthly).' a month out',
                note: 'Where the two sliders were standing when you pressed Run.',
            ),
        ];

        if ($outcome->medianDepletionYear !== null) {
            $rows[] = new ExplanationRow(
                label: 'The middle future ran out in',
                value: (string) $outcome->medianDepletionYear,
            );
        }

        return new Explanation(
            key: $this->key(),
            kind: $this->kind(),
            title: $this->title(),
            answerLabel: 'Futures where the money lasted',
            answer: $successPct.'%',
            answerAmount: (float) $successPct,
            summary: 'Markets do not deliver the same return every year, so we played your plan out '
                .number_format($outcome->trials).' times over, each with a different run of good and bad years. '
                .'In '.$successPct.' out of every 100, the money reached age '.$plan->life_expectancy.'.',
            rows: $rows,
            movesThis: 'A higher success rate comes from saving more, spending less, or holding a steadier mix of investments.',
            caveats: [
                'The shaded band is not one possible future. Each year shows the range the middle 80% of runs landed in, so no single line through it is a life anyone lived.',
                'Good and bad years are drawn independently, so a long slump is less likely here than history suggests.',
                'How much markets bounce is held steady before retirement and again after it, so a milestone that changes your return does not change the spread around it.',
            ],
            sources: array_values(array_filter([MarketAssumptions::source(), Glidepath::source()])),
            asOf: MarketAssumptions::asOf(),
            inputs: [
                'course' => $course->key,
                'monthly_contribution' => $contribution,
                'retirement_spend_monthly' => round($spendMonthly, 2),
            ],
        );
    }
}
