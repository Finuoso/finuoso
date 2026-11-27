<?php

namespace App\Explain\Explainers;

use App\Enums\AssetClass;
use App\Explain\ExplainContext;
use App\Explain\Explainer;
use App\Explain\Explanation;
use App\Explain\ExplanationFormula;
use App\Explain\ExplanationKind;
use App\Explain\ExplanationRow;
use App\Models\RetirementAccount;
use App\Services\RetirementProjector;
use App\Support\MarketAssumptions;
use App\Support\PortfolioAllocation;

/**
 * Why a stocks/bonds/cash mix is expected to earn what it earns, and bounce as
 * little as it does.
 *
 * The one figure in the retirement engine that is genuinely a formula rather
 * than a walk: `MarketAssumptions::returnFor()` is a weighted mean, but
 * `volatilityFor()` carries a cross term — diversifying lowers the bounce by
 * more than a weighted average of the parts would suggest, and nothing on
 * screen ever says why. This explainer narrates that one class's two methods,
 * read for the mix that produced the σ the reader is looking at.
 *
 * The volatility formula does not fit the two-term line as written — it sums
 * three squared terms plus a cross term — so it is collapsed the same way
 * RequiredPotExplainer collapses a closed form: **what the mix would bounce if
 * nothing diversified away** (a plain weighted average of the three
 * volatilities) minus **what being spread across uncorrelated pieces actually
 * saves you**. Both terms are precomputed here rather than left for the reader
 * to expand, for the same reason the required-pot line pre-divides.
 *
 * **The mix it describes is `RetirementProjector::blendedAllocation()`, which
 * is the same seam the current course's σ is read from**, and that is the
 * correction this class shipped without. It first took "the first account that
 * states a mix", which is a different answer from the portfolio's in two ways
 * that both matter: it describes one account rather than the balance-weighted
 * whole, and it answers at all when only *some* accounts state a mix — where
 * the engine deliberately falls back to the return curve and uses no mix. The
 * link into this dialog hangs off MonteCarloExplainer's footer, directly under
 * a row reading "taken from how this course is invested: 70/25/5", so a dialog
 * describing some other mix is the narration rule failing across two modals
 * rather than inside one.
 *
 * It describes the **accounts as they stand**, never a strategy's proposed
 * mix, and the copy says so — a strategy course's σ comes from
 * `RetirementStrategy::volatility()` and explaining that one needs the course
 * as an input, which is recorded as a follow-up in docs/explain-rules.md.
 */
class AllocationExplainer extends Explainer
{
    public function __construct(private RetirementProjector $projector) {}

    public function key(): string
    {
        return 'retirement.allocation';
    }

    public function title(): string
    {
        return 'How this mix is expected to behave';
    }

    public function kind(): ExplanationKind
    {
        return ExplanationKind::Method;
    }

    public function rules(): array
    {
        return [
            'account' => ['nullable', 'integer'],
        ];
    }

    public function explain(ExplainContext $context): ?Explanation
    {
        $mix = $this->resolveMix($context->int('account'));

        if ($mix === null) {
            return null;
        }

        $return = MarketAssumptions::returnFor($mix);
        $volatility = MarketAssumptions::volatilityFor($mix);

        // The weighted average of the three classes' own bounce — what this
        // mix would show if the pieces moved in lockstep. Never lower than the
        // real figure, since correlation below 1 can only narrow the range.
        $undiversified = 0.0;
        $rows = [];

        foreach (AssetClass::cases() as $class) {
            $share = $mix->weight($class);

            if ($share <= 0) {
                continue;
            }

            $undiversified += $mix->share($class) * $class->volatility();

            $rows[] = new ExplanationRow(
                label: $class->label().' — '.$this->percent($share).' of the mix',
                value: $this->percent($class->expectedReturn()).' expected, '
                    .$this->percent($class->volatility()).' of bounce on its own',
            );
        }

        $undiversified = round($undiversified, 2);
        $benefit = round($undiversified - $volatility, 2);

        return new Explanation(
            key: $this->key(),
            kind: $this->kind(),
            title: $this->title(),
            answerLabel: 'Expected bounce, a year',
            answer: $this->percent($volatility),
            answerAmount: $volatility,
            summary: 'This is your accounts as they stand, taken together and weighted by how much sits in each. '
                .'Each asset class has its own expected return and its own bounce, '
                .'stated here as long-run assumptions rather than measured this year. '
                .'Blending them is a weighted average for the return, but not for the bounce: '
                .'stocks and bonds do not move in lockstep, so a mix of the two bounces less '
                .'than either piece\'s own share would suggest.',
            rows: $rows,
            ruleLine: 'Blended return: '.$this->percent($return).' — a straight weighted average of what each piece earns.',
            movesThis: 'Shifting toward stocks raises both the expected return and the bounce; shifting toward bonds or cash lowers both.',
            formula: $benefit > 0 ? new ExplanationFormula(
                symbolic: 'Expected bounce  =  If the pieces moved together  −  What being spread across them saves you',
                substituted: $this->percent($volatility).'  =  '.$this->percent($undiversified)
                    .'  −  '.$this->percent($benefit),
            ) : null,
            caveats: [
                'These are long-run assumptions the app states as its own, not a live market read.',
                'Stocks and bonds are assumed to bounce together a little (a mild positive correlation); cash is assumed independent of both.',
            ],
            sources: [MarketAssumptions::source()],
            asOf: MarketAssumptions::asOf(),
            inputs: array_filter(['account' => $context->int('account')], fn ($v) => $v !== null),
        );
    }

    /**
     * The mix to narrate: the account asked for, or — with none given — the
     * whole portfolio as one balance-weighted mix.
     *
     * The fallback is `blendedAllocation()` rather than anything of this
     * class's own, because that is the method `RetirementAxis::courses()` reads
     * the current course's σ from. Its null is load-bearing and is passed
     * straight through: it answers null unless *every* account states a mix,
     * which is exactly when the engine stops using a mix at all and reads σ off
     * the return curve instead. Answering here in that state would put a
     * confident mix-derived figure in front of a reader whose chart was drawn
     * from something else.
     */
    private function resolveMix(?int $accountId): ?PortfolioAllocation
    {
        if ($accountId !== null) {
            return RetirementAccount::forUser()->whereKey($accountId)->first()?->mix;
        }

        return $this->projector->blendedAllocation(RetirementAccount::forUser()->get());
    }
}
