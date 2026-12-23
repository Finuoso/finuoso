<?php

namespace App\Explain\Explainers;

use App\Enums\InsuranceLineItemKind;
use App\Explain\ExplainContext;
use App\Explain\Explainer;
use App\Explain\Explanation;
use App\Explain\ExplanationFormula;
use App\Explain\ExplanationKind;
use App\Explain\ExplanationRow;
use App\Explain\ExplanationRowRole;
use App\Http\Controllers\Concerns\BuildsInsuranceContext;
use App\Models\InsuranceScenario;
use App\Modules\LifeInsuranceModule;
use App\Services\InsuranceNeedsProjector;
use App\Support\UserClock;

/**
 * Why the needs analysis says this much cover is wanted in a given year.
 *
 * The app's one true **Receipt**: unlike every retirement figure, this really is
 * a stack of amounts added and subtracted, and the projector's own formula —
 * costs at death + liabilities + ongoing costs − assets − other income — is
 * exactly the list of rows. Nothing has to be re-derived to show it, and the
 * rows can be checked to reach the answer, which ExplainInvariantTest does.
 *
 * Rows are **line items rather than kind subtotals**, which is what makes this
 * the receipt worth reading: "why do I need $1.2M?" is answered by the mortgage
 * and the college fund, not by the word "liabilities". It is also why folding
 * exists — a well-filled scenario runs to thirty rows, and Explanation::folded()
 * keeps the largest and nets the rest so the arithmetic still lands.
 *
 * A cumulative kind contributes its **suffix sum from this year**, discounted
 * by the scenario's return on the payout, not its per-year figure, which is the
 * projector's own rule: a death this year has to fund every remaining year of
 * that cost at once, from a payout that earns while it waits. The row says so, since a
 * reader comparing "$4,000 a month of childcare" with a row reading $384,000
 * would otherwise think something had gone wrong.
 */
class InsuranceNeedExplainer extends Explainer
{
    use BuildsInsuranceContext;

    public function __construct(private InsuranceNeedsProjector $projector) {}

    public function key(): string
    {
        return 'insurance.needed';
    }

    public function module(): ?string
    {
        return LifeInsuranceModule::KEY;
    }

    public function title(): string
    {
        return 'How much cover you need';
    }

    public function kind(): ExplanationKind
    {
        return ExplanationKind::Receipt;
    }

    public function rules(): array
    {
        return [
            'scenario' => ['nullable', 'integer'],
            'year' => ['nullable', 'integer', 'min:1900', 'max:2200'],
        ];
    }

    public function explain(ExplainContext $context): ?Explanation
    {
        $scenario = $this->resolveScenario($context->int('scenario'));

        if ($scenario === null) {
            return null;
        }

        $lineItems = $scenario->lineItems()->with('yearOverrides')->get();

        if ($lineItems->isEmpty()) {
            return null;
        }

        $pools = $this->projectionPools();

        $projection = $this->projector->project(
            $scenario, $lineItems, $pools['plans'], $pools['debts'],
            $pools['retirementAccounts'], $pools['accounts'],
            null, $pools['retirementPlan'],
        );

        $year = $this->resolveYear($context->int('year'), $projection['years']);
        $needed = (float) ($projection['insurance_needed'][$year] ?? 0.0);

        $rows = [];
        $raw = 0.0;
        $owed = 0.0;
        $held = 0.0;

        foreach ($projection['rows'] as $row) {
            // The cumulative value where the kind has one — the projector's own
            // choice at the point it adds this item to the kind total, repeated
            // here rather than recomputed so the two cannot part company.
            $amount = round((float) ($row['cumulative'][$year] ?? $row['values'][$year] ?? 0.0), 2);

            if ($amount === 0.0) {
                continue;
            }

            $kind = InsuranceLineItemKind::from($row['kind']);
            $role = $kind->isSubtracted() ? ExplanationRowRole::Subtract : ExplanationRowRole::Add;

            $raw += $amount * $role->sign();
            $role === ExplanationRowRole::Subtract ? $held += $amount : $owed += $amount;

            $rows[] = new ExplanationRow(
                label: (string) $row['name'],
                value: $this->money($amount),
                role: $role,
                amount: $amount,
                note: $kind->isCumulative()
                    ? $kind->label().' — every year from '.$year.' onwards, each discounted at '
                        .rtrim(rtrim(number_format((float) $scenario->payout_return_pct, 2), '0'), '.')
                        .'% a year to what the payout must hold for it in '.$year.'.'
                    : $kind->label(),
            );
        }

        if ($rows === []) {
            return null;
        }

        $raw = round($raw, 2);

        // The projector floors the need at zero. Where the floor bit, the rows
        // on screen add up to a negative number and the headline says nothing is
        // needed, so the difference is stated as a row of its own rather than
        // left as a receipt that visibly does not reach its own total.
        if ($raw < 0) {
            $rows[] = new ExplanationRow(
                label: 'Covered, with room to spare',
                value: $this->money(abs($raw)),
                role: ExplanationRowRole::Add,
                amount: abs($raw),
                note: 'What you already have more than covers everything, so there is no gap left to insure.',
            );
        }

        return (new Explanation(
            key: $this->key(),
            kind: $this->kind(),
            title: $this->title(),
            answerLabel: 'Cover needed if the worst happened in '.$year,
            answer: $this->money($needed),
            answerAmount: $needed,
            summary: 'We treat '.$year.' as the year to plan for, add up everything that would have to be paid '
                .'for from that point on, then take off what you already have.',
            rows: $rows,
            movesThis: 'Paying down a debt lowers it; a growing family or a longer stretch of income to replace raises it.',
            formula: new ExplanationFormula(
                symbolic: 'Cover needed  =  What has to be paid for  −  What you already have',
                // Totalled before the clamp row is appended and before folding,
                // so both sides are the real ones rather than a net that has
                // already had the other side taken off it.
                substituted: $this->money($needed).'  =  '.$this->money($owed).'  −  '.$this->money($held),
            ),
            caveats: [
                'Costs that carry on year after year are added up across every year they are still owed, because one payout has to fund all of them.',
                'Figures grow each year at the rate set on each line, so the same row is larger further out.',
            ],
            inputs: ['scenario' => $scenario->id, 'year' => $year],
        ))->folded();
    }

    /** The scenario asked for, or the one the page would have opened on. */
    private function resolveScenario(?int $id): ?InsuranceScenario
    {
        if ($id !== null) {
            // forUser() rather than a second ownership check: another user's id
            // simply never matches, so it reads as "no scenario" and 404s.
            return InsuranceScenario::forUser()->whereKey($id)->first();
        }

        return InsuranceScenario::forUser()->orderBy('name')->first();
    }

    /**
     * The year asked for, clamped into the scenario's own horizon.
     *
     * A year outside it has no column on the grid and no figure to explain, so
     * it reads as the nearest one that does rather than as an empty dialog.
     *
     * @param  list<int>  $years
     */
    private function resolveYear(?int $year, array $years): int
    {
        $year ??= UserClock::today()->year;

        return min(max($year, (int) min($years)), (int) max($years));
    }
}
