<?php

namespace App\Explain;

/**
 * One line of the working: a plain-language label and the figure beside it.
 *
 * `value` is the **formatted** string the modal prints, and `amount` is the same
 * figure as a number when there is one. Both are carried because they answer
 * different questions and neither can be derived from the other here: the modal
 * needs "$4,200" with whatever precision and symbol the app's money component
 * would have used, and the folding and the sum check need 4200.0. A row that is
 * not money at all — "28 years", "5.4%" — carries a null amount and simply takes
 * no part in the arithmetic.
 */
final readonly class ExplanationRow
{
    public function __construct(
        public string $label,
        public string $value,
        public ExplanationRowRole $role = ExplanationRowRole::Plain,
        public ?float $amount = null,
        public ?string $note = null,
    ) {}

    /** What this row adds to the running total. Zero unless it is a term. */
    public function signedAmount(): float
    {
        return $this->amount === null ? 0.0 : $this->amount * $this->role->sign();
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'label' => $this->label,
            'value' => $this->value,
            'role' => $this->role->value,
            'note' => $this->note,
        ];
    }
}
