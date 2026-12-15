<?php

namespace App\Explain\Explainers;

use App\Explain\ExplainContext;
use App\Explain\Explanation;
use App\Explain\ExplanationFormula;
use App\Explain\ExplanationKind;
use App\Explain\ExplanationRow;

/**
 * How "what you're on course for" is actually built.
 *
 * Every other retirement explainer takes `projectedPot` as a given — it is the
 * first row of RequiredPotExplainer, SustainableSpendExplainer and
 * RetirementHealthExplainer alike, printed with no working of its own. This is
 * that working: RetirementProjector::valueAt()'s future-value-of-annuity
 * formula, `atRetirement = balance·(1+i)^n + contribution·((1+i)^n − 1)/i`,
 * applied across every account and split into its two additive pieces —
 * `savedGrowth` and `contributionGrowth` on RetirementOutlook, kept there for
 * exactly this rather than re-derived here (the narration rule).
 *
 * **The two terms are `a` and `C·b` from the affine basis, and they do not
 * divide where a reader would guess.** `RetirementProjector::basis()` says it
 * in as many words: *a carries the balances and the employer match —
 * everything that happens whether or not another cent goes in. b carries one
 * dollar of monthly contribution.* So an employer match rides in the **first**
 * term, not the second, and so does any milestone landing before the
 * retirement date; meanwhile `outlook()` feeds the contribution variable from
 * `sum('monthly_contribution')` alone. This class shipped with those labels the
 * wrong way round — the first term called "what's already saved, grown by
 * itself" while it silently absorbed the match, and the contribution row
 * annotated "including any employer match" while it excluded exactly that.
 * Both are now named for what they hold, which is the same mislabeling
 * RequiredPotExplainer's docblock rejects a receipt framing to avoid.
 *
 * A **Method**, not a Receipt: the two terms are not independent facts that
 * happen to add up, they are one compounding process applied to two different
 * sources of money.
 */
class ProjectedPotExplainer extends RetirementExplainer
{
    public function key(): string
    {
        return 'retirement.projected-pot';
    }

    public function title(): string
    {
        return 'What you\'re on course for';
    }

    public function kind(): ExplanationKind
    {
        return ExplanationKind::Method;
    }

    public function related(): array
    {
        return ['retirement.required-pot', 'retirement.sustainable-spend', 'retirement.health', 'retirement.allocation'];
    }

    public function explain(ExplainContext $context): ?Explanation
    {
        $situation = $this->situation();

        if ($situation === null) {
            return null;
        }

        ['plan' => $plan, 'outlook' => $outlook, 'today' => $today] = $situation;
        ['accounts' => $accounts, 'milestones' => $milestones] = $situation;

        $balanceToday = (float) $accounts->sum('balance');
        $match = (float) $accounts->sum(fn ($a) => $a->matchOn());
        $unclaimed = (float) $accounts->sum(fn ($a) => $a->matchUnclaimed());
        $months = $this->projector->monthsToRetirement($plan, $today);
        $years = (int) round($months / 12);

        $rows = [
            new ExplanationRow(
                label: 'What you\'ve saved so far',
                value: $this->money($balanceToday, 0),
            ),
            new ExplanationRow(
                label: 'What you put in every month',
                value: $this->money($outlook->contribution).' a month',
                note: 'Your own contributions, across every retirement account.',
            ),
        ];

        if ($match > 0) {
            // Named separately because the sum below splits it. A reader adding
            // the contribution row to the balance row and landing short would
            // otherwise have no way to find the difference.
            $rows[] = new ExplanationRow(
                label: 'What your employer adds',
                value: $this->money($match).' a month',
                note: 'A share of what you put in, up to the limit each account states. Below the limit it grows with '
                    .'your contributions, in the second half of the sum below; at the limit it no longer depends on '
                    .'what you add, and counts in the first half.',
            );
        }

        if ($unclaimed > 0) {
            $rows[] = new ExplanationRow(
                label: 'Employer match left unclaimed',
                value: $this->money($unclaimed).' a month',
                note: 'What the employer would add if you contributed enough to reach each account\'s full match. Not in the pot.',
            );
        }

        $rows[] = new ExplanationRow(
            label: 'How long it has to grow',
            value: $years.' '.($years === 1 ? 'year' : 'years'),
            note: 'From today to age '.$plan->target_retirement_age.'.',
        );

        $rows[] = new ExplanationRow(
            label: 'The rate it\'s expected to grow at',
            value: $this->percent($this->projector->blendedReturn($accounts)),
            note: 'Weighted by how much sits in each account.',
        );

        $taxPct = (float) $plan->retirement_tax_rate_pct;
        $preTax = $accounts->contains(fn ($a) => $a->spendableShare($plan) < 1);

        if ($taxPct > 0 && $preTax) {
            $rows[] = new ExplanationRow(
                label: 'Tax on pre-tax accounts',
                value: $this->percent($taxPct),
                note: 'Your effective tax rate in retirement, taken off what sits in pre-tax accounts, since that is what you can spend.',
            );
        }

        $caveats = [
            'Assumes a steady rate of return every month, which no real market delivers. The simulation is the check on that.',
            'In today\'s money, like every other figure here.',
        ];

        if ($taxPct > 0 && $preTax) {
            $caveats[] = 'Pre-tax accounts count after a flat '.$this->percent($taxPct).' tax, with no brackets: '
                .'the pot is what the accounts are worth once withdrawn, which is what your spending is measured against.';
        }

        // Milestones are anchored rather than dated (MilestoneAnchor plus an
        // offset), so which side of the retirement month one lands on is a
        // question only MilestoneTimeline can answer — and asking it here would
        // be this explainer recomputing the trajectory it is supposed to be
        // reading. The caveat is therefore stated as the rule it is, for anyone
        // who has scheduled anything at all, rather than naming which ones.
        if ($milestones->isNotEmpty()) {
            $caveats[] = 'Anything you have scheduled to happen before you retire is counted in the first half of the sum, '
                .'alongside your balances — it arrives whether or not you keep contributing.';
        }

        return new Explanation(
            key: $this->key(),
            kind: $this->kind(),
            title: $this->title(),
            answerLabel: 'What you\'re on course for at retirement',
            answer: $this->money($outlook->projectedPot, 0),
            answerAmount: $outlook->projectedPot,
            summary: 'Money already in the accounts grows on its own, and every future contribution grows for whatever '
                .'is left of the time between now and retirement. This figure is those two additions together — '
                .'not measured, but compounded forward month by month at the rate your accounts are expected to earn.',
            rows: $rows,
            movesThis: 'Saving more raises it every month it runs; a higher expected return raises it faster the longer it has left to compound.',
            // The split is the basis's own, so the first term is named for what
            // it actually carries — balances, the employer match and any
            // milestone before the date — rather than for balances alone.
            formula: new ExplanationFormula(
                symbolic: 'On course for  =  What happens without another cent from you  +  What your own contributions add',
                substituted: $this->money($outlook->projectedPot, 0).'  =  '.$this->money($outlook->savedGrowth, 0)
                    .'  +  '.$this->money($outlook->contributionGrowth, 0),
            ),
            caveats: $caveats,
        );
    }
}
