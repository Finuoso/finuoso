<?php

namespace App\Explain\Explainers;

use App\Explain\ExplainContext;
use App\Explain\Explainer;
use App\Explain\Explanation;
use App\Explain\ExplanationKind;
use App\Explain\ExplanationRow;
use App\Models\DebtAccount;
use App\Models\DebtPlanSetting;
use App\Services\DebtPayoffCalculator;
use App\Services\DebtPlanProjector;
use App\Support\CurrentUser;

/**
 * Why the "How to pay these off" card lists debts in this order.
 *
 * A **Rule**, per docs/explain-rules.md's own stated candidate: the reader is
 * not asking how a number was computed, they are asking why *this* debt is
 * first. Reads `DebtPlanProjector::strategies()` — the exact seam
 * `DebtAdvisorController@debts` calls to build the card above — so this can
 * never disagree with it: avalanche re-ranks every month by current APR
 * (promo-aware), snowball is fixed by starting balance ascending, and the app
 * always follows avalanche because it is the order that cannot cost more.
 *
 * **Every sentence here is rollover-aware, and that is the correction this
 * class shipped without.** `debt_plan_settings.rollover` already reached the
 * figures — `strategies()` passes it straight to the calculator, so the
 * interest-saved answer moved with the toggle from day one — while the prose
 * around them described cascading unconditionally. A modal explaining a
 * number under rules the reader has switched off is the narration rule's
 * failure arriving through the copy instead of through the arithmetic, and it
 * is worse here than a wrong figure would be: the figure was right, so
 * nothing on screen contradicted the sentence that was wrong.
 */
class DebtPayoffOrderExplainer extends Explainer
{
    public function __construct(private DebtPlanProjector $projector) {}

    public function key(): string
    {
        return 'debt.payoff-order';
    }

    public function title(): string
    {
        return 'Why this payoff order';
    }

    public function kind(): ExplanationKind
    {
        return ExplanationKind::Rule;
    }

    public function explain(ExplainContext $context): ?Explanation
    {
        $debts = DebtAccount::forUser()->open()->orderByDesc('apr_pct')->get();

        if ($debts->isEmpty()) {
            return null;
        }

        $settings = DebtPlanSetting::forUser()->first()
            ?? new DebtPlanSetting(['user_id' => CurrentUser::id()]);

        $strategies = $this->projector->strategies(null, $debts, $settings);

        if ($strategies['avalanche']['never_pays_off'] || $strategies['snowball']['never_pays_off']) {
            return null;
        }

        $avalanche = $strategies['avalanche'];
        $saved = $strategies['interest_saved_by_avalanche'];
        $monthsSaved = $strategies['months_saved_by_avalanche'];

        // The same flag strategies() just handed the calculator, so the copy
        // below and the figures above are describing one plan rather than two.
        $rollover = (bool) $settings->rollover;

        $rows = [];

        // In the order the extra goes (`focus`), not the order the debts finish
        // (`payoffs`): the summary says the top row is the one paid first, and
        // the rate beside each row is the reason for its place only in this order.
        foreach (DebtPayoffCalculator::ranked($avalanche) as $i => $payoff) {
            $debt = $debts->firstWhere('name', $payoff['name']);

            $rows[] = new ExplanationRow(
                label: ($i + 1).'. '.$payoff['name'],
                value: $debt !== null ? $this->percent($debt->currentApr()).' APR' : '',
                note: $debt !== null && $debt->hasPromo()
                    ? 'Currently on a promo rate; the ranking follows the rate that actually applies each month.'
                    : null,
            );
        }

        // The setting is part of the working, not a footnote to it: it changes
        // the answer above, so a reader checking these figures has to be able
        // to see which way it was set when they were worked out.
        $rows[] = new ExplanationRow(
            label: 'When a debt is paid off',
            value: $rollover ? 'Its payment rolls on' : 'Its payment leaves the plan',
            note: $rollover
                ? 'Your total monthly outlay stays the same until everything is clear.'
                : 'Your total monthly outlay drops by that payment, so less is left to attack the next debt.',
        );

        $ruleLine = $saved > 0
            ? 'Paying the highest rate first costs '.$this->money($saved).' less'
                .($monthsSaved > 0 ? ' and finishes '.$monthsSaved.' '.($monthsSaved === 1 ? 'month' : 'months').' sooner' : '')
                .' than clearing the smallest balance first.'
            : 'The two orders cost about the same for these debts, so the plan follows the highest rate — the one that cannot cost more.';

        return new Explanation(
            key: $this->key(),
            kind: $this->kind(),
            title: $this->title(),
            answerLabel: 'Interest saved by this order over the alternative',
            answer: $this->money(max(0, $saved)),
            answerAmount: (float) max(0, $saved),
            summary: 'Every debt gets its minimum payment, then everything left over goes to whichever is top '
                .'of this list. '
                .($rollover
                    ? 'When one clears, its payment moves down to the next, so the same total keeps working for you. '
                    : 'You have rolling switched off, so when one clears its payment leaves the plan rather than moving '
                        .'down to the next — the figures below are worked out on that basis. ')
                .'Two orders are worth comparing: highest interest rate first (avalanche), or '
                .'smallest balance first (snowball, which pays off individual debts sooner but usually costs more).',
            rows: $rows,
            ruleLine: $ruleLine,
            movesThis: 'A debt\'s current rate decides its place — a promo ending or a rate changing can move it up or down the list next month. '
                .'Rolling finished payments into the next debt moves the saving itself, which is the toggle on the Overview.',
            caveats: [
                'Avalanche re-ranks every month by whichever rate actually applies then, including a promo that is about to end.',
                'Snowball\'s order is fixed by today\'s balances and never changes, even as balances fall.',
                ...($rollover ? [] : ['With rolling off, only the extra you pay on top of the minimums moves down the list. '
                    .'Turning it back on is usually the single cheapest change you can make here.']),
            ],
        );
    }
}
