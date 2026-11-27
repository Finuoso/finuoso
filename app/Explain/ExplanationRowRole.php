<?php

namespace App\Explain;

/**
 * What one row of the working does to the answer.
 *
 * Only Add and Subtract participate in the arithmetic. Plain is context that has
 * a value but is not a term — "How long it must last: 28 years" belongs on the
 * receipt and cannot be added to a dollar figure — and Subtotal is a running
 * total, already the sum of rows above it, so counting it would double them.
 *
 * There is deliberately no `Answer` role. The answer is a field on Explanation,
 * not a row, so there is exactly one place a reader (or a test) can find the
 * figure being explained and no way for a row to disagree with it.
 */
enum ExplanationRowRole: string
{
    case Add = 'add';
    case Subtract = 'subtract';
    case Subtotal = 'subtotal';
    case Plain = 'plain';

    /** How much this row contributes to the sum: +1, −1, or nothing. */
    public function sign(): int
    {
        return match ($this) {
            self::Add => 1,
            self::Subtract => -1,
            self::Subtotal, self::Plain => 0,
        };
    }

    /** Whether a row of this role may be folded away when the receipt is long. */
    public function isFoldable(): bool
    {
        return $this === self::Add || $this === self::Subtract;
    }
}
