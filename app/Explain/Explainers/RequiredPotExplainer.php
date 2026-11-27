<?php

namespace App\Explain\Explainers;

use App\Explain\ExplainContext;
use App\Explain\Explanation;
use App\Explain\ExplanationFormula;
use App\Explain\ExplanationKind;
use App\Explain\ExplanationRow;
use App\Explain\ExplanationRowRole;

/**
 * Why the app says you need this much saved by the day you retire.
 *
 * A **Method**, not a receipt, and the distinction is the honest one. The figure
 * is not a stack of costs added together — it is the starting balance that makes
 * a month-by-month walk from the retirement date to life expectancy land exactly
 * on zero. Presenting it as a sum would need a "what growth pays for" row, and
 * that row would quietly absorb every pension and house sale the user has put on
 * the timeline, mislabelling milestone income as investment return.
 *
 * It does carry a formula, because the walk is affine and so the balance it
 * lands on has a closed form (see RetirementOutlook's docblock). The three
 * quantities that form needs are read off the outlook rather than recomputed.
 */
class RequiredPotExplainer extends RetirementExplainer
{
    public function key(): string
    {
        return 'retirement.required-pot';
    }

    public function title(): string
    {
        return 'The pot you need';
    }

    public function kind(): ExplanationKind
    {
        return ExplanationKind::Method;
    }

    public function related(): array
    {
        return ['retirement.health', 'retirement.sustainable-spend', 'retirement.projected-pot'];
    }

    public function explain(ExplainContext $context): ?Explanation
    {
        $situation = $this->situation();

        if ($situation === null) {
            return null;
        }

        ['plan' => $plan, 'outlook' => $outlook] = $situation;

        // Null rather than zero when nobody has said what retirement costs —
        // there is no question to answer, the same null-is-not-zero distinction
        // the outlook itself draws. See RetirementOutlook.
        if ($outlook->requiredPot === null || $outlook->annualSpend === null) {
            return null;
        }

        $years = $this->drawdownYears($plan);

        // What the leftover at the horizon is worth back at the retirement date
        // — the quotient the closed form divides by, taken once at full
        // precision so the printed line reconciles. Read off the outlook's own
        // coefficients rather than re-derived; see the narration rule.
        $spare = $outlook->growthFactor > 0 ? $outlook->endingBalance / $outlook->growthFactor : 0.0;

        $rows = [
            new ExplanationRow(
                label: 'What you plan to spend',
                value: $this->money($outlook->annualSpend / 12).' a month',
                note: 'In today\'s money, '.$this->money($outlook->annualSpend).' a year.',
            ),
            new ExplanationRow(
                label: 'How long it has to last',
                value: $years.' '.($years === 1 ? 'year' : 'years'),
                note: 'From age '.$plan->target_retirement_age.' through age '.$plan->life_expectancy.'.',
            ),
            new ExplanationRow(
                label: 'What a dollar left in the pot becomes',
                value: $this->money($outlook->growthFactor, 2),
                note: 'Every dollar still invested when you retire grows to this by the end.',
            ),
            new ExplanationRow(
                label: 'What you are on course for',
                value: $this->money($outlook->projectedPot, 0),
                role: ExplanationRowRole::Plain,
            ),
        ];

        return new Explanation(
            key: $this->key(),
            kind: $this->kind(),
            title: $this->title(),
            answerLabel: 'Pot needed at retirement',
            // Precision 0 to match the card, which prints every pot-sized figure
            // without cents. Cents on 1.24 million are noise the reader has to
            // look past, and a modal disagreeing with the page over two zeroes
            // undermines the one thing it is for.
            answer: $this->money($outlook->requiredPot, 0),
            answerAmount: $outlook->requiredPot,
            summary: 'We follow your savings month by month from the day you retire to age '
                .$plan->life_expectancy.', taking out what you plan to spend and adding what the pot earns. '
                .'The figure below is the balance you would need on day one for the money to last exactly that long.',
            rows: $rows,
            movesThis: 'Three things change it: saving more, planning to spend less, or retiring later.',
            // The division is done here rather than left on the page, and every
            // term is printed at the same precision as the headline. Both were
            // wrong the first time and wrong in the same way: the line read
            // "$4,937,870.51 ÷ $4.77", and a reader who actually did that
            // arithmetic — which is the only reader this line is for — landed
            // $272 away from the answer above it, because the growth factor was
            // being shown rounded to two places. A panel called "show my math"
            // whose math does not check out is worse than no panel.
            formula: new ExplanationFormula(
                symbolic: 'Pot needed  =  On course for  −  How much of it you would not have needed',
                substituted: $this->money($outlook->requiredPot, 0).'  =  '.$this->money($outlook->projectedPot, 0)
                    .'  −  '.$this->money($spare, 0),
            ),
            caveats: [
                'Everything is in today\'s money, so you can compare it with what you spend now.',
                'It assumes your savings keep earning while you draw on them, at the rate your mix of investments is expected to return.',
            ],
        );
    }
}
