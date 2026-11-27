<?php

namespace App\Explain\Explainers;

use App\Explain\ExplainContext;
use App\Explain\Explanation;
use App\Explain\ExplanationKind;
use App\Explain\ExplanationRow;

/**
 * Why the plan is labeled on track, at risk or off track.
 *
 * A **Rule**: the reader is not asking how a number was computed but why a word
 * was chosen, so what this owes them is the test and the branch they landed in.
 *
 * The branch worth explaining most is the one that is not a threshold at all.
 * A plan can score over 100% and still be called at risk, because a pot that
 * runs dry on the way is demoted whatever the ratio says — the ending balance
 * the score divides by is unclamped and so can be positive on a path that was
 * revived by a pension after hitting zero. That looks like a bug from the
 * outside and is the single most likely reason someone opens this modal, so it
 * is stated in the rule line rather than buried in a caveat.
 */
class RetirementHealthExplainer extends RetirementExplainer
{
    public function key(): string
    {
        return 'retirement.health';
    }

    public function title(): string
    {
        return 'How your plan is scored';
    }

    public function kind(): ExplanationKind
    {
        return ExplanationKind::Rule;
    }

    public function related(): array
    {
        return ['retirement.required-pot', 'retirement.sustainable-spend', 'retirement.projected-pot'];
    }

    public function explain(ExplainContext $context): ?Explanation
    {
        $situation = $this->situation();

        if ($situation === null) {
            return null;
        }

        ['plan' => $plan, 'outlook' => $outlook, 'today' => $today] = $situation;

        $score = $outlook->score();
        $target = $outlook->target();

        // 'unknown' — nobody has said what retirement costs, so there is no
        // question to answer and nothing to explain about the answer.
        if ($score === null || $target === null) {
            return null;
        }

        $rows = [
            new ExplanationRow(
                label: 'What you are on course for',
                value: $this->money($outlook->projectedPot, 0),
                note: 'Your savings at age '.$plan->target_retirement_age.', at what you put in today.',
            ),
            new ExplanationRow(
                label: $outlook->hasOwnTarget() ? 'The target you set' : 'What you need',
                value: $this->money($target),
                note: $outlook->hasOwnTarget()
                    ? 'Your own figure. For comparison, the plan itself needs '.$this->money($outlook->requiredPot, 0).'.'
                    : 'The pot that makes your money reach age '.$plan->life_expectancy.'.',
            ),
            new ExplanationRow(
                label: 'One divided by the other',
                value: $score.'%',
                note: $score >= 200 ? 'Capped at 200% — past that the extra digits say nothing.' : null,
            ),
        ];

        $depletedYear = $outlook->depletedIndex === null ? null : $today->year + $outlook->depletedIndex;
        $demoted = $depletedYear !== null && $score >= 100;

        return new Explanation(
            key: $this->key(),
            kind: $this->kind(),
            title: $this->title(),
            // The score rather than the word, because the score is what the card
            // prints in large type and the word is a label under it. Which one
            // leads also decides what ExplainInvariantTest can hold this against:
            // a number the page also computed, rather than a string.
            answerLabel: 'Retirement health — '.$this->label($outlook->status()),
            answer: $score.'%',
            answerAmount: (float) $score,
            summary: 'We compare the savings you are heading for against what the plan actually needs, '
                .'then check whether the money ever runs out along the way. The second check can overrule the first.',
            rows: $rows,
            ruleLine: $demoted
                ? 'At '.$score.'% this would read as on track — but the money runs out in '.$depletedYear
                .', and a pot that runs dry is never reported as on track however healthy the ratio looks.'
                : $this->bandLine($score, $depletedYear),
            movesThis: $outlook->isShort()
                ? 'Contributing more or planning to spend less both move it, and the Outlook card above says by how much.'
                : 'It moves whenever your savings, your contributions or what you plan to spend change.',
            caveats: [
                'At or above 100% is on track, 80% to 99% is at risk, below 80% is off track.',
                'The score assumes a steady rate of return every year, which no real market delivers. The simulation is the check on that.',
            ],
        );
    }

    /** The band a score alone would put the plan in, with nothing overruling it. */
    private function bandLine(int $score, ?int $depletedYear): string
    {
        if ($depletedYear !== null) {
            return 'At '.$score.'% the plan is short, and the money runs out in '.$depletedYear.'.';
        }

        return match (true) {
            $score >= 100 => 'At '.$score.'% you are on course for everything the plan needs, and the money lasts.',
            $score >= 80 => 'At '.$score.'% you are close but short, which reads as at risk.',
            default => 'At '.$score.'% you are far enough short that the plan reads as off track.',
        };
    }

    /** The status in the words the card uses, not the enum's. */
    private function label(string $status): string
    {
        return match ($status) {
            'on_track' => 'On track',
            'at_risk' => 'At risk',
            'off_track' => 'Off track',
            default => 'Not enough information',
        };
    }
}
