<?php

namespace Tests\Unit\Explain;

use App\Explain\Explanation;
use App\Explain\ExplanationFormula;
use App\Explain\ExplanationKind;
use App\Explain\ExplanationRow;
use App\Explain\ExplanationRowRole;
use PHPUnit\Framework\TestCase;

/**
 * The two claims the value object itself makes: that a receipt's rows reach its
 * answer, and that folding a long one does not change what they reach.
 *
 * The second is the whole reason folding lives here rather than in each
 * explainer. A receipt that simply truncated would put rows on screen that
 * visibly do not add up, which is the exact impression this feature exists to
 * dispel — so the folded row has to carry the net of everything it hides.
 */
class ExplanationTest extends TestCase
{
    private function row(string $label, float $amount, ExplanationRowRole $role = ExplanationRowRole::Add): ExplanationRow
    {
        return new ExplanationRow($label, '$'.$amount, $role, $amount);
    }

    /** @param list<ExplanationRow> $rows */
    private function receipt(array $rows, ?float $answer = null): Explanation
    {
        return new Explanation(
            key: 'test.receipt',
            kind: ExplanationKind::Receipt,
            title: 'Test',
            answerLabel: 'Answer',
            answer: 'answer',
            summary: 'summary',
            rows: $rows,
            answerAmount: $answer,
        );
    }

    public function test_a_receipt_sums_its_terms_and_ignores_context_rows(): void
    {
        $explanation = $this->receipt([
            $this->row('Mortgage', 300000),
            $this->row('College', 120000),
            $this->row('Savings', 90000, ExplanationRowRole::Subtract),
            // Neither of these is a term, and counting either would be wrong:
            // one is a running total of rows already counted, the other is not
            // even money.
            new ExplanationRow('Running total', '$330,000', ExplanationRowRole::Subtotal, 330000),
            new ExplanationRow('Years covered', '28 years'),
        ]);

        $this->assertSame(330000.0, $explanation->sum());
    }

    public function test_a_receipt_that_reaches_its_answer_balances(): void
    {
        $this->assertTrue($this->receipt([
            $this->row('Mortgage', 300000),
            $this->row('Savings', 90000, ExplanationRowRole::Subtract),
        ], 210000)->balances());
    }

    public function test_a_receipt_that_misses_its_answer_does_not_balance(): void
    {
        $this->assertFalse($this->receipt([
            $this->row('Mortgage', 300000),
        ], 210000)->balances());
    }

    /**
     * A Method's rows are inputs to a simulation, not terms, so they sum to
     * nothing meaningful and the check has to pass rather than fail loudly.
     */
    public function test_a_method_makes_no_arithmetic_claim(): void
    {
        $explanation = new Explanation(
            key: 'test.method',
            kind: ExplanationKind::Method,
            title: 'Test',
            answerLabel: 'Answer',
            answer: 'answer',
            summary: 'summary',
            rows: [$this->row('Trials', 1000)],
            answerAmount: 72.0,
        );

        $this->assertTrue($explanation->balances());
    }

    public function test_a_short_receipt_is_returned_unchanged(): void
    {
        $explanation = $this->receipt([$this->row('One', 10), $this->row('Two', 20)]);

        $this->assertSame($explanation, $explanation->folded());
    }

    public function test_folding_keeps_the_largest_rows_and_nets_the_rest(): void
    {
        $rows = [
            $this->row('Big', 500000),
            $this->row('Small A', 100),
            $this->row('Small B', 200),
            $this->row('Medium', 40000),
            $this->row('Small C', 300),
        ];

        $folded = $this->receipt($rows, 540600)->folded(3);

        $labels = array_map(fn (ExplanationRow $row) => $row->label, $folded->rows);

        // Two real rows survive and the third slot is the summary, which sits
        // where the first row it replaces would have been.
        $this->assertSame(['Big', '3 smaller items', 'Medium'], $labels);
        $this->assertSame(600.0, $folded->rows[1]->amount);
    }

    public function test_folding_preserves_the_total(): void
    {
        $rows = [
            $this->row('A', 500000),
            $this->row('B', 250000),
            $this->row('C', 40000),
            $this->row('D', 12000),
            $this->row('E', 8000),
            $this->row('F', 300000, ExplanationRowRole::Subtract),
        ];

        $explanation = $this->receipt($rows, 510000);

        $this->assertSame($explanation->sum(), $explanation->folded(3)->sum());
        $this->assertTrue($explanation->folded(3)->balances());
    }

    /**
     * A fold whose hidden rows are mostly subtractions has to come out as a
     * subtraction, or the receipt gains money it does not have.
     */
    public function test_a_fold_that_nets_negative_becomes_a_subtraction(): void
    {
        $folded = $this->receipt([
            $this->row('Kept', 100000),
            $this->row('Gone A', 5000, ExplanationRowRole::Subtract),
            $this->row('Gone B', 6000, ExplanationRowRole::Subtract),
            $this->row('Gone C', 1000),
        ], 90000)->folded(2);

        $summary = $folded->rows[1];

        $this->assertSame(ExplanationRowRole::Subtract, $summary->role);
        $this->assertSame(10000.0, $summary->amount);
        $this->assertTrue($folded->balances());
    }

    /**
     * Context rows are never folded and count against the budget, since they are
     * usually what makes the terms legible in the first place.
     */
    public function test_context_rows_survive_folding(): void
    {
        $folded = $this->receipt([
            new ExplanationRow('Years covered', '28 years'),
            $this->row('A', 500),
            $this->row('B', 400),
            $this->row('C', 300),
            $this->row('D', 200),
        ], 1400)->folded(3);

        $labels = array_map(fn (ExplanationRow $row) => $row->label, $folded->rows);

        $this->assertSame(['Years covered', 'A', '3 smaller items'], $labels);
    }

    public function test_the_payload_carries_the_formula_and_the_working_heading(): void
    {
        $payload = (new Explanation(
            key: 'test.receipt',
            kind: ExplanationKind::Receipt,
            title: 'Test',
            answerLabel: 'Answer',
            answer: '$100',
            summary: 'summary',
            formula: new ExplanationFormula('a = b − c', '$100 = $300 − $200'),
        ))->toArray();

        $this->assertSame('How we worked this out', $payload['working_heading']);
        $this->assertSame('$100 = $300 − $200', $payload['formula']['substituted']);
    }
}
