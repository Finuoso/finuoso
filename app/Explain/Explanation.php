<?php

namespace App\Explain;

use Illuminate\Support\Number;

/**
 * How one figure on a page was arrived at, in the user's own language.
 *
 * Deliberately **not** named a derivation. App\Support\RetirementSpendDerivation
 * and App\Support\ChargeDerivation already own that word, and they mean the
 * opposite thing: persisted JSON working behind a figure the *user committed*, so
 * it can later be revised and aged. This is ephemeral, computed on demand, and
 * describes an output the app worked out for itself. Nothing here is ever stored.
 *
 * **The load-bearing rule of this whole framework: an explainer narrates an
 * already-computed value object and never recalculates.** Every field below is
 * filled by formatting something the page itself rendered from — a
 * RetirementOutlook, a projector's per-year array. The moment an explainer does
 * its own arithmetic it can disagree with the number printed six inches away,
 * and a wrong explanation of a right answer is worse than no explanation: it
 * spends the credibility the feature exists to earn.
 *
 * `answer` is the formatted string and `answerAmount` the number behind it, for
 * the reason ExplanationRow carries both. `answerAmount` is what
 * ExplainInvariantTest compares against the figure on the page, and what a
 * Receipt's rows are checked to sum to.
 *
 * `inputs` is echoed straight back to the browser so a payload that lands after
 * the reader moved a slider can be dropped without the module having to remember
 * what it asked for — the convention RetirementController@simulation already set.
 */
final readonly class Explanation
{
    /**
     * How many rows a receipt may show before the rest are folded away.
     *
     * Eight is the point at which a list stops being read and starts being
     * skimmed. The insurance needs receipt is the one that regularly exceeds it.
     */
    public const MAX_ROWS = 8;

    /**
     * @param  list<ExplanationRow>  $rows
     * @param  list<string>  $caveats
     * @param  list<string>  $sources
     * @param  array<string, mixed>  $inputs
     */
    public function __construct(
        public string $key,
        public ExplanationKind $kind,
        public string $title,
        public string $answerLabel,
        public string $answer,
        public string $summary,
        public array $rows = [],
        public string $movesThis = '',
        public ?string $ruleLine = null,
        public ?ExplanationFormula $formula = null,
        public ?float $answerAmount = null,
        public array $caveats = [],
        public array $sources = [],
        public ?string $asOf = null,
        public array $inputs = [],
    ) {}

    /**
     * What the rows add up to — the claim a Receipt is making.
     *
     * Plain and Subtotal rows contribute nothing (see ExplanationRowRole), so
     * this is the sum of the terms alone.
     */
    public function sum(): float
    {
        return round(array_sum(array_map(fn (ExplanationRow $row) => $row->signedAmount(), $this->rows)), 2);
    }

    /**
     * Whether a Receipt's rows actually reach its answer.
     *
     * This is the one claim a Receipt makes that can be checked mechanically, and
     * ExplainInvariantTest checks it: rows a reader can add up in their head must
     * add up, or the modal has produced the very impression it exists to dispel.
     * Anything that is not a Receipt makes no such claim and passes trivially —
     * a simulation's inputs sum to nothing meaningful.
     *
     * The tolerance is two cents rather than zero because the terms are rounded
     * for display and the answer is rounded independently of them.
     */
    public function balances(float $tolerance = 0.02): bool
    {
        if (! $this->kind->isArithmetic() || $this->answerAmount === null) {
            return true;
        }

        return abs($this->sum() - $this->answerAmount) <= $tolerance;
    }

    /**
     * The same explanation with a long receipt collapsed to a readable length.
     *
     * Two things make this worth doing here rather than in each explainer. It is
     * one implementation and one test, and — more to the point — **the folded row
     * carries the net of everything it hides**, so the arithmetic on screen still
     * reaches the answer. A receipt that simply truncated would show rows that
     * visibly do not add up, which is precisely the impression this feature
     * exists to dispel.
     *
     * The rows kept are the **largest** ones, not the first: a reader skimming a
     * thirty-item insurance need wants the mortgage and the college fund, not
     * whichever six happen to sort first. Original order is preserved among the
     * survivors, and the folded row sits where the first hidden row would have
     * been. Rows that are not terms — context, subtotals — are never folded and
     * count against the budget, since they are usually what makes the rest legible.
     */
    public function folded(int $max = self::MAX_ROWS): self
    {
        if (count($this->rows) <= $max) {
            return $this;
        }

        $foldable = array_filter($this->rows, fn (ExplanationRow $row) => $row->role->isFoldable());
        $fixedCount = count($this->rows) - count($foldable);

        // One slot is spent on the folded row itself. At least one real row
        // survives however much context crowds it out — a receipt showing only a
        // summary line explains nothing.
        $budget = max(1, $max - $fixedCount - 1);

        if (count($foldable) <= $budget) {
            return $this;
        }

        $ranked = $foldable;
        uasort($ranked, fn (ExplanationRow $a, ExplanationRow $b) => abs($b->amount ?? 0) <=> abs($a->amount ?? 0));
        $keep = array_flip(array_slice(array_keys($ranked), 0, $budget));

        $rows = [];
        $hidden = [];
        $placed = false;

        foreach ($this->rows as $index => $row) {
            if (! $row->role->isFoldable() || isset($keep[$index])) {
                $rows[] = $row;

                continue;
            }

            $hidden[] = $row;

            if (! $placed) {
                // Reserved now and filled once the net is known, so the folded
                // row keeps the position of the first row it replaces.
                $rows[] = null;
                $placed = true;
            }
        }

        $net = round(array_sum(array_map(fn (ExplanationRow $row) => $row->signedAmount(), $hidden)), 2);
        $count = count($hidden);

        $summary = new ExplanationRow(
            label: $count.' smaller '.($count === 1 ? 'item' : 'items'),
            value: Number::currency(abs($net)),
            role: $net < 0 ? ExplanationRowRole::Subtract : ExplanationRowRole::Add,
            amount: abs($net),
            note: 'Added together to keep this short.',
        );

        return new self(
            key: $this->key,
            kind: $this->kind,
            title: $this->title,
            answerLabel: $this->answerLabel,
            answer: $this->answer,
            summary: $this->summary,
            rows: array_values(array_map(fn (?ExplanationRow $row) => $row ?? $summary, $rows)),
            movesThis: $this->movesThis,
            ruleLine: $this->ruleLine,
            formula: $this->formula,
            answerAmount: $this->answerAmount,
            caveats: $this->caveats,
            sources: $this->sources,
            asOf: $this->asOf,
            inputs: $this->inputs,
        );
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'key' => $this->key,
            'kind' => $this->kind->value,
            'title' => $this->title,
            'answer_label' => $this->answerLabel,
            'answer' => $this->answer,
            'summary' => $this->summary,
            'working_heading' => $this->kind->workingHeading(),
            'rows' => array_map(fn (ExplanationRow $row) => $row->toArray(), $this->rows),
            'moves_this' => $this->movesThis,
            'rule_line' => $this->ruleLine,
            'formula' => $this->formula?->toArray(),
            'caveats' => $this->caveats,
            'sources' => $this->sources,
            'as_of' => $this->asOf,
            'inputs' => $this->inputs,
        ];
    }
}
