<?php

namespace App\Explain;

/**
 * The arithmetic behind a Receipt, in two lines: the shape and the same shape
 * with this user's own figures in it.
 *
 * Both are needed and the second is the one that matters. A symbolic line alone
 * is algebra homework; a substituted line alone is a row of numbers with no
 * statement of what was done to them. Together they read as one sentence twice.
 *
 * Deliberately **named terms rather than single letters** — "Pot needed =
 * Projected − (Ending ÷ Growth)", not "P* = P − E/k[T]". The letter form is what
 * RetirementOutlook's docblock says to a developer who has the class open; a
 * reader of the modal has only this line, so every term in it has to be a word
 * they have already seen on the receipt above.
 */
final readonly class ExplanationFormula
{
    public function __construct(
        public string $symbolic,
        public string $substituted,
    ) {}

    /** @return array<string, string> */
    public function toArray(): array
    {
        return [
            'symbolic' => $this->symbolic,
            'substituted' => $this->substituted,
        ];
    }
}
