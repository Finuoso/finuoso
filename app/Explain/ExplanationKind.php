<?php

namespace App\Explain;

/**
 * What sort of answer an explanation is giving.
 *
 * The typology is the whole reason this framework stays short. Every figure the
 * app cannot show its working for in one line falls into exactly one of three
 * shapes, and each wants a different page:
 *
 *  - Receipt — named amounts that add and subtract into the answer. The rows
 *    *are* the formula, so the formula line is a courtesy rather than the point.
 *  - Method — a procedure whose steps cannot be listed, because there are three
 *    hundred of them and none is interesting on its own. Its rows are the
 *    *inputs* to that procedure rather than terms, so they add up to nothing and
 *    are not expected to.
 *  - Rule — why a *label* was chosen rather than how a number was reached. It
 *    states the test and which branch the user landed in.
 *
 * A Method may still carry a formula and usually should: the retirement engine
 * walks a balance month by month, but the affine basis means the answer that
 * walk lands on *does* have a closed form worth printing. Monte Carlo is the one
 * that carries none, because a sampled percentile is genuinely not the output of
 * an equation and printing one beside it would be a falsehood told in the app's
 * most credible-looking typeface. That is a judgment each explainer makes, not
 * a property of the kind — the enforced invariant is the Receipt one, checked by
 * Explanation::balances().
 */
enum ExplanationKind: string
{
    case Receipt = 'receipt';
    case Method = 'method';
    case Rule = 'rule';

    /**
     * Whether this kind's rows are expected to add up to its answer.
     *
     * Only a Receipt makes that claim, which is what ExplainInvariantTest checks
     * it against. A Method's rows are inputs to a simulation and a Rule's are the
     * facts a threshold was applied to; neither sums to anything.
     */
    public function isArithmetic(): bool
    {
        return $this === self::Receipt;
    }

    /** The heading over the working, in the app's voice rather than the enum's. */
    public function workingHeading(): string
    {
        return match ($this) {
            self::Receipt => 'How we worked this out',
            self::Method => 'What we did',
            self::Rule => 'What we looked at',
        };
    }
}
