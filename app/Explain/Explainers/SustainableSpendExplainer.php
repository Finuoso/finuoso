<?php

namespace App\Explain\Explainers;

use App\Explain\ExplainContext;
use App\Explain\Explanation;
use App\Explain\ExplanationFormula;
use App\Explain\ExplanationKind;
use App\Explain\ExplanationRow;

/**
 * Why the app says this is what your savings can actually carry each month.
 *
 * The same statement as the required pot, pulled through a different lever: both
 * ask what it would take for the money to land on zero at life expectancy, one
 * answering in savings and the other in spending. They can never disagree, which
 * is worth saying in the modal — a reader who has just read the other one should
 * not think they are being shown two competing opinions.
 *
 * The formula is withheld when the honest answer is negative. A plan whose pot
 * cannot support *any* withdrawal reports a sustainable spend of zero (the
 * outlook clamps it), and printing an equation that resolves to minus six
 * hundred dollars a month beside a headline of zero would read as a bug.
 */
class SustainableSpendExplainer extends RetirementExplainer
{
    public function key(): string
    {
        return 'retirement.sustainable-spend';
    }

    public function title(): string
    {
        return 'What your savings can carry';
    }

    public function kind(): ExplanationKind
    {
        return ExplanationKind::Method;
    }

    public function related(): array
    {
        return ['retirement.health', 'retirement.required-pot', 'retirement.projected-pot'];
    }

    public function explain(ExplainContext $context): ?Explanation
    {
        $situation = $this->situation();

        if ($situation === null) {
            return null;
        }

        ['plan' => $plan, 'outlook' => $outlook] = $situation;

        if ($outlook->sustainableSpendMonthly === null || $outlook->annualSpend === null) {
            return null;
        }

        $years = $this->drawdownYears($plan);
        $planned = $outlook->annualSpend / 12;
        $sustainable = $outlook->sustainableSpendMonthly;

        // What the leftover at the horizon would fund every year of retirement,
        // taken once at full precision so the printed line reconciles rather
        // than leaving the reader a division to do against a rounded divisor.
        // See the same correction in RequiredPotExplainer.
        $extra = $outlook->spendFactor > 0 ? $outlook->endingBalance / $outlook->spendFactor : 0.0;

        // The unclamped answer, in the annual terms the arithmetic is done in.
        $rawAnnual = $outlook->spendFactor > 0 ? $outlook->annualSpend + $extra : 0.0;

        $rows = [
            new ExplanationRow(
                label: 'What you are on course for',
                value: $this->money($outlook->projectedPot, 0),
                note: 'The pot you are heading towards by age '.$plan->target_retirement_age.'.',
            ),
            new ExplanationRow(
                label: 'How long it has to last',
                value: $years.' '.($years === 1 ? 'year' : 'years'),
                note: 'From age '.$plan->target_retirement_age.' through age '.$plan->life_expectancy.'.',
            ),
            new ExplanationRow(
                label: 'What you plan to spend',
                value: $this->money($planned).' a month',
            ),
        ];

        $difference = round($sustainable - $planned, 2);

        return new Explanation(
            key: $this->key(),
            kind: $this->kind(),
            title: $this->title(),
            answerLabel: 'Spending your savings can carry',
            answer: $this->money($sustainable).' a month',
            answerAmount: $sustainable,
            summary: 'This is the most you could take out each month and still have the money reach age '
                .$plan->life_expectancy.'. It is the same sum behind the pot you need, asked the other way round: '
                .'instead of what you would have to save, it is what the savings you are heading for can pay out.',
            rows: $rows,
            ruleLine: $difference >= 0
                ? 'That is '.$this->money(abs($difference)).' a month more than you plan to spend, so the plan holds.'
                : 'That is '.$this->money(abs($difference)).' a month less than you plan to spend, which is the gap to close.',
            movesThis: 'Saving more raises it; retiring later raises it twice over, by adding to the pot and shortening what it has to cover.',
            formula: $rawAnnual > 0 && $outlook->spendFactor > 0
                ? new ExplanationFormula(
                    symbolic: 'Spending it can carry (a year)  =  What you plan to spend  +  What the money left over would pay for each year',
                    substituted: $this->money($rawAnnual, 0).'  =  '.$this->money($outlook->annualSpend, 0)
                        .'  +  '.$this->money($extra, 0),
                )
                : null,
            caveats: [
                'In today\'s money, like every other figure on this page.',
                'It assumes a steady rate of return. Run the simulation to see how a bumpy market changes the odds.',
            ],
        );
    }
}
